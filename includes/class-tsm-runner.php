<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Runs one step of the migration in small batches (the browser calls batch() again and again),
 * and checks afterwards which records are in TotalShop and which are not.
 */
class TSM_Runner
{
    /**
     * Largest batch per request. Products carry photos that TotalShop downloads, so they go in
     * small batches; the browser shrinks a batch further whenever a request times out.
     */
    public static function batch_size($entity)
    {
        return $entity === 'product' ? 5 : 50;
    }

    /**
     * Freeze the list of ids for this step.
     *
     * @param string $mode 'all' or 'retry' (only what failed or was missing at the last check)
     */
    public static function prepare($entity, $mode)
    {
        $ids = TSM_Export::ids($entity);

        if ($mode === 'retry') {
            $wanted = array_merge(
                TSM_Log::ids_with_status($entity, 'failed'),
                TSM_Log::ids_with_status($entity, 'missing'),
                (array) get_option('tsm_missing_'.$entity, [])
            );
            $wanted = array_flip(array_map('intval', $wanted));
            $ids = array_values(array_filter($ids, function ($id) use ($wanted) {
                return isset($wanted[$id]);
            }));
        }

        update_option('tsm_queue_'.$entity, $ids, false);

        return ['total' => count($ids)];
    }

    /**
     * Send the next batch of the frozen list.
     *
     * @param bool $give_up After repeated connection errors: mark this batch failed and move on.
     */
    public static function batch($entity, $offset, $give_up = false, $size = 0)
    {
        $queue = (array) get_option('tsm_queue_'.$entity, []);
        $total = count($queue);
        $max = self::batch_size($entity);
        $size = $size > 0 ? min((int) $size, $max) : $max;
        $slice = array_slice($queue, (int) $offset, $size);
        $next = (int) $offset + count($slice);
        $result = ['total' => $total, 'next_offset' => $next, 'done' => $next >= $total, 'imported' => 0, 'failed' => 0, 'skipped' => 0, 'failures' => [], 'warnings' => []];

        if (! $slice) {
            $result['done'] = true;

            return $result;
        }

        $items = [];
        foreach ($slice as $id) {
            try {
                $payload = TSM_Export::build($entity, $id);
            } catch (Throwable $e) {
                TSM_Log::record($entity, $id, 'failed', null, 'Could not read it in WooCommerce: '.$e->getMessage());
                $result['failed']++;
                $result['failures'][] = ['id' => $id, 'error' => $e->getMessage()];
                continue;
            }
            if ($payload === null) {
                TSM_Log::record($entity, $id, 'skipped', null, 'No longer exists in WooCommerce.');
                $result['skipped']++;
                continue;
            }
            $items[] = $payload;
        }

        if (! $items) {
            return $result;
        }

        $response = TSM_Api::request('POST', $entity, ['items' => $items]);

        if (is_wp_error($response)) {
            if (! $give_up) {
                // Let the browser wait and send the same batch again.
                return ['retry' => true, 'error' => $response->get_error_message(), 'code' => $response->get_error_code()];
            }
            foreach ($items as $item) {
                TSM_Log::record($entity, $item['id'], 'failed', null, 'Not sent: '.$response->get_error_message());
                $result['failed']++;
            }
            $result['failures'][] = ['id' => '', 'error' => $response->get_error_message()];

            return $result;
        }

        $answered = [];
        foreach ((array) ($response['results'] ?? []) as $row) {
            $id = isset($row['id']) ? (int) $row['id'] : 0;
            if (! $id) {
                continue;
            }
            $answered[$id] = true;
            $ok = ($row['status'] ?? '') === 'imported';
            TSM_Log::record($entity, $id, $ok ? 'imported' : 'failed', $row['local_id'] ?? null, $row['error'] ?? null, (array) ($row['warnings'] ?? []));
            foreach ((array) ($row['warnings'] ?? []) as $warning) {
                $result['warnings'][] = ['id' => $id, 'message' => (string) $warning];
            }
            if ($ok) {
                $result['imported']++;
            } else {
                $result['failed']++;
                $result['failures'][] = ['id' => $id, 'error' => $row['error'] ?? ''];
            }
        }

        foreach ($items as $item) {
            if (empty($answered[(int) $item['id']])) {
                TSM_Log::record($entity, $item['id'], 'failed', null, 'TotalShop did not answer for this record.');
                $result['failed']++;
            }
        }

        return $result;
    }

