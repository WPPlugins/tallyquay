=== Tallyquay – Inventory Management & Stock History for WooCommerce ===
Contributors: zydeno
Donate link: https://zydeno.com/donate/?from=tallyquay
Tags: woocommerce inventory management, stock management, woocommerce stock history, inventory log, reorder planning
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.9.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Inventory management for WooCommerce store managers. Review stock history, export the inventory log to CSV, and plan reorders.

== Description ==

Tallyquay works with WooCommerce's standard product types (simple, variable, grouped and external).
Products of other types, including subscriptions, bundles and bookings, are listed as not supported and skipped. The rest of the store keeps working. Sites with extensions that replace product storage or filter stock values get a site-wide notice when these changes prevent Tallyquay from verifying standard stock behavior.

Open **WooCommerce → Tallyquay** to review stock changes reported by WooCommerce, compare current balances with the last recorded values, and plan reorders.

* **Overview** shows low stock, out-of-stock products, recent movements and reorder estimates based on 30 days of WooCommerce orders, supplier lead time and safety cover.
* **Stock history** shows the reported delta, observed stock, reason and staff user. Order and item references appear when WooCommerce provides enough context. Filter by product name, SKU, reason, user or date, or download a CSV of current data.
* **Product stock adjustments** let an authorized editor preview and confirm an increase or decrease with a reason and an optional note. **Set to** calculates and displays the relative change at preview. The product editor shows up to 20 recent entries.
* **Drift** is a read-only consistency check that shows unsupported product types and differences between current WooCommerce stock and the last recorded balance.
* **Retention** keeps history indefinitely by default. Choose a retention period to purge older entries with WordPress scheduled tasks.

The seven-day movement card counts known, nonzero recorded changes across up to 1,000 recent history rows.

History begins with the first recorded stock report. Tallyquay uses WooCommerce's stock hooks for the Stock API, product saves, order reductions and restorations, and refund restocks. Direct database writes, skipped hooks, interrupted requests and failed ledger inserts can leave gaps.

On WordPress multisite, activate Tallyquay separately for each store site. History records stock movements only on sites where Tallyquay is active and its history schema is ready.

WooCommerce is a trademark of Automattic Inc. Tallyquay is not affiliated with or endorsed by WooCommerce or Automattic.

= Learn more =

