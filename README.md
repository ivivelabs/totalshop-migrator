# TotalShop Migrator (WordPress plugin)

Moves a WooCommerce shop into a TotalShop store, then checks that everything arrived.

## Install

1. In WordPress: **Plugins → Add New → Upload Plugin**, choose `totalshop-migrator.zip`, then activate it.
2. Open **WooCommerce → TotalShop Migrator**, enter your TotalShop address and press **Connect to TotalShop**.
3. Log in to TotalShop if asked, choose the store to import into and press **Approve**. You land back in
   WordPress, connected. No API key to copy.

Only a store owner or admin can approve. The connection uses a key that can only import; **Disconnect**
switches it off (it is also listed under Settings → API Keys in TotalShop).

A build for one TotalShop installation can fix the address so merchants only see the button: add
`define('TSM_TOTALSHOP_URL', 'https://your-totalshop-address');` near the top of `totalshop-migrator.php`
(or in `wp-config.php`).

## Use

- **Start migration** sends, in this order: categories → products (with variations and photos) → customers → orders.
  Keep the page open while it runs. **Pause** stops after the current batch.
- **Check now** compares every WooCommerce record with TotalShop. For each type it shows how many are in
  WooCommerce, how many are in TotalShop, how many failed and how many are missing, with the reason for each one.
- **Retry failed & missing only** sends just those records again.

Running it again is safe: records already moved are updated instead of copied twice, and orders that are
already in TotalShop are never changed (so work done there is kept).

## What moves

| WooCommerce | TotalShop |
| --- | --- |
| Product categories (with parent/child) | Categories |
| Products, variations (attributes, prices, stock), up to 10 photos, tags | Products and variants |
| Customers (registered users) | Customers (matched by phone, then email, if they already exist) |
| Orders (all statuses except checkout drafts), with their lines | Orders, numbered `WC-<number>`; guest buyers become customers |

Order statuses: pending → pending, processing → processing, on-hold → on hold, completed → completed (paid),
cancelled → cancelled, refunded → returned (refunded), failed → failed.
Imported orders do not send SMS, book couriers or change stock.

Nothing on the WordPress site is changed. The plugin keeps its own log in the `wp_tsm_log` table.

## Server side

The plugin calls `/api/v1/import/woocommerce/*` on TotalShop (`app/Domains/Import` in the totalshop repo), authenticated with the
key it received when connecting (`/connect/woocommerce` → one-time code → `connect/exchange` with PKCE). TotalShop records each WooCommerce id in `import_records`, which is what makes re-runs and the
check possible.

## Build the zip

WordPress expects the zip to contain a `totalshop-migrator/` folder. From the folder that holds this repo:

```bash
zip -r totalshop-migrator.zip totalshop-migrator -x "totalshop-migrator/.git/*" "totalshop-migrator/tests/*" "totalshop-migrator/*.zip"
```

## Testing

`tests/seed-woocommerce.php` fills a **throwaway** WordPress with sample shop data
(`wp eval-file tests/seed-woocommerce.php`). Never run it on a real shop. It is left out of the zip.
