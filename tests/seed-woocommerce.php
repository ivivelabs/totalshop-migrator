<?php
/**
 * Test data for trying the migrator on a throwaway WordPress:  wp eval-file seed-woocommerce.php
 * Never run this on a real shop.
 */
if (! defined('ABSPATH') || ! function_exists('wc_create_order')) {
    exit("Run with: wp eval-file seed-woocommerce.php (WooCommerce must be active)\n");
}

function tsm_seed_image($name, $rgb)
{
    $im = imagecreatetruecolor(120, 120);
    imagefill($im, 0, 0, imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]));
    $upload = wp_upload_dir();
    $path = $upload['path'].'/'.$name.'.png';
    imagepng($im, $path);
    $id = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => $name, 'post_status' => 'inherit'], $path);
    require_once ABSPATH.'wp-admin/includes/image.php';
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $path));

    return $id;
}

// Categories: "Shirts" is created BEFORE its parent "Clothing", so ids are out of order.
$shirts = wp_insert_term('Shirts', 'product_cat')['term_id'];
$clothing = wp_insert_term('Clothing', 'product_cat')['term_id'];
wp_update_term($shirts, 'product_cat', ['parent' => $clothing]);
$tea = wp_insert_term('Café & Tea', 'product_cat')['term_id'];

// Global attribute (taxonomy) for colours.
$attr_id = wc_create_attribute(['name' => 'Color', 'slug' => 'color']);
register_taxonomy('pa_color', ['product']);
foreach (['Red', 'Navy Blue'] as $c) {
    wp_insert_term($c, 'pa_color');
}

// Simple product with image + gallery and a sale price.
$p = new WC_Product_Simple();
$p->set_props(['name' => 'Classic Mug', 'sku' => 'MUG-1', 'regular_price' => '450', 'sale_price' => '399', 'manage_stock' => true, 'stock_quantity' => 12, 'category_ids' => [$tea], 'short_description' => 'Holds tea.']);
$p->set_image_id(tsm_seed_image('mug', [200, 30, 30]));
$p->set_gallery_image_ids([tsm_seed_image('mug-side', [30, 30, 200])]);
$mug = $p->save();

// Variable product: global colour attribute + custom size attribute.
$color = new WC_Product_Attribute();
$color->set_id($attr_id);
$color->set_name('pa_color');
$color->set_options(array_map(function ($n) { return get_term_by('name', $n, 'pa_color')->term_id; }, ['Red', 'Navy Blue']));
$color->set_variation(true);
$color->set_visible(true);
$size = new WC_Product_Attribute();
$size->set_name('Size');
$size->set_options(['M', 'L']);
$size->set_variation(true);
$size->set_visible(true);

$v = new WC_Product_Variable();
$v->set_props(['name' => 'Polo Shirt', 'sku' => 'POLO', 'category_ids' => [$shirts], 'description' => '<p>100% cotton</p>']);
$v->set_attributes([$color, $size]);
$polo = $v->save();
$variations = [];
foreach ([['red', 'M', '1200', '999', 5], ['navy-blue', 'L', '1250', '', 0]] as $i => $row) {
    $var = new WC_Product_Variation();
    $var->set_parent_id($polo);
    $var->set_attributes(['pa_color' => $row[0], 'size' => $row[1]]);
    $var->set_props(['sku' => 'POLO-'.$i, 'regular_price' => $row[2], 'sale_price' => $row[3], 'manage_stock' => true, 'stock_quantity' => $row[4]]);
    $variations[] = $var->save();
}
WC_Product_Variable::sync($polo);

// Draft product and one that will be deleted after it was ordered.
$d = new WC_Product_Simple();
$d->set_props(['name' => 'Upcoming Hoodie', 'regular_price' => '2200', 'status' => 'draft', 'category_ids' => [$clothing]]);
$d->save();
$gone = new WC_Product_Simple();
$gone->set_props(['name' => 'Discontinued Cap', 'sku' => 'CAP-OLD', 'regular_price' => '300']);
$gone_id = $gone->save();

// Customers with phones in different formats, and one without a phone.
$customers = [];
foreach ([['rahim', 'Rahim', 'Uddin', '+880 1712-345678', 'Dhaka'], ['karim', 'Karim', 'Mia', '01812345679', 'Chattogram'], ['nophone', 'Nadia', 'Islam', '', 'Sylhet']] as $c) {
    $id = wc_create_new_customer($c[0].'@e2e.test', $c[0], 'pass1234');
    $cu = new WC_Customer($id);
    $cu->set_props(['first_name' => $c[1], 'last_name' => $c[2], 'billing_first_name' => $c[1], 'billing_last_name' => $c[2], 'billing_phone' => $c[3], 'billing_city' => $c[4], 'billing_address_1' => 'House 7, Road 3', 'billing_email' => $c[0].'@e2e.test']);
    $cu->save();
    $customers[] = $id;
}

function tsm_seed_order($customer_id, $lines, $status, $billing, $days_ago, $paid = false)
{
    $order = wc_create_order(['customer_id' => $customer_id]);
    foreach ($lines as $line) {
        $order->add_product(wc_get_product($line[0]), $line[1]);
    }
    $order->set_address($billing, 'billing');
    $order->set_payment_method('cod');
    $order->set_payment_method_title('Cash on delivery');
    $order->set_date_created(time() - $days_ago * DAY_IN_SECONDS);
    if ($paid) {
        $order->set_date_paid(time() - $days_ago * DAY_IN_SECONDS + 600);
    }
    $order->calculate_totals();
    $order->set_status($status);
    $order->save();

    return $order->get_id();
}

$rahim = ['first_name' => 'Rahim', 'last_name' => 'Uddin', 'phone' => '+880 1712-345678', 'email' => 'rahim@e2e.test', 'address_1' => 'House 7, Road 3', 'city' => 'Dhaka'];
tsm_seed_order($customers[0], [[$mug, 2], [$variations[0], 1]], 'completed', $rahim, 40, true);
tsm_seed_order($customers[0], [[$gone_id, 1]], 'processing', $rahim, 20);
tsm_seed_order($customers[1], [[$variations[1], 1]], 'refunded', ['first_name' => 'Karim', 'phone' => '01812345679', 'city' => 'Chattogram'], 15, true);
tsm_seed_order(0, [[$mug, 1]], 'cancelled', ['first_name' => 'Guest', 'last_name' => 'Buyer', 'phone' => '01999888777', 'email' => 'guest@e2e.test', 'address_1' => 'Flat 2B', 'city' => 'Khulna'], 5);
tsm_seed_order(0, [[$mug, 3]], 'on-hold', ['first_name' => 'Walk-in', 'phone' => '01555000111', 'city' => 'Rajshahi'], 1);
tsm_seed_order(0, [[$mug, 1]], 'checkout-draft', ['first_name' => 'Draft'], 0);

wp_delete_post($gone_id, true); // the processing order still names it

echo "Seeded: 3 categories, 4 products (+2 variations, 1 deleted), 3 customers, 6 orders (1 is a checkout draft).\n";
