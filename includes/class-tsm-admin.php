<?php

if (! defined('ABSPATH')) {
    exit;
}

/** WooCommerce → TotalShop Migrator screen and its AJAX actions. */
class TSM_Admin
{
    const CAP = 'manage_woocommerce';

    public function register()
    {
        add_action('admin_menu', [$this, 'menu'], 99);
        add_action('admin_post_tsm_connect', [$this, 'connect']);
        add_action('admin_post_tsm_connect_return', [$this, 'connect_return']);
        add_action('admin_post_tsm_disconnect', [$this, 'disconnect']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);

        foreach (['test', 'prepare', 'batch', 'check', 'clear_log'] as $action) {
            add_action('wp_ajax_tsm_'.$action, [$this, 'ajax_'.$action]);
        }
    }

    public function menu()
    {
        $parent = class_exists('WooCommerce') ? 'woocommerce' : 'tools.php';
        add_submenu_page($parent, __('TotalShop Migrator', 'totalshop-migrator'), __('TotalShop Migrator', 'totalshop-migrator'), self::CAP, 'totalshop-migrator', [$this, 'page']);
    }

    public function assets($hook)
    {
        if (strpos((string) $hook, 'totalshop-migrator') === false) {
            return;
        }
        wp_enqueue_style('tsm-admin', TSM_URL.'assets/admin.css', [], TSM_VERSION);
        wp_enqueue_script('tsm-admin', TSM_URL.'assets/admin.js', [], TSM_VERSION, true);
        wp_localize_script('tsm-admin', 'TSM', [
            'ajax' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('tsm'),
            'entities' => TSM_Export::ENTITIES,
            'batchSizes' => array_combine(TSM_Export::ENTITIES, array_map(['TSM_Runner', 'batch_size'], TSM_Export::ENTITIES)),
            'labels' => self::labels(),
            'i18n' => [
                'confirmAll' => __('Start moving everything to TotalShop? Records that are already there are updated, not duplicated. Orders that are already there are left as they are.', 'totalshop-migrator'),
                'confirmClear' => __('Clear the migration log on this site? Nothing in TotalShop is changed.', 'totalshop-migrator'),
                'done' => __('Finished', 'totalshop-migrator'),
                'paused' => __('Paused', 'totalshop-migrator'),
                'retrying' => __('Connection problem, trying again in %s s…', 'totalshop-migrator'),
            ],
        ]);
    }

    public static function labels()
    {
        return [
            'category' => __('Categories', 'totalshop-migrator'),
            'product' => __('Products', 'totalshop-migrator'),
            'customer' => __('Customers', 'totalshop-migrator'),
            'order' => __('Orders', 'totalshop-migrator'),
        ];
    }

    private static function page_url($args = [])
    {
        $base = admin_url(class_exists('WooCommerce') ? 'admin.php' : 'tools.php');

        return add_query_arg(array_merge(['page' => 'totalshop-migrator'], $args), $base);
    }

    private static function b64url($bytes)
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** "Connect to TotalShop": send the browser to TotalShop to pick a store and approve. */
    public function connect()
    {
        if (! current_user_can(self::CAP)) {
            wp_die(esc_html__('Not allowed.', 'totalshop-migrator'));
        }
        check_admin_referer('tsm_connect');

        $url = TSM_Api::fixed_url() ?: esc_url_raw(trim(wp_unslash($_POST['tsm_url'] ?? '')));
        if (! $url) {
            wp_safe_redirect(self::page_url(['tsm_notice' => 'no_url']));
            exit;
        }

        // PKCE: only this site, holding the verifier, can turn the code it gets back into a key.
        $verifier = self::b64url(random_bytes(32));
        $state = self::b64url(random_bytes(24));
        set_transient('tsm_connect_'.get_current_user_id(), ['state' => $state, 'verifier' => $verifier, 'url' => $url], 15 * MINUTE_IN_SECONDS);

        $settings = TSM_Api::settings();
        $settings['url'] = $url;
        update_option('tsm_settings', $settings, false);

        $authorize = untrailingslashit($url).'/connect/woocommerce?'.http_build_query([
            'site' => home_url('/'),
            'site_name' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            'return' => admin_url('admin-post.php?action=tsm_connect_return'),
            'state' => $state,
            'code_challenge' => self::b64url(hash('sha256', $verifier, true)),
        ]);

        // TotalShop is another site, so wp_safe_redirect would refuse it.
        wp_redirect($authorize); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        exit;
    }

