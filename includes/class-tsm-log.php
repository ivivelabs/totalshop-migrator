<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * What happened to every WooCommerce record: sent and imported, or failed with the reason.
 * One row per (entity, WooCommerce id); a retry overwrites the row.
 */
class TSM_Log
{
    const DB_VERSION = '1';

    public static function table()
    {
        global $wpdb;

        return $wpdb->prefix.'tsm_log';
    }

    public static function install()
    {
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';

        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
            entity varchar(20) NOT NULL,
            wc_id bigint(20) unsigned NOT NULL,
            status varchar(20) NOT NULL,
            ts_id bigint(20) unsigned NULL,
            message text NULL,
            warnings text NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (entity, wc_id),
            KEY entity_status (entity, status)
        ) {$charset};");

        update_option('tsm_db_version', self::DB_VERSION, false);
    }

    public static function maybe_upgrade()
    {
        if (get_option('tsm_db_version') !== self::DB_VERSION) {
            self::install();
        }
    }

    public static function record($entity, $wc_id, $status, $ts_id = null, $message = null, $warnings = [])
    {
        global $wpdb;

        $wpdb->replace(self::table(), [
            'entity' => $entity,
            'wc_id' => (int) $wc_id,
            'status' => $status,
            'ts_id' => $ts_id ? (int) $ts_id : null,
            'message' => $message ? mb_substr((string) $message, 0, 2000) : null,
            'warnings' => $warnings ? wp_json_encode(array_values($warnings)) : null,
            'updated_at' => current_time('mysql', true),
        ]);
    }

    /** @return array<string, int> status => count */
    public static function counts($entity)
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) AS n FROM '.self::table().' WHERE entity = %s GROUP BY status', $entity));
        $counts = [];
        foreach ($rows as $row) {
            $counts[$row->status] = (int) $row->n;
        }

        return $counts;
    }

    public static function ids_with_status($entity, $status)
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT wc_id FROM '.self::table().' WHERE entity = %s AND status = %s ORDER BY wc_id', $entity, $status)));
    }

    /**
     * Last known state of these records on this site.
     *
     * @param int[] $ids
     * @return array<int, array{status: string, message: ?string}>
     */
    public static function messages($entity, array $ids)
    {
        global $wpdb;
        if (! $ids) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT wc_id, status, message FROM '.self::table().' WHERE entity = %s AND wc_id IN ('.implode(',', $chunk).')',
                $entity
            ));
            foreach ($rows as $row) {
                $out[(int) $row->wc_id] = ['status' => $row->status, 'message' => $row->message];
            }
        }

        return $out;
    }

    public static function recent($limit = 50)
    {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM ".self::table()." WHERE status = 'failed' OR warnings IS NOT NULL ORDER BY updated_at DESC LIMIT %d",
            $limit
        ));
    }

    public static function clear()
    {
        global $wpdb;
        $wpdb->query('TRUNCATE TABLE '.self::table());
    }
}
