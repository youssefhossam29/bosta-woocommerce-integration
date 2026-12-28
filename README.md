# Bosta & J&T WooCommerce Status & Returns Integration (v3.1.0)

A comprehensive, production-ready integration plugin connecting **WooCommerce** with **Bosta** and **J&T Express Egypt** shipping services. Designed specifically for e-commerce operations in Egypt and the MENA region, it provides end-to-end automation for order lifecycle management, role-based status access, cash-on-delivery (COD) collection tracking, and Bosta customer return pickups — with **complete isolation** between Bosta and J&T Express workflows.

**Current Version:** `3.1.0`

---

## Key Features

### 1. Custom Order Statuses
Adds specialized order statuses tailored for Egyptian logistics workflows:

**Core & Bosta Statuses:**
1. **Awaiting Confirmation (`wc-awaiting_confirm`):** New orders waiting for phone or customer confirmation.
2. **Confirmed / Preparing (`wc-confirm_preparing`):** Confirmed orders currently being picked and packaged.
3. **Ready to Ship - Private Agent (`wc-ready_ship_agent`):** Prepared orders allocated to in-house delivery agents.
4. **Ready to Ship - Bosta (`wc-ready_ship_bosta`):** Prepared orders waiting for Bosta pickup.
5. **Sent to Bosta (`wc-sent_to_bosta`):** Dispatched to Bosta with tracking number assigned.
6. **Handed to Bosta (`wc-handed_to_bosta`):** Picked up by Bosta courier and in transit.
7. **Handed to Agent (`wc-handed_to_agent`):** Handed over to private delivery courier.
8. **COD Collected (`wc-cod_collected`):** Cash-on-delivery payment successfully received and reconciled.

**J&T Express Egypt Statuses (Fallback Registration in v3.0.0):**
1. **Ready to Ship - J&T (`wc-ready_ship_jnt`):** Prepared orders waiting to be sent to J&T Express.
2. **Sent to J&T (`wc-sent_to_jnt`):** Waybill created (`jtawb` saved), awaiting J&T pickup.
3. **Handed to J&T (`wc-handed_to_jnt`):** Picked up by J&T courier and in transit / out for delivery.
4. **J&T Sync Problem (`wc-sync-jnt-prob`):** Orders requiring attention due to J&T sync issues.

*(Registered strictly as fallbacks so custom Arabic labels configured in `Custom Order Status for WooCommerce` are never overwritten.)*

---

### 2. Role-Based Permission Control
Granular control over which team members can change specific order statuses or run shipping bulk actions:
* **Customer Service:** `pending`, `processing`, `cancelled`, `awaiting_confirm`, `confirm_preparing`, `delivered`, `returned`.
* **Warehouse Admin:** `ready_ship_agent`, `ready_ship_bosta`, `ready_ship_jnt` (plus authorized to run Bosta/J&T send & cancel bulk actions; automatic transitions to `sent_to_bosta`/`sent_to_jnt` bypass manual status blocks safely via `BSI_Order_Status_Manager::is_auto_updating()`).
* **Packaging Team:** `sent_to_bosta`, `handed_to_agent`, `sent_to_jnt`.
* **Shop Manager & Administrator:** Full access to all statuses, bulk actions, and settings.
* **Early Bulk Action Guard (v3.0.0):** Intercepts `jnt_create_order` and `jnt_cancel_order` at filter priority `5` (before `J&T Express EGY` runs at priority `10`), preventing unauthorized roles with HTTP `403` before any external J&T API call executes.

---

### 3. Real-Time Webhook Automation

#### Bosta Webhook (`/wp-json/bosta/v1/webhook`)
Instantly synchronizes order status with Bosta delivery events via REST API webhooks (unchanged in v3.0.0):
* **State 10 (Created):** Automatically transitions order to *Sent to Bosta*.
* **States 21 - 30 (Pickup & Transit):** Updates status to *Handed to Bosta*.
* **State 45 (Delivered):** Marks order as delivered and triggers automated COD collection if applicable.
* **States 46 & 60 (Returned / Cancelled):** Handles failed deliveries and customer cancellations.