    /** TotalShop sends the browser back here with a one-time code (or "cancelled"). */
    public function connect_return()
    {
        if (! current_user_can(self::CAP)) {
            wp_die(esc_html__('Not allowed.', 'totalshop-migrator'));
        }

        $pending = get_transient('tsm_connect_'.get_current_user_id());
        delete_transient('tsm_connect_'.get_current_user_id());
        $state = sanitize_text_field(wp_unslash($_GET['state'] ?? ''));

        // The state proves this answer belongs to the Connect press on this site, by this user.
        if (! $pending || $state === '' || ! hash_equals($pending['state'], $state)) {
            wp_safe_redirect(self::page_url(['tsm_notice' => 'expired']));
            exit;
        }
        if (! empty($_GET['error'])) {
            wp_safe_redirect(self::page_url(['tsm_notice' => 'cancelled']));
            exit;
        }

        $response = wp_remote_post(untrailingslashit($pending['url']).'/api/v1/import/woocommerce/connect/exchange', [
            'timeout' => 30,
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'body' => wp_json_encode([
                'code' => sanitize_text_field(wp_unslash($_GET['code'] ?? '')),
                'code_verifier' => $pending['verifier'],
                'site' => home_url('/'),
            ]),
        ]);
        $json = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);

        if (! is_array($json) || empty($json['success']) || empty($json['api_key'])) {
            $message = is_wp_error($response) ? $response->get_error_message() : (is_array($json) && ! empty($json['message']) ? $json['message'] : __('TotalShop did not confirm the connection.', 'totalshop-migrator'));
            set_transient('tsm_connect_error_'.get_current_user_id(), $message, 5 * MINUTE_IN_SECONDS);
            wp_safe_redirect(self::page_url(['tsm_notice' => 'failed']));
            exit;
        }

        update_option('tsm_settings', [
            'url' => $pending['url'],
            'api_key' => (string) $json['api_key'],
            'store_name' => (string) ($json['store']['name'] ?? ''),
            'connected_at' => current_time('mysql'),
        ], false);

