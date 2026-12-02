<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reads WooCommerce data and shapes it the way the TotalShop import API expects.
 * Read-only: nothing on the WordPress side is ever changed.
 */
class TSM_Export
{
    /** Migration order: each step only links to things moved in an earlier step. */
    const ENTITIES = ['category', 'product', 'customer', 'order'];

    /** @return int[] Every WooCommerce id of this kind, in the order they should be sent. */
    public static function ids($entity)
    {
        switch ($entity) {
            case 'category':
                return self::category_ids();
            case 'product':
                return array_map('intval', wc_get_products([
                    'limit' => -1,
                    'status' => ['publish', 'draft', 'pending', 'private'],
                    'type' => array_keys(wc_get_product_types()),
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'return' => 'ids',
                ]));
            case 'customer':
                return array_map('intval', get_users([
                    'role__in' => ['customer'],
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'fields' => 'ID',
                ]));
            case 'order':
                $statuses = array_diff(array_keys(wc_get_order_statuses()), ['wc-checkout-draft']);

                return array_map('intval', wc_get_orders([
                    'limit' => -1,
                    'type' => 'shop_order',
                    'status' => $statuses,
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'return' => 'ids',
                ]));
        }

        return [];
    }

    /** @return array|null Null when the record no longer exists. */
    public static function build($entity, $id)
    {
        switch ($entity) {
            case 'category':
                return self::category($id);
            case 'product':
                return self::product($id);
            case 'customer':
                return self::customer($id);
            case 'order':
                return self::order($id);
        }

        return null;
    }

    // ------------------------------------------------------------ categories