#### J&T Express Egypt Webhook (`/wp-json/jnt/v1/webhook`) *(New in v3.0.0)*
Independent REST API endpoint for J&T Open Platform **`Logistics trajectory return`** (`/apiDoc/logistics/statusFeedback`):
* **Strict Fail-Closed Authentication:** Reads the raw HTTP body (`parse_str($request->get_body(), ...)`) to avoid WordPress `wp_magic_quotes()` corrupting the signature, and verifies `digest = base64_encode(md5($raw_biz_content . $private_key, true))` + `apiAccount` using `hash_equals()`. Rejects all requests (`HTTP 403/401`) when credentials are empty or signatures are invalid (including requiring a valid Sandbox or developer signature when Sandbox Debugging Mode is enabled).
* **Event Mapping (`scanTypeCode` primary + EN/ZH `scanType` fallback):**
  * `10`, `20`, `50`, `90`, `92`, `94`, `120` → **`handed_to_jnt`** (code `94` OFD also logs courier `staffName`/`staffContact` order note, deduplicated).
  * `110` (`Abnormal Scan`) → keeps status unchanged, saves `_jnt_abnormal_reason`, and logs `probleDescription` order note.
  * `100` (`Sign scan`) → checks `_shipping_cod !== '' && !== null` strictly (respecting explicit `"0"` for free replacements): triggers `jnt_handle_cod_collection` (`cod_collected` as **`J&T Express`**) if payment method is `cod` and amount > `0`; otherwise marks order **`delivered`**.
  * `13` (`Returned Signed`) → **`returned`**.
  * **Unknown/future codes:** Leaves status unchanged, logs payload to `wp-content/jnt-logs/webhook.log`, and returns `HTTP 200` `{"code":"1","msg":"success","data":"SUCCESS"}` to prevent J&T webhook retry loops.
* **Terminal Status Protection:** Never downgrades orders already in `delivered`, `cod_collected`, or `returned`.
* **Automatic Waybill Status & Trace Subscription:** When `J&T Express EGY` saves `jtawb`, automatically transitions the order to `sent_to_jnt` (when enabled) and schedules async `trace/subscribe` via Action Scheduler (`bsi_jnt_subscribe_waybill`) once `Auto Subscribe Trace (J&T)` is enabled after J&T moves the endpoint to `Online`. `Cancel J&T Order` remains on `J&T Express EGY`'s default behavior (no automatic status revert).

---

### 4. Cash on Delivery (COD) Management
* **Automatic Collection (via Bosta):** When a delivery webhook with State 45 is received, the plugin records the collected amount, sets collector as `بوسطة`, timestamps the transaction, and logs a detailed order note.
* **Automatic Collection (via J&T Express — v3.0.0):** When a J&T `Sign scan` (100) webhook arrives for a COD order with amount > `0`, the plugin saves COD metadata **before** updating status to `cod_collected`, sets collector as `J&T Express`, and logs a detailed order note (guarded against manual-collection overwrite).
* **Manual Collection (Private Courier):** When an admin or team member manually transitions an order to *COD Collected*, the system logs the collector as `Private Agent` (`مندوب خاص`) with full audit notes.

---

### 5. Complete Bosta Returns Management
Official support for Bosta **Customer Return Pickup (Type 25)** deliveries:
* **Single Order Returns:** Dedicated Meta Box on the edit order page allows specifying the number of return items, return reasons, and pickup address details.
* **Bulk Order Returns:** Create return pickup requests for multiple orders simultaneously from the WooCommerce Orders list using bulk actions.
* **Reversed Sender/Receiver Logic:** Accurately formats the API payload where the store is the sender/requester and the customer is the pickup receiver.
* **Tracking & Delivery IDs:** Automatically records `bosta_return_delivery_id` and `bosta_return_tracking_number` to postmeta / HPOS tables.

---