        wp_safe_redirect(self::page_url(['tsm_notice' => 'connected']));
        exit;
    }

    public function disconnect()
    {
        if (! current_user_can(self::CAP)) {
            wp_die(esc_html__('Not allowed.', 'totalshop-migrator'));
        }
        check_admin_referer('tsm_disconnect');

        // Tell TotalShop to switch the key off; forget it here even if TotalShop can't be reached.
        TSM_Api::request('POST', 'disconnect');
        $settings = TSM_Api::settings();
        update_option('tsm_settings', ['url' => $settings['url'], 'api_key' => '', 'store_name' => '', 'connected_at' => ''], false);

        wp_safe_redirect(self::page_url(['tsm_notice' => 'disconnected']));
        exit;
    }

    public function page()
    {
        if (! current_user_can(self::CAP)) {
            return;
        }
        $settings = TSM_Api::settings();
        $has_key = $settings['api_key'] !== '';
        $labels = self::labels();
        ?>
        <div class="wrap tsm">
            <h1><?php esc_html_e('Move to TotalShop', 'totalshop-migrator'); ?></h1>
            <p class="tsm-lead"><?php esc_html_e('Copies your WooCommerce store into your TotalShop store in four steps: categories, products, customers, then orders. Nothing on this WordPress site is changed, and you can run it again at any time without creating duplicates.', 'totalshop-migrator'); ?></p>

            <?php if (! class_exists('WooCommerce')) : ?>
                <div class="notice notice-error"><p><?php esc_html_e('WooCommerce is not active, so there is nothing to move.', 'totalshop-migrator'); ?></p></div>
            <?php endif; ?>
            <?php $this->notice(); ?>

            <div class="tsm-card">
                <h2><span class="tsm-num">1</span><?php esc_html_e('Connect your TotalShop store', 'totalshop-migrator'); ?></h2>
                <?php if ($has_key) : ?>
                    <p class="tsm-connected">
                        <span class="dashicons dashicons-yes-alt"></span>
                        <?php echo wp_kses_post(sprintf(
                            /* translators: 1: store name, 2: TotalShop address */
                            __('Connected to <strong>%1$s</strong> on %2$s', 'totalshop-migrator'),
                            esc_html($settings['store_name'] ?: __('your store', 'totalshop-migrator')),
                            esc_html(preg_replace('#^https?://#', '', $settings['url']))
                        )); ?>
                    </p>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="tsm-inline-form">
                        <input type="hidden" name="action" value="tsm_disconnect">
                        <?php wp_nonce_field('tsm_disconnect'); ?>
                        <button type="button" class="button" id="tsm-test"><?php esc_html_e('Test connection', 'totalshop-migrator'); ?></button>
                        <button type="submit" class="button-link tsm-danger-link" onclick="return confirm('<?php echo esc_js(__('Disconnect from TotalShop? Data already moved stays there.', 'totalshop-migrator')); ?>');"><?php esc_html_e('Disconnect', 'totalshop-migrator'); ?></button>
                        <span id="tsm-test-result" class="tsm-inline"></span>
                    </form>
                <?php else : ?>
                    <p class="description"><?php esc_html_e('You will log in to TotalShop, choose the store to move your shop into and press Approve. You do not need to copy any key.', 'totalshop-migrator'); ?></p>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="tsm_connect">
                        <?php wp_nonce_field('tsm_connect'); ?>
                        <?php if (! TSM_Api::fixed_url()) : ?>
                            <p>
                                <label for="tsm_url" class="tsm-label"><?php esc_html_e('TotalShop address', 'totalshop-migrator'); ?></label>
                                <input type="url" class="regular-text" id="tsm_url" name="tsm_url" value="<?php echo esc_attr($settings['url']); ?>" placeholder="https://your-totalshop-address.com" required>
                            </p>
                        <?php endif; ?>
                        <p><button type="submit" class="button button-primary button-hero"><?php esc_html_e('Connect to TotalShop', 'totalshop-migrator'); ?></button></p>
                    </form>
                <?php endif; ?>
            </div>

            <div class="tsm-card">
                <h2><span class="tsm-num">2</span><?php esc_html_e('Move your data', 'totalshop-migrator'); ?></h2>
                <p class="description"><?php esc_html_e('Keep this page open while it runs. If you close it, press Start again: records already moved are updated, not copied twice.', 'totalshop-migrator'); ?></p>
                <fieldset class="tsm-steps">
                    <?php foreach ($labels as $entity => $label) : ?>
                        <label><input type="checkbox" class="tsm-entity" value="<?php echo esc_attr($entity); ?>" checked> <?php echo esc_html($label); ?></label>
                    <?php endforeach; ?>
                </fieldset>
                <table class="widefat tsm-progress">
                    <tbody>
                    <?php foreach ($labels as $entity => $label) : ?>
                        <tr data-entity="<?php echo esc_attr($entity); ?>">
                            <td class="tsm-step-name"><?php echo esc_html($label); ?></td>
                            <td><div class="tsm-bar"><span></span></div></td>
                            <td class="tsm-step-text">—</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p>
                    <button type="button" class="button button-primary" id="tsm-start" <?php disabled(! $has_key); ?>><?php esc_html_e('Start migration', 'totalshop-migrator'); ?></button>
                    <button type="button" class="button" id="tsm-retry" <?php disabled(! $has_key); ?>><?php esc_html_e('Retry failed & missing only', 'totalshop-migrator'); ?></button>
                    <button type="button" class="button" id="tsm-pause" disabled><?php esc_html_e('Pause', 'totalshop-migrator'); ?></button>
                    <span id="tsm-status" class="tsm-inline"></span>
                </p>
                <div id="tsm-live" class="tsm-live" hidden></div>
            </div>

            <div class="tsm-card">
                <h2><span class="tsm-num">3</span><?php esc_html_e('Check that everything arrived', 'totalshop-migrator'); ?></h2>
                <p class="description"><?php esc_html_e('Compares every WooCommerce record with your TotalShop store and lists anything that failed or is missing, with the reason.', 'totalshop-migrator'); ?></p>
                <table class="widefat striped tsm-check">
                    <thead><tr>
                        <th><?php esc_html_e('Data', 'totalshop-migrator'); ?></th>
                        <th><?php esc_html_e('In WooCommerce', 'totalshop-migrator'); ?></th>
                        <th><?php esc_html_e('In TotalShop', 'totalshop-migrator'); ?></th>
                        <th><?php esc_html_e('Failed', 'totalshop-migrator'); ?></th>
                        <th><?php esc_html_e('Missing', 'totalshop-migrator'); ?></th>
                        <th><?php esc_html_e('Result', 'totalshop-migrator'); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($labels as $entity => $label) :
                        $last = get_option('tsm_check_'.$entity); ?>
                        <tr data-entity="<?php echo esc_attr($entity); ?>">
                            <td><?php echo esc_html($label); ?></td>
                            <td class="c-woo"><?php echo $last ? (int) $last['woocommerce'] : '—'; ?></td>
                            <td class="c-ok"><?php echo $last ? (int) $last['ok'] : '—'; ?></td>
                            <td class="c-failed"><?php echo $last ? (int) $last['failed'] : '—'; ?></td>
                            <td class="c-missing"><?php echo $last ? (int) $last['missing'] : '—'; ?></td>
                            <td class="c-result"><?php echo $last ? esc_html(sprintf(__('Checked %s', 'totalshop-migrator'), $last['checked_at'])) : esc_html__('Not checked yet', 'totalshop-migrator'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p>
                    <button type="button" class="button button-primary" id="tsm-check" <?php disabled(! $has_key); ?>><?php esc_html_e('Check now', 'totalshop-migrator'); ?></button>
                    <span id="tsm-check-status" class="tsm-inline"></span>
                </p>
                <div id="tsm-problems"></div>
            </div>

            <p class="tsm-footer">
                <button type="button" class="button-link" id="tsm-clear-log"><?php esc_html_e('Clear migration log on this site', 'totalshop-migrator'); ?></button>
            </p>
        </div>
        <?php
    }

    private function notice()
    {
        $notice = sanitize_key(wp_unslash($_GET['tsm_notice'] ?? ''));
        $messages = [
            'connected' => ['success', __('Connected. You can start moving your data now.', 'totalshop-migrator')],
            'disconnected' => ['success', __('Disconnected. The key this site used no longer works in TotalShop.', 'totalshop-migrator')],
            'cancelled' => ['warning', __('Connection cancelled in TotalShop.', 'totalshop-migrator')],
            'expired' => ['error', __('That connection attempt expired or did not start here. Press Connect again.', 'totalshop-migrator')],
            'no_url' => ['error', __('Enter your TotalShop address first.', 'totalshop-migrator')],
            'failed' => ['error', (string) get_transient('tsm_connect_error_'.get_current_user_id()) ?: __('Could not connect.', 'totalshop-migrator')],
        ];
        if (! isset($messages[$notice])) {
            return;
        }
        printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($messages[$notice][0]), esc_html($messages[$notice][1]));
    }

    // ------------------------------------------------------------ AJAX

    private function guard()
    {
        if (! current_user_can(self::CAP)) {
            wp_send_json_error(['message' => __('Not allowed.', 'totalshop-migrator')], 403);
        }
        check_ajax_referer('tsm', 'nonce');
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
    }

    private function entity()
    {
        $entity = sanitize_key(wp_unslash($_POST['entity'] ?? ''));
        if (! in_array($entity, TSM_Export::ENTITIES, true)) {
            wp_send_json_error(['message' => 'Unknown data type.'], 400);
        }

        return $entity;
    }

    public function ajax_test()
    {
        $this->guard();
        $response = TSM_Api::request('GET', 'ping');
        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()]);
        }
        wp_send_json_success([
            'store' => $response['store']['name'] ?? ('#'.($response['store']['id'] ?? '?')),
            'summary' => $response['summary'] ?? [],
        ]);
    }

    public function ajax_prepare()
    {
        $this->guard();
        $mode = ($_POST['mode'] ?? '') === 'retry' ? 'retry' : 'all';
        wp_send_json_success(TSM_Runner::prepare($this->entity(), $mode));
    }

    public function ajax_batch()
    {
        $this->guard();
        $result = TSM_Runner::batch($this->entity(), absint($_POST['offset'] ?? 0), ! empty($_POST['give_up']), absint($_POST['size'] ?? 0));
        wp_send_json_success($result);
    }

    public function ajax_check()
    {
        $this->guard();
        $result = TSM_Runner::check($this->entity());
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }
        wp_send_json_success($result);
    }

    public function ajax_clear_log()
    {
        $this->guard();
        TSM_Log::clear();
        foreach (TSM_Export::ENTITIES as $entity) {
            delete_option('tsm_check_'.$entity);
            delete_option('tsm_missing_'.$entity);
            delete_option('tsm_queue_'.$entity);
        }
        wp_send_json_success();
    }
}