* [Tallyquay product page](https://zydeno.com/apps/tallyquay-woocommerce-stock-history/)
* [Privacy](https://zydeno.com/tallyquay/wordpress/privacy.html)
* [Terms](https://zydeno.com/tallyquay/wordpress/terms.html)
* Support — support@zydeno.com

== Privacy ==

The ledger is stored in this site's database. It may contain order references, staff user IDs and adjustment notes. Tallyquay does not send this data to external services. Entries recorded as storefront checkout omit the shopper's user ID and may reference a WooCommerce order. History and CSV can resolve stored user IDs to current display names.

Shop-wide screens and CSV require both `manage_woocommerce` and `tallyquay_audit_inventory`. The latter is granted to the Administrator and Shop Manager roles on initial setup. Product editors can see stock history for products they can edit. Order references and free-text notes in the product editor require shop-wide audit access.

WordPress personal data exports include ledger entries attributed to the requested account. Erasure removes the account's attribution and notes from those entries. Quantities, dates and order references remain for the inventory record. WooCommerce handles personal data in the orders themselves. Keep personal information out of free-text notes. History is kept indefinitely by default. Change retention or choose deletion on uninstall in Tallyquay Settings.

Export and erasure use the standard WordPress callbacks with email and page number. Pages continue by ledger entry ID. As with WordPress core, the email identifies its current account. If an address has been reassigned while a request is pending, the request can apply to the new account.

The optional support card keeps only a small record of dates, a use count and your choice in your WordPress user meta and sends none of this information outside your site. The standard WordPress personal data export and erasure tools cover this record.

== Installation ==

1. Install and activate WooCommerce 9.1 or later for live inventory features.
2. Upload the `tallyquay` folder to `wp-content/plugins` and activate Tallyquay.
3. Open **WooCommerce → Tallyquay → Settings** to choose your lead time, safety cover and retention.
4. Open **Overview** to plan reorders, **History** to review movements, or **Drift** to compare balances.

== Frequently Asked Questions ==

= Does it change my stock? =

An authorized user's confirmed manual adjustment is Tallyquay's only stock write. History, forecasts and Drift are read-only views of stock.

= Does it work with HPOS and variable products? =

Tallyquay supports HPOS and legacy order storage. Pick the variation in the adjustment form. A variation that uses parent stock shares the parent's history and balance. A variation with its own stock has its own entries.

= What are the stock history search limits? =

The history user list shows up to 100 recorded users. Each request examines up to 500 history keys in the selected sort order. Name and SKU filters use the product and recorded parent on those rows. Select **Continue searching** when a portion of history contains no matches.

= Where is customer data stored? =

The inventory log stays in your WordPress database. Entries recorded as storefront checkout omit the shopper's user ID and may reference a WooCommerce order. See the Privacy section and https://zydeno.com/tallyquay/wordpress/privacy.html for details.

= Does it need an account or an external service? =

Use your existing WordPress account. Tallyquay runs on your site without an external service.

= Will I see history from before installation? =

Tallyquay starts recording with the first observed movement. Reorder estimates use qualifying WooCommerce orders from the 30 days ending at the displayed cut-off, by order creation date and current stock owner. Tallyquay starts another calculation when the estimate is an hour old. It displays the last finished estimate and its cut-off while the new calculation runs.

Turning off WooCommerce's global stock management pauses the forecast. Overview and reorder CSV keep showing stored stock and the last finished sales estimate with its cut-off. Turning stock management back on queues a fresh calculation.

= How are reorder quantities calculated? =

Tallyquay divides net 30-day sales by 30. It multiplies that daily rate by lead time plus safety-cover days, subtracts the current balance, and rounds up. The suggested quantity is at least zero. A negative balance can call for a reorder even with no recent sales.

**Overview** shows the estimate status and UTC cutoff. Use **Calculate now** to process a batch. Each tick selects up to 50 orders and handles up to 250 units of work across orders, refunds and their lines, with a two-second budget between steps. Large orders and refunds resume from the last processed item. An order contributes to the estimate after its full pass if it still qualifies. Valid WooCommerce stock reductions can exceed the ordered quantity. When a reduction is unavailable, the calculation uses the ordered quantity less linked refunds. If data is skipped or exceeds the calculation limits, **Estimate limited** appears and unknown totals stay blank.

The forecast handles up to 10,000 orders per window. Above that limit, Overview shows a notice and keeps the last finished estimate and its cutoff, if available. Overview and the reorder CSV mark each row as Forecast limited. If no products match the CSV filters, the file has one status row with empty product fields.

**Needs reorder only** is on by default. It includes items with zero or negative stock and items with a positive suggested order once sales estimates are available. Clear it to review all eligible products and variations that manage their own stock. Items with stock on hand and no sales rate appear last.

= Which CSV format should I choose? =

Use **CSV (comma)** for comma-separated fields and decimal points. Choose **CSV for Excel (semicolon)** if Excel uses semicolons and decimal commas in your regional settings. Both formats keep quantities numeric and protect text cells that could be interpreted as formulas. Each download uses current data, keeps the active filters and catalog batch where applicable, and has a UTC download time. Reorder exports also show the estimate status and cutoff. Rows and values can differ from the displayed list or change between parts.

To keep SKUs like 00123 exactly, import the CSV in Excel via Data → From Text/CSV and set the SKU column to Text.

Each part returns up to 250 rows. Follow **Next CSV part** or **Continue searching** to continue. History exports include reasons, observed stock, and available order and item IDs. Unknown quantities are blank.

= How do I adjust stock? =

In the product's **Stock history** box, enter an increase, a decrease or **Set to**. Choose a reason and add an optional note. Click **Preview adjustment** to see the selected product, the product whose stock will change, the current stock and the signed change. **Set to** calculates that change from the stock shown at preview. The change must fit the store's stock precision and be nonzero.

Confirm within 10 minutes. Each confirmation can be sent to WooCommerce only once. If the stock settings change the route before confirmation, open a new preview. Tallyquay then names the product whose current stock WooCommerce reports. If WooCommerce sends no stock report, check the product before opening a new preview. Other stock changes can affect the balance. Stock can go below zero.

Click **Reverse** on a manual adjustment to preview the opposite change. **Correction** is reserved for Reverse, and the preview shows the original entry number. Reverse works on the stock recorded in that entry. If the product now uses a different stock balance, make a manual adjustment instead. If a reversal is already linked, the preview shows its entry number. Confirm only if you want to send another change.

= Can I use a custom WooCommerce product data store? =

Tallyquay works with WooCommerce's standard product types (simple, variable, grouped and external). Products of other types, including subscriptions, bundles and bookings, are listed as not supported and skipped. Conflicting type names and slugs make stock unavailable for the affected products. Clear **Needs reorder only** in Overview to see their status in the catalog and its CSV. Sales through unsupported product types are skipped in forecasts, including when they draw on another product's stock.

Sites whose extensions replace product storage or filter stock values get a site-wide notice when these changes prevent Tallyquay from verifying standard stock behavior. Manual adjustments, Reverse, Drift and stock values in Overview and the reorder CSV require WooCommerce's default product, variable, variation and grouped stores. Only allowlisted WooCommerce core callbacks may be attached to store resolution, product-class selection (`woocommerce_product_class` and `woocommerce_product_type_query`), and the stock management, quantity and status getters. The allowed callbacks on `woocommerce_stock_amount` are `intval` (default) and `floatval` (for fractional stock). History still records supported WooCommerce stock reports, including balances reported by a custom store through WooCommerce's stock hooks.

Set, Add, Remove and Reverse require both the selected product and its stock owner to have one of the exact classes `WC_Product_Simple`, `WC_Product_Variable` or `WC_Product_Variation`. The selected product can use its own stock or, for a variation, its parent's stock. Preview and confirmation require one readable, usable stock row whose decimal value agrees with the loaded stock owner's quantity. If the readings differ, Tallyquay stops before sending the adjustment. Open a new preview to try again. Drift and the catalog read stored quantities directly.

= What does the ledger record? =

Tallyquay adds one row per supported WooCommerce stock report it captures. The row shows the reported change and the balance observed in the ledger insert for a standard CPT report, or the balance that WooCommerce reported through its stock hooks for a custom store. An absolute change may have an estimated delta, and the observed balance can include concurrent changes. Starting balances are labelled separately, and zero-change Stock API Set reports keep their reason. The history reflects the reports Tallyquay receives and can store. The single ledger insert can take as long as the database needs.

= What does Drift cover? =

In standard stock storage mode, Drift reads stock metadata directly from the database and compares it with the observation on the latest retained row for each stock owner it checks. Upgrades from 0.9.1 preserve the verified balances of manual adjustments and their Undo. History corrections and their Undo in 0.9.1 keep their bookkeeping balances without an observation. Drift scans up to 200 keys per request and shows the checked range. It can surface differences left by direct database changes and flags missing, duplicate, invalid or unavailable stock values and unavailable observations. Shared variation stock is checked through its parent. Changes that leave the balance equal to the last observation produce no discrepancy.

= What happens on uninstall? =

Uninstall clears settings, scheduled tasks, sales estimates and pending confirmations. The ledger is kept by default. On multisite, cleanup follows each site's deletion setting. Uninstall removes positive audit grants and preserves explicit denials. If history is retained, reinstalling restores audit access to the Administrator role unless it has an explicit denial. Shop Managers need a new grant to audit retained history.

= Which languages are available? =

The plugin is written in English and ready for translation. Translations are delivered through translate.wordpress.org.

== Screenshots ==

1. Inventory overview with stock alerts, recent movements, and a reorder list you can export to CSV.
2. Stock history showing quantity changes, reasons, order references, and recorded users, with filters and CSV export.

== Changelog ==

= 0.9.3 =
* Add Zydeno studio and support links and an optional support card on the Tallyquay screen.

= 0.9.2 =
* Record WooCommerce stock reports on active sites with a ready history schema. Keep zero-change Set reports and show current balance differences in read-only Drift.
* Apply manual adjustments and Reverse as relative WooCommerce stock changes with one-time confirmations.
* Forecast demand from 30 days of WooCommerce orders. Label current-data CSV parts with the download time and available forecast status and cutoff.
* Resume standard WordPress personal data exports and erasures by ledger ID.
* Restore Administrator audit access on keep-data reinstall and preserve explicit audit denials.
* Require WooCommerce 9.1 for the per-item stock restoration hook.

= 0.9.1 =
* Preserve revoked audit access when upgrading the database.
* Flag order entries when the observed balance differs from the previous balance plus the order change, and keep the observed quantity in history and CSV.
* Apply each site's deletion setting on multisite uninstall and reuse validated adjustment drafts.

= 0.9.0 =
* Preview with inventory overview, stock history, streamed CSV exports, confirmed adjustments and reversals, stock consistency checks and retention settings.
* Added variation selection, separate approval for negative stock, clearer previews, reorder filters, mobile history and an Excel CSV format.

== Upgrade Notice ==

= 0.9.2 =
After updating, click **Update database** in the WooCommerce notice or let the one-time WP-Cron job finish. Stock capture is paused until the history schema is updated.

= 0.9.1 =
Preserves audit permissions on upgrade and improves multisite cleanup and adjustment drafts. Order entries keep their observed stock balance and show a flag when it differs from the previous recorded balance plus the order change.

= 0.9.0 =
First preview. Requires WooCommerce 8.5 or later.