### 6. Product & Real-Time Stock Synchronization (v2.0 / v3.0.1 / v3.1.0)
Advanced bidirectional synchronization between WooCommerce products and **Bosta API v2**:
* **Batched Catalogue Migration:** Syncs hundreds of store products in safe, automated batches of 10 items with a live AJAX progress modal to eliminate gateway timeouts (504 errors).
* **Instant Stock Decrement on Order:** Hooks into `woocommerce_product_set_stock` and `woocommerce_variation_set_stock` to immediately reflect stock changes caused by checkouts and returns on Bosta.
* **Variable Products Support:** Resolves attributes (`optionsOrder`), maps individual variation IDs, sends targeted `editedVariances` updates, and automatically inherits parent stock for unassigned variants.
* **0ms Fast Skip:** Automatically skips already-migrated products upon subsequent sync runs, saving server resources and API quota.
* **Product Admin Integration & Status Breakdown Overview (v3.1.0):** Displays sync indicators, Bosta product links, manual one-click sync buttons, and a redesigned **Catalog Synchronization Overview** dashboard breaking down **Published**, **Draft**, and **Private** products (`Total`, `Synced`, `Not Synced`) alongside `Total Synced on Bosta` and `Real-Time Auto-Sync` status.
* **Duplicate Product Isolation (v3.0.1):** Hooks into `woocommerce_product_duplicate_before_save` and `woocommerce_product_duplicate` to automatically strip `_bosta_product_id`, `_bosta_variation_ids_map`, and `_bosta_sku` from cloned products and child variations before/after save so duplicated products always receive an independent Bosta product ID upon publishing.
* **Self-Healing Duplicate & Missing ID Recovery (v3.0.1):** Automatically detects and unlinks shared `_bosta_product_id` conflicts (even from external CSV/SQL imports) without overwriting the original Bosta product record, and auto-recovers from Bosta `Product not found.` (`errorCode: 16000`) responses by purging stale IDs and recreating the product seamlessly.
* **Safe Trash Deletion & Single-Request Hook Override (v3.0.1):** Defers official `Bosta_Product_Sync` hook removal to `init` (priority `20`) to eliminate duplicate `PUT` API calls on product save, and guards `before_delete_post` so emptying trashed clones never deletes a Bosta product still referenced by another post.

---

### 7. Architecture, Logging & Security
* **WooCommerce HPOS Compatible:** Full compatibility with High-Performance Order Storage (custom order tables) with fallback to traditional `wp_postmeta`.
* **Security & Verification:** Shared-secret verification for Bosta webhooks, strict Fail-Closed MD5+Base64 digest verification for J&T webhooks, WordPress nonces, capability checks, and data sanitization.
* **Isolated Logs:** Bosta logs in `wp-content/bosta-logs/errors.log`; J&T logs in `wp-content/jnt-logs/errors.log` and `wp-content/jnt-logs/webhook.log` (each protected with `.htaccess` and `index.php`).
* **Admin UI Enhancements:** Separate Bosta & J&T order info cards, tracking buttons (safe JS POST form to `J&T ARAB` for admins without nested `<form>` tags).

---

## System Requirements

| Requirement | Minimum Supported |
| :--- | :--- |
| **WordPress** | 5.8+ |
| **WooCommerce** | 6.0+ (HPOS supported) |
| **PHP** | 7.4, 8.0, 8.1, 8.2, 8.3+ |
| **Database** | MySQL 5.6+ / MariaDB 10.0+ |
| **Bosta Account** | Active business account with API v2 access |
| **J&T Open Platform** | Approved developer account (`apiAccount`, `privateKey`, Sandbox UUID) |

---

## Installation & Setup

1. Upload the `bosta-woocommerce-integration` folder to `/wp-content/plugins/`.
2. Activate the plugin via **WordPress Admin > Plugins > Installed Plugins**.
3. Navigate to **WooCommerce > Settings > Bosta status Integration**.
4. Configure **Bosta Settings**:
   * **Webhook URL:** Copy `/wp-json/bosta/v1/webhook` into your Bosta Business Dashboard.
   * **Webhook Secret:** Set a secure shared secret for payload signature verification.
   * **Role Permissions:** Select permitted order statuses for each user role.
