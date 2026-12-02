<?php

if (! defined('ABSPATH')) {
    exit;
}

/** Talks to the TotalShop import API with the store's API key. */
class TSM_Api
{
    public static function settings()
    {
        $settings = wp_parse_args(get_option('tsm_settings', []), [
            'url' => '',
            'api_key' => '',
            'store_name' => '',
            'connected_at' => '',
        ]);
        if (self::fixed_url()) {
            $settings['url'] = self::fixed_url();
        }

        return $settings;
    }

    /**
     * A build of the plugin for one TotalShop installation sets its address here (or in
     * wp-config.php), so the merchant only sees the Connect button.
     */
    public static function fixed_url()
    {
        return defined('TSM_TOTALSHOP_URL') ? untrailingslashit((string) TSM_TOTALSHOP_URL) : '';
    }

    /** https://app.example.com  ->  https://app.example.com/api/v1/import/woocommerce */
    public static function base_url()
    {
        $url = untrailingslashit(trim((string) self::settings()['url']));
        if ($url === '') {
            return '';
        }
        $url = preg_replace('#/api/v1(/import/woocommerce)?$#', '', $url);

        return $url.'/api/v1/import/woocommerce';
    }

    /**
     * @return array|WP_Error Decoded JSON on success.
     */
    public static function request($method, $path, $body = null)
    {
        $settings = self::settings();
        if (self::base_url() === '' || $settings['api_key'] === '') {
            return new WP_Error('tsm_not_configured', __('Connect to TotalShop first.', 'totalshop-migrator'));
        }

        $args = [
            'method' => $method,
            'timeout' => 180,
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'X-Api-Key' => $settings['api_key'],
            ],
        ];
        if ($body !== null) {
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request(self::base_url().'/'.ltrim($path, '/'), $args);
        if (is_wp_error($response)) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $json = json_decode(wp_remote_retrieve_body($response), true);

        if ($code === 401 || $code === 403) {
            $message = __('TotalShop no longer accepts this connection (it was disconnected or the store is inactive). Disconnect and connect again.', 'totalshop-migrator');

            return new WP_Error('tsm_auth', $message);
        }
        if ($code === 429) {
            return new WP_Error('tsm_slow_down', __('TotalShop asked us to slow down. Waiting and trying again…', 'totalshop-migrator'));
        }
        if ($code < 200 || $code >= 300 || ! is_array($json)) {
            $message = is_array($json) && ! empty($json['message']) ? $json['message'] : sprintf(__('TotalShop answered with HTTP %d.', 'totalshop-migrator'), $code);

            return new WP_Error('tsm_http', $message);
        }

        return $json;
    }
}