    /** Parents before children, so every child can be linked to its parent. */
    private static function category_ids()
    {
        $terms = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'fields' => 'id=>parent']);
        if (is_wp_error($terms)) {
            return [];
        }

        $children = [];
        foreach ($terms as $id => $parent) {
            $parent = isset($terms[$parent]) ? (int) $parent : 0;
            $children[$parent][] = (int) $id;
        }

        $ordered = [];
        $queue = isset($children[0]) ? $children[0] : [];
        sort($queue);
        while ($queue) {
            $id = array_shift($queue);
            $ordered[] = $id;
            if (! empty($children[$id])) {
                sort($children[$id]);
                $queue = array_merge($queue, $children[$id]);
            }
        }

        return $ordered;
    }

    private static function category($id)
    {
        $term = get_term((int) $id, 'product_cat');
        if (! $term || is_wp_error($term)) {
            return null;
        }

        $image_id = (int) get_term_meta($term->term_id, 'thumbnail_id', true);

        return [
            'id' => (int) $term->term_id,
            'name' => html_entity_decode($term->name, ENT_QUOTES),
            'slug' => $term->slug,
            'parent_id' => (int) $term->parent,
            'description' => $term->description,
            'sort_order' => (int) get_term_meta($term->term_id, 'order', true),
            'image' => $image_id ? wp_get_attachment_url($image_id) : null,
        ];
    }

    // ------------------------------------------------------------ products

    private static function product($id)
    {
        $product = wc_get_product((int) $id);
        if (! $product) {
            return null;
        }

        $images = [];
        foreach (array_merge([$product->get_image_id()], $product->get_gallery_image_ids()) as $image_id) {
            $url = $image_id ? wp_get_attachment_url($image_id) : false;
            if ($url) {
                $images[] = $url;
            }
        }

        $tags = [];
        foreach ($product->get_tag_ids() as $tag_id) {
            $tag = get_term($tag_id, 'product_tag');
            if ($tag && ! is_wp_error($tag)) {
                $tags[] = html_entity_decode($tag->name, ENT_QUOTES);
            }
        }

        $data = [
            'id' => $product->get_id(),
            'name' => html_entity_decode($product->get_name(), ENT_QUOTES),
            'slug' => $product->get_slug(),
            'sku' => $product->get_sku(),
            'type' => $product->get_type(),
            'status' => $product->get_status(),
            'featured' => $product->is_featured(),
            'virtual' => $product->is_virtual(),
            'description' => $product->get_description(),
            'short_description' => $product->get_short_description(),
            'regular_price' => $product->get_regular_price(),
            'sale_price' => $product->get_sale_price(),
            'manage_stock' => $product->get_manage_stock(),
            'stock_quantity' => $product->get_stock_quantity(),
            'stock_status' => $product->get_stock_status(),
            'weight' => $product->get_weight(),
            'length' => $product->get_length(),
            'width' => $product->get_width(),
            'height' => $product->get_height(),
            'category_ids' => array_map('intval', $product->get_category_ids()),
            'tags' => $tags,
            'images' => array_values(array_unique($images)),
            'permalink' => get_permalink($product->get_id()),
            'variations' => [],
        ];

        if ($product->is_type('variable')) {
            foreach ($product->get_children() as $variation_id) {
                $variation = wc_get_product($variation_id);
                if ($variation) {
                    $data['variations'][] = self::variation($product, $variation);
                }
            }
        }

        return $data;
    }

    private static function variation($parent, $variation)
    {
        $attributes = [];
        foreach ($variation->get_variation_attributes() as $key => $value) {
            $taxonomy = str_replace('attribute_', '', $key);
            $option = $value;
            if ($value !== '' && taxonomy_exists($taxonomy)) {
                $term = get_term_by('slug', $value, $taxonomy);
                $option = $term ? $term->name : $value;
            }
            $attributes[] = [
                'name' => wc_attribute_label($taxonomy, $parent),
                'option' => html_entity_decode((string) $option, ENT_QUOTES),
            ];
        }

        // A variation without its own stock uses the parent's.
        $manages_own_stock = $variation->get_manage_stock() === true;

        return [
            'id' => $variation->get_id(),
            'sku' => $variation->get_sku(),
            'status' => $variation->get_status(),
            'regular_price' => $variation->get_regular_price(),
            'sale_price' => $variation->get_sale_price(),
            'manage_stock' => $manages_own_stock,
            'stock_quantity' => $manages_own_stock ? $variation->get_stock_quantity() : $parent->get_stock_quantity(),
            'weight' => $variation->get_weight(),
            'attributes' => $attributes,
            'image' => $variation->get_image_id() ? wp_get_attachment_url($variation->get_image_id()) : null,
        ];
    }

    // ------------------------------------------------------------ customers

    private static function customer($id)
    {
        $user = get_userdata((int) $id);
        if (! $user) {
            return null;
        }
        $customer = new WC_Customer((int) $id);

        return [
            'id' => (int) $id,
            'first_name' => $customer->get_first_name(),
            'last_name' => $customer->get_last_name(),
            'display_name' => $user->display_name,
            'email' => $customer->get_email() ? $customer->get_email() : $user->user_email,
            'date_created' => self::date($customer->get_date_created()),
            'billing' => $customer->get_billing(),
            'shipping' => $customer->get_shipping(),
        ];
    }

    // ------------------------------------------------------------ orders

    private static function order($id)
    {
        $order = wc_get_order((int) $id);
        if (! $order || $order->get_type() !== 'shop_order') {
            return null;
        }

        $items = [];
        foreach ($order->get_items('line_item') as $item) {
            $product = $item->get_product();
            $variation_name = '';
            if ($product && $product->is_type('variation')) {
                $variation_name = wc_get_formatted_variation($product, true, false, false);
            }

            $items[] = [
                'product_id' => (int) $item->get_product_id(),
                'variation_id' => (int) $item->get_variation_id(),
                'name' => html_entity_decode($item->get_name(), ENT_QUOTES),
                'variation_name' => html_entity_decode(wp_strip_all_tags((string) $variation_name), ENT_QUOTES),
                'sku' => $product ? $product->get_sku() : '',
                'quantity' => (int) $item->get_quantity(),
                'subtotal' => wc_format_decimal($item->get_subtotal()),
                'total' => wc_format_decimal($item->get_total()),
                'total_tax' => wc_format_decimal($item->get_total_tax()),
            ];
        }

        return [
            'id' => $order->get_id(),
            'number' => (string) $order->get_order_number(),
            'status' => $order->get_status(),
            'currency' => $order->get_currency(),
            'date_created' => self::date($order->get_date_created()),
            'date_modified' => self::date($order->get_date_modified()),
            'date_paid' => self::date($order->get_date_paid()),
            'payment_method' => $order->get_payment_method(),
            'payment_method_title' => $order->get_payment_method_title(),
            'transaction_id' => $order->get_transaction_id(),
            'customer_id' => (int) $order->get_customer_id(),
            'customer_note' => $order->get_customer_note(),
            'billing' => $order->get_address('billing'),
            'shipping' => $order->get_address('shipping'),
            'discount_total' => wc_format_decimal($order->get_discount_total()),
            'shipping_total' => wc_format_decimal($order->get_shipping_total()),
            'total_tax' => wc_format_decimal($order->get_total_tax()),
            'total' => wc_format_decimal($order->get_total()),
            'items' => $items,
        ];
    }

    /** Always UTC, so TotalShop gets the exact moment whatever the site's timezone. */
    private static function date($date)
    {
        return $date ? gmdate('Y-m-d\TH:i:s\Z', $date->getTimestamp()) : null;
    }
}
