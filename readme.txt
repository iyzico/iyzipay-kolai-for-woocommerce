=== iyzico Kolai for WooCommerce ===
Contributors: iyzico
Tags: woocommerce, iyzico, refund, rest-api, payment
Requires at least: 5.0
Tested up to: 6.9
Requires PHP: 7.2
Stable tag: 1.8.12
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
WC requires at least: 5.0
WC tested up to: 10.9.1

Connects WooCommerce to the Kolai API (products, orders, shipping, contracts, reviews) and propagates iyzico refunds and cancellations automatically.

== Description ==

iyzico Kolai for WooCommerce exposes a signed REST API that lets the Kolai platform read your catalogue and create/manage orders in WooCommerce, and it forwards WooCommerce refund/cancel actions to iyzico automatically.

= Features =

* **REST API** under `/wp-json/kolai/v1` covering products, shipping options, orders, contracts (distance-sales / pre-information texts) and product reviews.
* **Signed authentication** — HMAC-SHA256 request signing with per-endpoint scope mapping.
* **iyzico refund / cancel integration** — refunds run through the native WooCommerce "Refund" button via a hidden `kolai-app` gateway; order cancellations are forwarded to iyzico on the `cancelled` status transition. The iyzipay-php SDK is bundled.
* **Structured logging** — an optional, DB-backed log subsystem with an admin page (level, retention, live table with filtering) and a daily cleanup cron.
* **Admin settings** — Kolai API key/secret, clarification-text page, seller/contract details, and iyzico refund API credentials (key/secret/environment).
* **Product Bundles support** — when an order references a [Product Bundles for WooCommerce](https://woocommerce.com/products/product-bundles/) product, its bundled items (e.g. free gift products) are added to the order exactly as the storefront cart adds them.
* **HPOS & Blocks ready** — declares compatibility with WooCommerce High-Performance Order Storage and the Cart/Checkout Blocks.

= REST API overview =

All endpoints return a consistent JSON envelope with `status`, `systemTime`, `errorCode`/`errorMessage` and a `data` payload. Pagination metadata is returned inside the response body. See the project documentation for full request/response examples and error codes.

== Installation ==

1. Make sure WooCommerce is installed and active.
2. Upload the `iyzipay-kolai-for-woocommerce` folder to the `/wp-content/plugins/` directory, or install the plugin through the WordPress **Plugins** screen.
3. Activate the plugin through the **Plugins** screen in WordPress.
4. Go to **WP Admin → Kolai** and enter your Kolai API Key / Secret Key, select the clarification-text page, and (for refunds/cancellations) enter your iyzico API Key / Secret Key and environment (Sandbox or Production).

== Frequently Asked Questions ==

= Does this plugin require WooCommerce? =

Yes. WooCommerce must be installed and active; the plugin shows an admin notice and stays inactive otherwise.

= Is the iyzico gateway shown at checkout? =

No. The bundled `kolai-app` gateway is hidden from checkout — orders are created through the Kolai REST API. The gateway exists only so the native WooCommerce "Refund" button can forward refunds to iyzico.

= Is it compatible with High-Performance Order Storage (HPOS)? =

Yes. The plugin uses the WooCommerce CRUD APIs and declares HPOS compatibility, as well as compatibility with the Cart/Checkout Blocks.

= Does it work with Product Bundles for WooCommerce? =

Yes. If [Product Bundles for WooCommerce](https://woocommerce.com/products/product-bundles/) is active and an order sent through the Kolai API contains a bundle product, the bundled items (including free gift items) are added to the order as separate lines with the bundle's default configuration and pricing. The Kolai platform only needs to send the bundle product itself. If the bundle cannot be added (for example a bundled item is out of stock), the order is rejected instead of being created without those items.

= Where are the logs stored? =

In a dedicated database table. Logging is off by default and can be enabled, with a configurable level and retention period, from **WP Admin → Kolai → Logs**.

== External services ==

This plugin connects to the **iyzico payment API** to forward refunds and cancellations for orders created through the Kolai platform. No catalogue, order or customer data is sent to iyzico during normal browsing — calls happen only when a merchant performs a refund or a cancellation.

* **When a refund is issued** (via the WooCommerce "Refund" button on a `kolai-app` order), the plugin sends the iyzico `paymentTransactionId`, the refund amount, the currency and a correlation id to `https://api.iyzipay.com` (or `https://sandbox-api.iyzipay.com` in sandbox mode).
* **When an order is cancelled**, the plugin sends the stored iyzico `paymentId` and a correlation id to the same endpoint.
* Requests are authenticated with the iyzico API key/secret you configure under **WP Admin → Kolai**. The endpoint (sandbox vs. production) is selected by the iyzico environment setting.

The Kolai platform also calls **into** this site over the signed `/wp-json/kolai/v1` REST API to read products and create/manage orders; that traffic is inbound and authenticated with the Kolai API key/secret.

iyzico is a third-party service. Its use is subject to iyzico's terms and privacy policy:

* Terms of use: https://www.iyzico.com/en/terms-of-use
* Privacy policy: https://www.iyzico.com/en/privacy-policy

== Changelog ==

= 1.8.12 =
* Composite Products: the product price is now computed line by line, the way WooCommerce totals the order (each component's net total rounded, then its tax). Before, the rounded sum of unrounded component prices could be one cent above the order and the storefront cart (e.g. 48,499.00 reported, 48,498.99 ordered), and the difference was recorded on the order as a 0.01 "Vade Farki" fee.

= 1.8.11 =
* Composite Products: composite products (e.g. pre-built PC systems) were reported at their base price, often `0.00`, and ordered as a single 0 TL line without their components. `price` and the tax fields now describe the default configuration (base price + each component's default option), and `inStock` is `false` when a default component is out of stock. Detail responses list each component and its options in `components`, with the price difference of every option.
* Composite Products: `POST /orders` adds a composite with its component lines through Composite Products, like the storefront cart, so the components' stock is reduced and each part is taxed at its own rate. A line may carry `configuration` ({componentId: productId}) to pick non-default options; without it the default configuration is ordered, at the price the product endpoint reports, which is the price the storefront cart charges for the composite (component lines are repriced to it, since a component inside a composite can cost less than the same product sold alone). A composite that cannot be added fails with `400` / `2004` instead of creating an order at the base price; one whose lines still do not add up to that price fails with `500` / `1000` and creates no order.
* Refunds and cancellations of the same order now share one database lock (`kolai_payment_lock_{orderId}`), so they can no longer run at the same time. The object-cache refund lock with a 60 second expiry was removed.
* A partially successful refund's local WooCommerce record is now created by Action Scheduler (WP-Cron when unavailable) with up to five retries, instead of on PHP shutdown.
* Replay protection: the salt of order-creating and order-status requests is now stored permanently in a new `{prefix}kolai_auth_nonces` table, so a captured write request cannot be replayed after ten minutes.
* Order creation fails if the discount changes the total by more than one cent from `discountAmount`.
* Shipping: a zero or negative `quantity` is rejected instead of being treated as 1, and a `variationId` must belong to its `productId`.
* `GET /products?ids=` reports `requestedIds` and `idsTruncated` in `pagination` when more than 200 ids are sent.
* Logs: a "Hepsini İndir (JSON)" button downloads every log row matching the current filters. Search uses a full-text index; auto-refresh no longer overlaps requests; the log table scrolls in a keyboard-focusable region.
* Settings: saved Kolai and iyzico secret keys can be cleared with an explicit checkbox.
* Every response envelope now includes `kolaiVersion`, the installed plugin version, next to `woocommerceVersion`.
* Admin classes load only in wp-admin. PHP 8.5 deprecation fixes in the bundled iyzipay SDK.

= 1.8.10 =
* Security: resource ids (`orderId`, product and review `id`) are now read only from the URL path. The query string is not covered by the request signature, so a parameter such as `?orderId=456` appended to a request signed for `/orders/123` could previously redirect it to another order.
* Security: `PATCH /orders/{orderId}` now only updates orders created through Kolai (payment method `kolai-app`). Other store orders return `404` / `1002`, so a signed request can no longer mark a regular order as paid.
* Concurrency: updates to the same order are serialized with a per-order lock, so two simultaneous `PATCH` requests can no longer reduce stock or fire `woocommerce_payment_complete` twice. A request that waits more than 10 seconds returns `503` / `1003` and can be retried.
* iyzico refund and cancel calls now use a 10 second connect and 30 second total timeout instead of waiting until PHP's execution limit. Timeouts are logged under the `payment` context.

= 1.8.9 =
* Optional MERSIS number: the seller MERSIS number on **WP Admin → Kolai → Sözleşmeler** is now optional. When it is left empty, the `MERSIS No:` line (with its surrounding `<br>`) is removed from the distance sales contract and preliminary information form returned by the contracts API, instead of an empty label. If the placeholder is used inside running text, only the placeholder is removed. When a MERSIS number is set, output is unchanged.

= 1.8.8 =
* Product Bundles pricing: for Product Bundles products, `price` / `salePrice` / `taxPrice` now come from the bundle's own minimum price (bundled items included, tax computed per bundled item) instead of the container's base price. The advertised price now matches the total of the order lines created for the bundle, so no adjustment fee is needed after payment.
* Product Bundles contents: `/products/{id}` and `/products-with-variants/{id}` return a new `bundledItems` array for bundle products, listing the non-optional bundled products (id, title, sku, link, imageLink, quantity, tax-inclusive unit price inside the bundle, pricedIndividually, inStock). Additive; not included in the `/products` list.

= 1.8.7 =
* Product Bundles orders: when an order references a WooCommerce Product Bundles product, its bundled items (e.g. free gift products the storefront cart adds automatically) are now added to the order as separate lines with the bundle's default configuration and pricing. Previously only the bundle container line was written. If the bundle cannot be added (e.g. a bundled item is out of stock), the request fails with `2004` instead of creating an incomplete order.

= 1.8.6 =
* Product rating fields: `/products` and `/products/{id}` now return `averageRating` (0-5, 2 decimals) and `reviewCount` from WooCommerce's approved-review meta. Purely additive; no extra queries on the list endpoint.

= 1.8.5 =
* Shipping-options scope: a new **Kargo Yöntemleri (iyzico)** section on **WP Admin → Kolai** lists your active WooCommerce shipping methods (grouped by zone) with a per-method enable/disable toggle. Turning one off hides it from the `/shipment-options` endpoint (and rejects orders that reference it) **without** affecting normal WooCommerce checkout. Methods are enabled by default, so existing integrations are unchanged until you opt to hide one.

= 1.8.4 =
* Address district field: iyzico now sends the district (ilçe) as `town`. The order `city` is now read from `town`, falling back to `district` then `districtId` (first non-empty), so it stays populated across the field rename.
* City fallback: when no district is provided at all, `city` now falls back to the province (il) name from WooCommerce's Turkey state list (e.g. `TR01` → "Adana") instead of being left empty.

= 1.8.3 =
* Address district fix: the order billing/shipping **city** was always empty because iyzico sends the district (ilçe) in a field named `district`, while the plugin only read `districtId`. Both names are now accepted, so `city` is populated correctly. Order creation also logs the mapped `cityId → state` / district → city (il/ilçe only, no street/contact PII) for diagnosing address issues.

= 1.8.2 =
* Installment fee / discount total fix: the "Vade Farkı" (installment interest) and "İndirim" (discount) lines are now added as **non-taxable** fees carrying the full gross amount, so the WooCommerce order total matches the iyzico `paidPrice` exactly. Previously, when these were treated as taxable, the fee's KDV was left off the order total and it came out short by exactly the fee tax.

= 1.8.1 =
* Installment fee line: when an installment count is known, the interest line is now labelled **"{n} Taksit için Vade Farkı"** (e.g. "6 Taksit için Vade Farkı") instead of a bare "Vade Farkı"; single-payment orders and discount lines are unchanged.

= 1.8.0 =
* Installment reconciliation: `PATCH /orders/{orderId}` now accepts `price`, `paidPrice` and `installment`. When `paidPrice` is sent, the order total is reconciled to the actually-charged amount — the difference against the order's current total is added as a tax-aware fee line: **installment interest** ("Vade Farkı") when positive, **discount** ("İndirim") when negative. The installment count and fee amount are written to order meta under configurable keys (`kolai_installment_count`, `kolai_installment_fee`), renameable from **Kolai → Meta Alan Anahtarları**. The reconciliation is idempotent (repeat PATCHes with the same `paidPrice` do not stack fees).
* Contracts: buyer company / tax placeholders added to the distance-sales and pre-information templates — `{{buyer_company_name}}`, `{{buyer_tax_id}}` (VKN/TCKN) and `{{buyer_tax_office}}`.
* Orders: buyer phone from the REST payload is normalized to bare 10-digit TR form on order creation (e.g. `+905355401122` → `5355401122`); non-TR / malformed numbers are stored unchanged.

= 1.7.0 =
Security & reliability hardening pass (post-review remediation).

* Refunds: multi-transaction refunds are now atomic and recoverable — an order-scoped lock prevents concurrent double-refunds, each attempt carries a unique idempotency id, a durable operation ledger is kept, a failed local persist after a successful remote refund stops and is flagged for reconciliation, and a partial remote success is preserved as a local WooCommerce refund record instead of being discarded.
* Authentication: requests are rejected unless both the API key and secret are configured (fail-closed), the client id is compared in constant time, and replays are blocked via single-use request salts plus an optional signed `timestamp` (see AUTH.md).
* Orders: a successful payment now goes through WooCommerce's `payment_complete()` lifecycle (transaction id, `date_paid`, `woocommerce_payment_complete`); failed order creation no longer leaves orphan order shells; the discount invariant is verified.
* Product pricing: `salePrice` is emitted **only when the sale is actually active** (`is_on_sale()`), so scheduled or expired sale prices are no longer advertised as live; variation truncation is surfaced as explicit `variationsTruncated` / `variationsMax` metadata; the explicit `?ids=` list is bounded.
* Shipping: shipment quotes and order shipping honour real product quantities (and variations); `/shipment-options` accepts an optional per-product `quantity` (backward compatible).
* Privacy & logging: request logging redacts personal/contact/tax/payment fields and caps the stored payload size; direct `error_log()` calls moved to WooCommerce's structured logger.
* Admin: accessibility fixes (labels, ARIA, live status), responsive/RTL CSS, and masked secret fields (leave blank to keep the existing value).
* Compatibility & metadata: declares Product Block Editor compatibility; tested up to WooCommerce 10.9.x / WordPress 6.9; localized remaining admin JS strings; synced translation catalogs.

= 1.6.0 =
* Tax: product endpoints now return tax-inclusive `price`/`salePrice` with an `includedTax` / `taxPrice` / `taxPercentage` breakdown that honours the store's tax settings; order `discountAmount` is applied as a tax-aware negative fee so tax-inclusive (KDV) totals stay consistent.

= 1.5.0 =
* iyzico refund / cancel integration: WooCommerce refunds and cancellations are forwarded to iyzico automatically. Refunds run through the native "Refund" button on the `kolai-app` gateway (`process_refund`); the amount is distributed across the stored `itemTransactions`. Cancellations run on the `woocommerce_order_status_cancelled` hook via the stored `paymentId`.
* Bundled the iyzipay-php SDK under `includes/vendor/iyzipay-php/`.
* Added iyzico API Key / Secret Key / Environment (sandbox–production) settings.
* Declared WooCommerce HPOS and Cart/Checkout Blocks compatibility; added translation template and tr_TR / nl_NL translations.

= 1.3.0 =
* `PATCH /orders/{orderId}` now stores optional `paymentId` and `itemTransactions` as order meta (`kolai_payment_id`, `kolai_item_transactions`).

= 1.2.0 =
* Reviews / ratings: added `GET /products/{id}/reviews` (pagination + status/rating/modified_after filters) and `GET /reviews/{id}`. Returns approved reviews by default. New scopes `RETRIEVE_REVIEWS`, `RETRIEVE_REVIEW`; new error codes `6000-6004`. PII fields (author email/IP/agent) are intentionally omitted from responses.

= 1.1.1 =
* HTTP/2 fix: `/products` pagination metadata moved from custom `X-Kolai-*` headers into the response body (`pagination` field) to avoid proxy/HTTP-2 protocol errors.
* DB migration: the logs table is created automatically when the plugin version changes (including FTP/Git file updates) — no deactivate/reactivate required.
* Logger guard: `Kolai_Logger::is_enabled()` returns false when the table is missing; write attempts are skipped silently.

= 1.1.0 =
* Logging: added the DB-backed structured log subsystem, admin page, level/retention settings and a daily cleanup cron.
* Product list optimisation: `/products` is now always paginated (`page`, `per_page`, max 200), with lighter list payloads, bulk cache priming/batch term fetch to remove N+1 queries, and `?ids=` / `?modified_after=` filters. Added a `MAX_VARIATIONS_PER_PRODUCT = 100` cap. Added structured log points to the auth, request and service layers.

= 1.0.3 =
* Previous stable release.

== Upgrade Notice ==

= 1.8.12 =
Composite product prices now match the order and the storefront cart to the cent.

= 1.8.11 =
Composite products are now priced and ordered with their components. Adds the kolai_auth_nonces table and a full-text index on the logs table (created automatically on update).

= 1.8.10 =
Security fixes: resource ids are read only from the signed URL path, and order status updates are limited to Kolai orders and serialized per order. iyzico calls now time out after 30 seconds.

= 1.8.9 =
The seller MERSIS number is now optional; when empty, its line is removed from the contracts. No API field changes.

= 1.8.8 =
Product Bundles products now report their full bundle price (bundled items included) and list their contents in `bundledItems`. Prices of bundle products in Kolai may change.

= 1.8.7 =
Orders for Product Bundles products now include their bundled items (e.g. free gifts). No request or response field changes.

= 1.8.6 =
Adds `averageRating` and `reviewCount` to the product API responses. Additive only — no existing field changes.

= 1.8.5 =
Adds per-method enable/disable toggles for the `/shipment-options` endpoint under WP Admin → Kolai. Purely additive — all methods stay enabled until you turn one off, and WooCommerce checkout is unaffected.

= 1.8.4 =
iyzico renamed the district field to `town`; the order city now reads `town` (falling back to `district` / `districtId`) so it stays populated.

= 1.8.3 =
Populates the order city from iyzico's `district` field (previously only `districtId` was read, leaving city empty).

= 1.8.2 =
Fixes installment-fee/discount order totals: the interest/discount line is now a non-taxable fee so the total matches the charged paidPrice.

= 1.8.1 =
Installment interest line now shows the installment count ("{n} Taksit için Vade Farkı").

= 1.8.0 =
Adds installment-fee/discount reconciliation on order update (paidPrice → order total) with configurable meta keys, buyer company/tax placeholders in contracts, and Turkish buyer-phone normalization. To use installment reconciliation, send `paidPrice` (and `installment`) on `PATCH /orders/{orderId}`.

= 1.7.0 =
Security & reliability hardening: atomic/recoverable refunds, fail-closed authentication with replay protection, payment_complete() lifecycle, quantity-aware shipping, active-only sale prices and request-log PII redaction. After upgrading, ensure BOTH the Kolai API key and secret are set (requests are now rejected if the secret is empty).

= 1.6.0 =
Adds tax-inclusive product pricing fields (includedTax / taxPrice / taxPercentage) and tax-aware order discounts.

= 1.5.0 =
Adds automatic iyzico refund/cancel propagation, the bundled iyzipay-php SDK, HPOS/Blocks compatibility and translations. Enter your iyzico API credentials under WP Admin → Kolai after upgrading.