5. Configure **J&T Express Integration Settings (v3.0.0)**:
   * **J&T API Account / Private Key:** Enter your credentials from `open.jtjms-eg.com`.
   * **J&T Webhook URL:** Copy `/wp-json/jnt/v1/webhook` into `Logistics trajectory return` on `open.jtjms-eg.com`.
   * **J&T Sandbox Debugging Mode:** Enable temporarily only while running `Sandbox Mgt.` Joint Debugging, then disable once J&T moves endpoints to `Online`.
   * **Sandbox Joint Debugging Button:** Click once to send the 3 required `trace/subscribe` calls using official Sandbox waybill `UEG000000190252` and your UUID.
   * **Auto Subscribe Trace (J&T):** Keep disabled (`no`) until `Logistics track subscription` is `Online`, then enable (`yes`).

---

## Developer Reference

### Action Hooks
```php
// Fired when COD payment is marked as collected (Bosta or J&T)
do_action('bosta_cod_collected', $order, $amount, $type);

// Fired when processing COD from an incoming Bosta webhook
do_action('bosta_handle_cod_collection', $order, $data);

// Fired when processing COD from an incoming J&T Express webhook (v3.0.0)
do_action('jnt_handle_cod_collection', $order, $data);

// Scheduled async action for J&T trace/subscribe (v3.0.0)
do_action('bsi_jnt_subscribe_waybill', $order_id, $awb);
```

### Filter Hooks
```php
// Customize mapping between Bosta webhook states and WooCommerce order statuses
apply_filters('bosta_state_mapping', $status_map);
```

### Order & Product Metadata Keys
* `bosta_tracking_number`: Primary Bosta tracking number.
* `bosta_sync_status`: Sync state (`success` / `failed`).
* `bosta_sync_date`: Timestamp of the initial synchronization.
* `cod_amount`: Amount collected upon delivery.
* `cod_collected_by`: Collector entity (`بوسطة`, `J&T Express`, or `مندوب خاص`).
* `cod_collected_date`: Timestamp of COD collection.
* `bosta_return_delivery_id`: Bosta delivery ID for customer return pickup.
* `bosta_return_tracking_number`: Tracking number for the return shipment.
* `_bosta_product_id`: Remote Bosta product ID linked to WooCommerce postmeta.
* `_bosta_variation_ids_map`: JSON-encoded map of WooCommerce variation IDs to Bosta variant IDs.
* `jtawb` / `jtorder` / `_shipping_cod`: Managed by `J&T Express EGY` plugin (read by v3.0.0).
* `_jnt_trace_subscribed_awb` / `_jnt_trace_subscribed_at`: Trace subscription confirmation meta (v3.0.0).
* `_jnt_last_webhook_at` / `_jnt_last_scan_code` / `_jnt_last_scan_type` / `_jnt_last_scan_time` / `_jnt_last_scan_desc`: Latest J&T webhook event meta (v3.0.0).
* `_jnt_abnormal_reason`: Reason recorded for J&T `scanTypeCode 110` (v3.0.0).
* `_jnt_processed_scans`: Deduplication hashes for OFD (`94`) and abnormal (`110`) order notes (v3.0.0).

---

## Changelog

### Version 3.1.0 (2026-12-27)
* **Added:** Redesigned **Catalog Synchronization Overview** in `Bosta > Bosta Product Sync` (`admin.php?page=bosta-product-sync`) with dedicated per-status breakdown cards for **Published**, **Draft**, and **Private** products (`Total`, `Synced`, `Not Synced`) plus `Total Synced on Bosta` under `Real-Time Auto-Sync`.
* **Changed:** Replaced the separate total/synced queries in `BSI_Product_Sync::ajax_get_sync_status()` with a single grouped SQL query (`BSI_Product_Sync::get_sync_stats()`) for accurate per-status reporting and removed the legacy `Pending Sync` card.
* **Updated:** Bumped plugin version to `3.1.0` and updated `assets/js/bsi-product-sync.js` to populate the new breakdown cards and preserve accurate published-product progress tracking during bulk sync.