    /**
     * Ask TotalShop about every WooCommerce id: in, failed, or missing.
     */
    public static function check($entity)
    {
        $ids = TSM_Export::ids($entity);
        $ok = 0;
        $failed = [];
        $missing = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            $response = TSM_Api::request('POST', 'verify', ['entity' => $entity, 'ids' => $chunk]);
            if (is_wp_error($response)) {
                return $response;
            }
            $ok += (int) ($response['ok'] ?? 0);
            foreach ((array) ($response['failed'] ?? []) as $row) {
                $failed[(int) $row['id']] = (string) ($row['error'] ?? '');
            }
            foreach ((array) ($response['missing'] ?? []) as $id) {
                $missing[] = (int) $id;
            }
        }

        // Missing: never sent, or deleted in TotalShop after it arrived.
        $before = TSM_Log::messages($entity, $missing);
        $reasons = [];
        foreach ($missing as $id) {
            $last = isset($before[$id]) ? $before[$id] : null;
            if (! $last) {
                $reasons[$id] = __('Not sent yet.', 'totalshop-migrator');
            } elseif ($last['status'] === 'imported') {
                $reasons[$id] = __('Was moved earlier, but is no longer in TotalShop (deleted there?).', 'totalshop-migrator');
            } elseif ($last['status'] === 'skipped') {
                $reasons[$id] = (string) $last['message'];
            } else {
                $reasons[$id] = $last['message'] ? (string) $last['message'] : __('Not in TotalShop.', 'totalshop-migrator');
            }
            TSM_Log::record($entity, $id, 'missing', null, $reasons[$id]);
        }
        foreach ($failed as $id => $error) {
            TSM_Log::record($entity, $id, 'failed', null, $error);
        }
        update_option('tsm_missing_'.$entity, $missing, false);

        $problems = [];
        foreach (array_slice(array_keys($failed), 0, 200) as $id) {
            $problems[] = ['id' => $id, 'label' => self::label($entity, $id), 'state' => 'failed', 'error' => $failed[$id]];
        }
        foreach (array_slice($missing, 0, max(0, 200 - count($problems))) as $id) {
            $problems[] = ['id' => $id, 'label' => self::label($entity, $id), 'state' => 'missing', 'error' => $reasons[$id]];
        }

        $result = [
            'entity' => $entity,
            'woocommerce' => count($ids),
            'ok' => $ok,
            'failed' => count($failed),
            'missing' => count($missing),
            'problems' => $problems,
            'checked_at' => current_time('mysql'),
        ];
        update_option('tsm_check_'.$entity, $result, false);

        return $result;
    }

    /** A human name for a record, so the merchant knows what failed. */
    public static function label($entity, $id)
    {
        // WordPress stores names HTML-encoded ("Block &amp; Brick"); the page shows them as plain text.
        return html_entity_decode(self::raw_label($entity, $id), ENT_QUOTES, 'UTF-8');
    }

    private static function raw_label($entity, $id)
    {
        switch ($entity) {
            case 'category':
                $term = get_term($id, 'product_cat');

                return $term && ! is_wp_error($term) ? $term->name : '#'.$id;
            case 'product':
                return get_the_title($id) ?: '#'.$id;
            case 'customer':
                $user = get_userdata($id);

                return $user ? $user->user_email : '#'.$id;
            case 'order':
                $order = wc_get_order($id);

                return $order ? '#'.$order->get_order_number() : '#'.$id;
        }

        return '#'.$id;
    }
}
