<?php
/**
 * J&T Express Webhook Handler
 *
 * Receives Logistics trajectory return callbacks from J&T Express Egypt
 * Open Platform at POST /wp-json/jnt/v1/webhook.
 * Completely isolated from Bosta webhook routes and handlers.
 *
 * @package Bosta_WooCommerce_Integration
 * @since   3.0.0
 * @version 3.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class BSI_JNT_Webhook_Handler {

    /**
     * Holds the exact raw bizContent string verified during permission_callback.
     *
     * @var string
     */
    private $verified_biz_content = '';

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_webhook_endpoint']);
    }

    /**
     * Register the single REST API endpoint for J&T trajectory updates.
     */
    public function register_webhook_endpoint() {
        register_rest_route('jnt/v1', '/webhook', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handle_webhook'],
            'permission_callback' => [$this, 'verify_webhook_request'],
        ]);
    }

    /**
     * Extract raw bizContent candidates directly from the HTTP request body.
     * Never reads $_POST to avoid WordPress wp_magic_quotes() corrupting the digest.
     *
     * @param WP_REST_Request $request Incoming REST request.
     * @return string[] Unique non-empty raw bizContent candidates.
     */
    private function extract_biz_content_candidates($request) {
        $raw_body   = (string) $request->get_body();
        $candidates = [];

        if ($raw_body === '') {
            return $candidates;
        }

        $parsed = [];
        parse_str($raw_body, $parsed);
        if (isset($parsed['bizContent']) && is_string($parsed['bizContent']) && $parsed['bizContent'] !== '') {
            $candidates[] = $parsed['bizContent'];
        }

        if (preg_match('/(?:^|&)bizContent=([^&]+)/', $raw_body, $matches)) {
            $alt = rawurldecode($matches[1]);
            if ($alt !== '' && !in_array($alt, $candidates, true)) {
                $candidates[] = $alt;
            }
        }

        return $candidates;
    }

    /**
     * Strict Fail-Closed webhook signature verification.
     *
     * @param WP_REST_Request $request Incoming REST request.
     * @return bool|WP_Error True if cryptographically verified, WP_Error otherwise.
     */
    public function verify_webhook_request($request) {
        $this->verified_biz_content = '';

        $received_digest  = trim((string) $request->get_header('digest'));
        $received_account = trim((string) $request->get_header('apiAccount'));

        $prod_account = trim((string) get_option('jnt_api_account', ''));
        $prod_key     = trim((string) get_option('jnt_private_key', ''));
        $sandbox_mode = get_option('jnt_sandbox_mode', 'no') === 'yes';

        // Fail-Closed: refuse all requests when production credentials are empty and Sandbox mode is off.
        if (!$sandbox_mode && ($prod_account === '' || $prod_key === '')) {
            BSI_Utilities::log_jnt('Rejected J&T webhook: credentials not configured (Fail-Closed)', [
                'ip' => sanitize_text_field($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
            ]);
            return new WP_Error(
                'jnt_webhook_unconfigured',
                'J&T webhook credentials are not configured.',
                ['status' => 403]
            );
        }

        if ($received_digest === '' || $received_account === '') {
            BSI_Utilities::log_jnt('Rejected J&T webhook: missing auth headers', [
                'has_digest'  => $received_digest !== '',
                'has_account' => $received_account !== '',
                'ip'          => sanitize_text_field($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
            ]);
            return new WP_Error(
                'jnt_webhook_missing_headers',
                'Missing authentication headers.',
                ['status' => 401]
            );
        }

        $candidates = $this->extract_biz_content_candidates($request);
        if (empty($candidates)) {
            BSI_Utilities::log_jnt('Rejected J&T webhook: missing bizContent body parameter', [
                'ip' => sanitize_text_field($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
            ]);
            return new WP_Error(
                'jnt_webhook_missing_body',
                'Missing bizContent parameter.',
                ['status' => 401]
            );
        }

        foreach ($candidates as $candidate) {
            // Production verification (exact apiAccount + privateKey digest match).
            if ($prod_account !== '' && $prod_key !== '' && hash_equals($prod_account, $received_account)) {
                $expected_prod_digest = BSI_JNT_API_Client::generate_digest($candidate, $prod_key);
                if (hash_equals($expected_prod_digest, $received_digest)) {
                    $this->verified_biz_content = $candidate;
                    return true;
                }
            }

            // Sandbox verification (ONLY allowed while jnt_sandbox_mode is explicitly enabled).
            if ($sandbox_mode) {
                $expected_sandbox_digest = BSI_JNT_API_Client::generate_digest(
                    $candidate,
                    BSI_JNT_API_Client::SANDBOX_PRIVATE_KEY
                );
                if (hash_equals($expected_sandbox_digest, $received_digest)) {
                    $this->verified_biz_content = $candidate;
                    return true;
                }

                // Some J&T Sandbox Joint Debugging pushes sign with the developer's own privateKey.
                if ($prod_key !== '') {
                    $expected_dev_digest = BSI_JNT_API_Client::generate_digest($candidate, $prod_key);
                    if (hash_equals($expected_dev_digest, $received_digest)) {
                        $this->verified_biz_content = $candidate;
                        return true;
                    }
                }
            }
        }

        BSI_Utilities::log_jnt('Rejected J&T webhook: invalid digest or apiAccount', [
            'received_account' => $received_account,
            'digest_prefix'    => substr($received_digest, 0, 8) . '...',
            'sandbox_mode'     => $sandbox_mode,
            'ip'               => sanitize_text_field($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
        ]);

        return new WP_Error(
            'jnt_webhook_invalid_signature',
            'Invalid webhook signature.',
            ['status' => 401]
        );
    }

    /**
     * Handle verified J&T trajectory webhook payload.
     *
     * @param WP_REST_Request $request Incoming REST request.
     * @return WP_REST_Response J&T-required JSON acknowledgement.
     */
    public function handle_webhook($request) {
        $raw_json = $this->verified_biz_content;
        $payload  = json_decode($raw_json, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
            BSI_Utilities::log_jnt_webhook('Invalid JSON inside bizContent', [
                'raw_snippet' => substr($raw_json, 0, 400),
            ]);
            return new WP_REST_Response([
                'code' => '0',
                'msg'  => 'Invalid JSON in bizContent',
                'data' => 'FAIL',
            ], 400);
        }

        $bill_code = isset($payload['billCode']) ? sanitize_text_field((string) $payload['billCode']) : '';
        $tx_id     = isset($payload['txlogisticId']) ? sanitize_text_field((string) $payload['txlogisticId']) : '';
        $details   = isset($payload['details']) && is_array($payload['details']) ? $payload['details'] : [];

        BSI_Utilities::log_jnt_webhook('Received J&T webhook', [
            'billCode'     => $bill_code,
            'txlogisticId' => $tx_id,
            'scans_count'  => count($details),
        ]);

        $order = $this->find_order($bill_code, $tx_id);

        if (!$order) {
            BSI_Utilities::log_jnt_webhook('Order not found (returning SUCCESS for Sandbox compatibility)', [
                'billCode'     => $bill_code,
                'txlogisticId' => $tx_id,
            ]);
            return self::success_response();
        }

        if (empty($details)) {
            BSI_Utilities::log_jnt_webhook('Empty details array (returning SUCCESS)', [
                'order_id' => $order->get_id(),
                'billCode' => $bill_code,
            ]);
            return self::success_response();
        }

        $this->process_scan_details($order, $bill_code, $details);

        return self::success_response();
    }

    /**
     * Find matching WooCommerce order by billCode (jtawb), txlogisticId (jtorder),
     * or direct order ID (guarded so Sandbox dummy IDs cannot collide with real orders).
     *
     * @param string $bill_code J&T waybill number.
     * @param string $tx_id     Customer reference ID.
     * @return WC_Order|null
     */
    private function find_order($bill_code, $tx_id) {
        if ($bill_code !== '') {
            $orders = wc_get_orders([
                'meta_key'   => 'jtawb',
                'meta_value' => $bill_code,
                'limit'      => 1,
            ]);
            if (!empty($orders)) {
                return $orders[0];
            }
        }

        if ($tx_id !== '') {
            $orders = wc_get_orders([
                'meta_key'   => 'jtorder',
                'meta_value' => $tx_id,
                'limit'      => 1,
            ]);
            if (!empty($orders)) {
                return $orders[0];
            }
        }

        if ($tx_id !== '' && ctype_digit($tx_id)) {
            $order = wc_get_order((int) $tx_id);
            if ($order instanceof WC_Order) {
                $existing_awb = trim((string) $order->get_meta('jtawb', true));
                if ($existing_awb === '' || ($bill_code !== '' && $existing_awb === $bill_code)) {
                    return $order;
                }
            }
        }

        return null;
    }

    /**
     * Process scan events chronologically, persist tracking metadata, add relevant
     * order notes (deduplicated), and apply the final order status transition.
     *
     * @param WC_Order $order     Target WooCommerce order.
     * @param string   $bill_code J&T waybill number.
     * @param array    $details   Array of scan event objects from J&T.
     */
    private function process_scan_details($order, $bill_code, array $details) {
        // Stable ascending sort by scanTime so the latest event wins deterministically.
        $indexed = [];
        foreach (array_values($details) as $idx => $scan) {
            if (!is_array($scan)) {
                continue;
            }
            $scan_time = isset($scan['scanTime']) ? (string) $scan['scanTime'] : '';
            $indexed[] = [
                'idx'  => $idx,
                'ts'   => $scan_time !== '' ? (int) strtotime($scan_time) : 0,
                'scan' => $scan,
            ];
        }

        if (empty($indexed)) {
            return;
        }

        usort($indexed, function ($a, $b) {
            if ($a['ts'] === $b['ts']) {
                return $a['idx'] <=> $b['idx'];
            }
            return $a['ts'] <=> $b['ts'];
        });

        $latest = $indexed[count($indexed) - 1]['scan'];
        $order->update_meta_data('_jnt_last_webhook_at', current_time('mysql'));
        $order->update_meta_data('_jnt_last_scan_code', sanitize_text_field((string) ($latest['scanTypeCode'] ?? '')));
        $order->update_meta_data('_jnt_last_scan_type', sanitize_text_field((string) ($latest['scanType'] ?? '')));
        $order->update_meta_data('_jnt_last_scan_time', sanitize_text_field((string) ($latest['scanTime'] ?? '')));
        $order->update_meta_data('_jnt_last_scan_desc', sanitize_text_field((string) ($latest['desc'] ?? '')));

        // Never downgrade orders already in a terminal status.
        $current_status    = str_replace('wc-', '', (string) $order->get_status());
        $terminal_statuses = ['delivered', 'cod_collected', 'returned'];
        if (in_array($current_status, $terminal_statuses, true)) {
            $order->save();
            BSI_Utilities::log_jnt_webhook('Skipped status update: order already in terminal status', [
                'order_id'       => $order->get_id(),
                'current_status' => $current_status,
                'billCode'       => $bill_code,
            ]);
            return;
        }

        $processed_scans = $order->get_meta('_jnt_processed_scans', true);
        if (!is_array($processed_scans)) {
            $processed_scans = [];
        }

        $final_action      = null;
        $latest_mapped_key = '';
        $notes_to_add      = [];

        foreach ($indexed as $item) {
            $scan      = $item['scan'];
            $scan_code = isset($scan['scanTypeCode']) ? trim((string) $scan['scanTypeCode']) : '';
            $scan_type = isset($scan['scanType']) ? trim((string) $scan['scanType']) : '';
            $scan_time = isset($scan['scanTime']) ? sanitize_text_field((string) $scan['scanTime']) : '';
            $scan_desc = isset($scan['desc']) ? sanitize_text_field((string) $scan['desc']) : '';
            $scan_hash = md5($scan_code . '|' . $scan_type . '|' . $scan_time . '|' . $scan_desc);

            $mapped = $this->map_scan_event($scan_code, $scan_type);

            if ($mapped === null) {
                BSI_Utilities::log_jnt_webhook('Unmapped J&T scanTypeCode (ignored, returning SUCCESS)', [
                    'order_id'     => $order->get_id(),
                    'billCode'     => $bill_code,
                    'scanTypeCode' => $scan_code,
                    'scanType'     => $scan_type,
                    'scanTime'     => $scan_time,
                    'scan'         => $scan,
                ]);
                continue;
            }

            if ($mapped === 'abnormal') {
                // Note J&T official docs typo: "probleDescription" (without 'm').
                $reason = '';
                if (!empty($scan['probleDescription'])) {
                    $reason = sanitize_text_field((string) $scan['probleDescription']);
                } elseif (!empty($scan['problemDescription'])) {
                    $reason = sanitize_text_field((string) $scan['problemDescription']);
                } else {
                    $reason = $scan_desc;
                }

                if ($reason !== '') {
                    $order->update_meta_data('_jnt_abnormal_reason', $reason);
                }

                if (!in_array($scan_hash, $processed_scans, true)) {
                    $notes_to_add[] = sprintf(
                        __('ملاحظة مشكلة شحن من J&T Express (بوليصة: %s - كود 110): %s', 'bosta-woocommerce'),
                        $bill_code,
                        $reason !== '' ? $reason : __('غير محدد', 'bosta-woocommerce')
                    );
                    $processed_scans[] = $scan_hash;
                }
                continue;
            }

            if ($mapped === 'handed_to_jnt') {
                $is_ofd = ($scan_code === '94') || (
                    $scan_code === '' && in_array(mb_strtolower($scan_type, 'UTF-8'), ['ofd scan', 'delivery scan', 'out for delivery', '派件扫描'], true)
                );
                if ($is_ofd && !in_array($scan_hash, $processed_scans, true)) {
                    $staff_name    = sanitize_text_field((string) ($scan['staffName'] ?? ''));
                    $staff_contact = sanitize_text_field((string) ($scan['staffContact'] ?? ''));
                    if ($staff_name !== '' || $staff_contact !== '') {
                        $notes_to_add[] = sprintf(
                            __('الشحنة خرجت للتوصيل مع مندوب J&T Express (بوليصة: %s) - المندوب: %s | هاتف: %s', 'bosta-woocommerce'),
                            $bill_code,
                            $staff_name !== '' ? $staff_name : '—',
                            $staff_contact !== '' ? $staff_contact : '—'
                        );
                        $processed_scans[] = $scan_hash;
                    }
                }
            }

            $final_action      = $mapped;
            $latest_mapped_key = $scan_code !== '' ? $scan_code : $scan_type;
        }

        if (count($processed_scans) > 30) {
            $processed_scans = array_slice($processed_scans, -30);
        }
        $order->update_meta_data('_jnt_processed_scans', $processed_scans);

        foreach ($notes_to_add as $note) {
            $order->add_order_note($note);
        }

        if ($final_action === 'sign_scan') {
            $this->handle_sign_scan($order, $bill_code);
            return;
        }

        if ($final_action === 'returned') {
            $order->update_status(
                'returned',
                sprintf(
                    __('تم إرجاع الشحنة واستلام المرتجع عبر J&T Express (بوليصة: %s)', 'bosta-woocommerce'),
                    $bill_code
                )
            );
            return;
        }

        if ($final_action === 'handed_to_jnt') {
            if ($current_status !== 'handed_to_jnt') {
                $order->update_status(
                    'handed_to_jnt',
                    sprintf(
                        __('تم تحديث حالة الشحنة تلقائياً من J&T Express (بوليصة: %s - كود: %s)', 'bosta-woocommerce'),
                        $bill_code,
                        $latest_mapped_key
                    )
                );
                return;
            }
        }

        $order->save();
    }

    /**
     * Handle delivered / Sign scan (code 100).
     * Strictly checks _shipping_cod !== '' && !== null so explicit "0" is NOT treated as empty.
     *
     * @param WC_Order $order     Target WooCommerce order.
     * @param string   $bill_code J&T waybill number.
     */
    private function handle_sign_scan($order, $bill_code) {
        $shipping_cod = $order->get_meta('_shipping_cod', true);
        if ($shipping_cod !== '' && $shipping_cod !== null && $shipping_cod !== false) {
            $cod_amount = floatval($shipping_cod);
        } else {
            $cod_amount = floatval($order->get_total());
        }

        $payment_method = strtolower((string) $order->get_payment_method());

        if ($payment_method === 'cod' && $cod_amount > 0) {
            $order->save();
            do_action('jnt_handle_cod_collection', $order, [
                'codAmount'    => $cod_amount,
                'carrier_name' => 'J&T Express',
                'billCode'     => $bill_code,
            ]);
            return;
        }

        $order->update_status(
            'delivered',
            sprintf(
                __('تم تسليم الشحنة للعميل عبر J&T Express (بوليصة: %s)', 'bosta-woocommerce'),
                $bill_code
            )
        );
    }

    /**
     * Map J&T scanTypeCode first, falling back to scanType (EN/ZH) if code is absent.
     *
     * @param string $scan_code Numeric scan type code as string.
     * @param string $scan_type Text scan type label.
     * @return string|null 'handed_to_jnt' | 'abnormal' | 'sign_scan' | 'returned' | null
     */
    private function map_scan_event($scan_code, $scan_type) {
        $code_map = [
            '10'  => 'handed_to_jnt', // Pick up
            '20'  => 'handed_to_jnt', // Enter branch Scan
            '50'  => 'handed_to_jnt', // Sending Scan
            '90'  => 'handed_to_jnt', // Arrived at HUB
            '92'  => 'handed_to_jnt', // Arrival Scan
            '94'  => 'handed_to_jnt', // OFD Scan
            '120' => 'handed_to_jnt', // Holding / Left over scan
            '110' => 'abnormal',      // Problem Shipment Scan / Abnormal Scan
            '100' => 'sign_scan',     // Sign scan (delivered to customer)
            '13'  => 'returned',      // Returned Signed (returned to sender)
        ];

        if ($scan_code !== '' && isset($code_map[$scan_code])) {
            return $code_map[$scan_code];
        }

        if ($scan_code !== '') {
            // An explicit unknown code must be logged and ignored safely (HTTP 200).
            return null;
        }

        $normalized = mb_strtolower(trim($scan_type), 'UTF-8');
        $type_map   = [
            'pick up'               => 'handed_to_jnt',
            'pickup scan'           => 'handed_to_jnt',
            '快件揽收'                => 'handed_to_jnt',
            'enter branch scan'     => 'handed_to_jnt',
            '入仓扫描'                => 'handed_to_jnt',
            'sending scan'          => 'handed_to_jnt',
            '发件扫描'                => 'handed_to_jnt',
            'arrived at hub'        => 'handed_to_jnt',
            '中心到件'                => 'handed_to_jnt',
            'arrival scan'          => 'handed_to_jnt',
            'station arrival'       => 'handed_to_jnt',
            '到件扫描'                => 'handed_to_jnt',
            'ofd scan'              => 'handed_to_jnt',
            'delivery scan'         => 'handed_to_jnt',
            'out for delivery'      => 'handed_to_jnt',
            '派件扫描'                => 'handed_to_jnt',
            '出仓扫描'                => 'handed_to_jnt',
            'holding scan'          => 'handed_to_jnt',
            'left over scan'        => 'handed_to_jnt',
            '留仓件入仓'               => 'handed_to_jnt',
            'problem shipment scan' => 'abnormal',
            'abnormal scan'         => 'abnormal',
            '问题件扫描'               => 'abnormal',
            'sign scan'             => 'sign_scan',
            'signing scan'          => 'sign_scan',
            'signed'                => 'sign_scan',
            '快件签收'                => 'sign_scan',
            'returned signed'       => 'returned',
            'return signature'      => 'returned',
            '退件签收'                => 'returned',
        ];

        return $type_map[$normalized] ?? null;
    }

    /**
     * Standard HTTP 200 acknowledgement required by J&T Open Platform.
     *
     * @return WP_REST_Response
     */
    private static function success_response() {
        return new WP_REST_Response([
            'code' => '1',
            'msg'  => 'success',
            'data' => 'SUCCESS',
        ], 200);
    }
}