### Version 3.0.1 (2026-12-27)
* **Fixed:** Stripped `_bosta_product_id`, `_bosta_variation_ids_map`, and `_bosta_sku` automatically during WooCommerce **Duplicate Product** (`woocommerce_product_duplicate_before_save` & `woocommerce_product_duplicate`, including child variations) so cloned products never inherit the original product's Bosta record.
* **Added:** Self-healing duplicate `_bosta_product_id` guard (`BSI_Product_Sync::unlink_if_duplicate_bosta_id()`) across real-time create/update hooks, single-product AJAX sync, and batch sync (`stock` & `new_only`) to prevent external clones/imports from overwriting the rightful owner's Bosta product.
* **Added:** Automatic self-recovery in `BSI_Product_Sync::update_single_product_on_bosta()` when Bosta returns `Product not found.` (`errorCode: 16000`), automatically clearing the stale `_bosta_product_id` and recreating the product (and variation map) on Bosta without failing batch syncs.
* **Fixed:** Deferred removal of official `Bosta_Product_Sync` hooks (`handle_product_create`, `handle_product_update`, `handle_product_delete`) to `init` at priority `20` (after official plugin registration at priority `10`), eliminating duplicate `PUT` API requests on product updates.
* **Added:** Safe `before_delete_post` handler (`BSI_Product_Sync::handle_product_delete()`) that blocks deleting a remote Bosta product if another WooCommerce post still references the same `_bosta_product_id`.

### Version 3.0.0 (2026-12-27)
* **Added:** Independent J&T Express Egypt Open Platform API client (`includes/class-jnt-api-client.php`) supporting `trace/subscribe` and 3-call Sandbox Joint Debugging (`UEG000000190252`).
* **Added:** Independent J&T Express Egypt Webhook handler (`includes/class-jnt-webhook.php`) at `POST /wp-json/jnt/v1/webhook` with strict Fail-Closed MD5+Base64 digest verification, raw HTTP body parsing, EN/ZH `scanType` fallback, terminal-status protection, strict `_shipping_cod` zero handling, and HTTP `200` `SUCCESS` handling for unknown future scan codes.
* **Added:** **J&T Express Integration Settings** section and AJAX Sandbox Joint Debugging panel inside `WooCommerce > Settings > Bosta status Integration`.
* **Added:** Automatic `sent_to_jnt` status transition and async Action Scheduler `trace/subscribe` trigger when `jtawb` is saved (leaving `Cancel J&T Order` on `J&T Express EGY`'s default behavior).
* **Added:** `jnt_handle_cod_collection` automatic COD support for `J&T Express` with metadata saved before status change and auto-collection guard against manual overwrite.
* **Added:** Priority-5 bulk action permission guard for `jnt_create_order` and `jnt_cancel_order`, plus `BSI_Order_Status_Manager::is_auto_updating()` bypass for trusted internal transitions.
* **Added:** J&T Express order details card and isolated logs (`wp-content/jnt-logs/errors.log` & `webhook.log`).
* **Added:** Fallback registration for `wc-ready_ship_jnt`, `wc-sent_to_jnt`, `wc-handed_to_jnt`, and `wc-sync-jnt-prob` without overwriting custom labels.
* **Updated:** Bumped plugin version to `3.0.0`, updated `uninstall.php`, updated role permission defaults to match production configuration, and preserved 100% isolation for all Bosta routes, handlers, and settings.
* **Fixed:** Prevented `clear_plugin_cache()` from resetting admin hidden-column preferences on plugin updates.

### Version 2.0.0
* Batched Bosta API v2 product migration, real-time stock sync, variable products support, and improved admin order table tracking column.

---

## License

This project is licensed under the **GNU General Public License v2.0 or later**. See the [LICENSE](LICENSE) file for complete details.
