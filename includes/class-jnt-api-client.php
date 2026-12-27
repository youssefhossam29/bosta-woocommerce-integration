<?php
/**
 * J&T Express Open Platform API Client
 *
 * Handles outbound requests to J&T Express Egypt Open Platform API
 * (Logistics track subscription and Sandbox Joint Debugging).
 *
 * @package Bosta_WooCommerce_Integration
 * @since   3.0.0
 * @version 3.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class BSI_JNT_API_Client {

    /**
     * J&T Open Platform endpoints and official Sandbox constants.
     */
    const SANDBOX_BASE_URL    = 'https://demoopenapi.jtjms-eg.com/webopenplatformapi/api';
    const PRODUCTION_BASE_URL = 'https://openapi.jtjms-eg.com/webopenplatformapi/api';
    const SANDBOX_API_ACCOUNT = '292508153084379141';
    const SANDBOX_PRIVATE_KEY = 'a0a1047cce70493c9d5d29704f05d0d9';
    const SANDBOX_TEST_WAYBILL = 'UEG000000190252';
    const DEFAULT_SANDBOX_UUID = '3bbb49bc590745c7891b7b80c330da20';

    /**
     * All active J&T tracking node IDs (node 2 is deprecated in J&T docs).
     */
    const TRACE_NODES = '1&3&4&5&6&7&8&9&10&11&12&13&14&15';

    public function __construct() {
        add_action('bsi_jnt_subscribe_waybill', [$this, 'handle_scheduled_subscribe'], 10, 2);
        add_action('wp_ajax_bsi_jnt_sandbox_debug', [$this, 'ajax_run_sandbox_debug']);
    }

    /**
     * Compute J&T Open Platform header digest signature.
     * Official formula: Base64(raw MD5(bizContent + privateKey)).
     *
     * @param string $biz_json    Raw JSON string sent as bizContent.
     * @param string $private_key J&T privateKey.
     * @return string Base64-encoded 24-character signature string.
     */
    public static function generate_digest($biz_json, $private_key) {
        return base64_encode(md5($biz_json . $private_key, true));
    }

    /**
     * Send a signed x-www-form-urlencoded request to J&T Open Platform API.
     *
     * @param string $endpoint    Relative API endpoint (e.g. 'trace/subscribe').
     * @param array  $payload     Business parameters array to encode as JSON.
     * @param string $api_account API Account header value.
     * @param string $private_key Private key for digest generation.
     * @param string $base_url    Sandbox or Production base URL.
     * @param string $uuid        Optional Sandbox UUID query parameter.
     * @return array Structured result array.
     */
    private function send_request($endpoint, array $payload, $api_account, $private_key, $base_url, $uuid = '') {
        $biz_json  = wp_json_encode($payload, JSON_UNESCAPED_UNICODE);
        $digest    = self::generate_digest($biz_json, $private_key);
        $timestamp = (string) round(microtime(true) * 1000);

        $url = untrailingslashit($base_url) . '/' . ltrim($endpoint, '/');
        if ($uuid !== '') {
            $url = add_query_arg('uuid', $uuid, $url);
        }

        $response = wp_remote_post($url, [
            'timeout' => 25,
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded;charset=utf-8',
                'apiAccount'   => (string) $api_account,
                'digest'       => $digest,
                'timestamp'    => $timestamp,
            ],
            'body' => http_build_query(['bizContent' => $biz_json], '', '&'),
        ]);

        if (is_wp_error($response)) {
            return [
                'success'   => false,
                'http_code' => 0,
                'code'      => 'wp_error',
                'msg'       => $response->get_error_message(),
                'raw'       => '',
            ];
        }

        $http_code = (int) wp_remote_retrieve_response_code($response);
        $raw_body  = (string) wp_remote_retrieve_body($response);
        $decoded   = json_decode($raw_body, true);

        $api_code = is_array($decoded) && isset($decoded['code']) ? (string) $decoded['code'] : '';
        $api_msg  = is_array($decoded) && isset($decoded['msg']) ? (string) $decoded['msg'] : '';

        return [
            'success'   => ($http_code >= 200 && $http_code < 300 && $api_code === '1'),
            'http_code' => $http_code,
            'code'      => $api_code,
            'msg'       => $api_msg,
            'raw'       => $raw_body,
        ];
    }

    /**
     * Subscribe a J&T waybill to push tracking updates to our webhook.
     *
     * @param string $awb      J&T waybill number (jtawb).
     * @param int    $order_id Optional WooCommerce order ID to store subscription meta.
     * @return array Structured result array.
     */
    public function subscribe_waybill($awb, $order_id = 0) {
        $awb         = trim((string) $awb);
        $api_account = trim((string) get_option('jnt_api_account', ''));
        $private_key = trim((string) get_option('jnt_private_key', ''));

        if ($awb === '') {
            return [
                'success'   => false,
                'http_code' => 0,
                'code'      => 'missing_awb',
                'msg'       => 'Waybill number is empty.',
                'raw'       => '',
            ];
        }

        if ($api_account === '' || $private_key === '') {
            BSI_Utilities::log_jnt('Skipped J&T trace/subscribe: API credentials are not configured', [
                'order_id' => (int) $order_id,
                'awb'      => $awb,
            ]);
            return [
                'success'   => false,
                'http_code' => 0,
                'code'      => 'missing_credentials',
                'msg'       => 'J&T API credentials are not configured.',
                'raw'       => '',
            ];
        }

        $payload = [
            'id'   => (string) $api_account,
            'list' => [
                [
                    'traceNode'   => self::TRACE_NODES,
                    'waybillCode' => $awb,
                ],
            ],
        ];

        $result = $this->send_request(
            'trace/subscribe',
            $payload,
            $api_account,
            $private_key,
            self::PRODUCTION_BASE_URL
        );

        if ($result['success']) {
            if ($order_id > 0) {
                $order = wc_get_order((int) $order_id);
                if ($order) {
                    $order->update_meta_data('_jnt_trace_subscribed_awb', $awb);
                    $order->update_meta_data('_jnt_trace_subscribed_at', current_time('mysql'));
                    $order->save_meta_data();
                } else {
                    update_post_meta((int) $order_id, '_jnt_trace_subscribed_awb', $awb);
                    update_post_meta((int) $order_id, '_jnt_trace_subscribed_at', current_time('mysql'));
                }
            }
        } else {
            BSI_Utilities::log_jnt('J&T trace/subscribe failed', [
                'order_id'  => (int) $order_id,
                'awb'       => $awb,
                'http_code' => $result['http_code'],
                'code'      => $result['code'],
                'msg'       => $result['msg'],
                'raw'       => substr($result['raw'], 0, 500),
            ]);
        }

        return $result;
    }

    /**
     * Action Scheduler callback for async waybill subscription.
     *
     * @param int    $order_id WooCommerce order ID.
     * @param string $awb      J&T waybill number.
     */
    public function handle_scheduled_subscribe($order_id, $awb) {
        $this->subscribe_waybill((string) $awb, (int) $order_id);
    }

    /**
     * Run the 3 required Sandbox Joint Debugging calls for trace/subscribe.
     *
     * @param string $uuid Sandbox UUID from open.jtjms-eg.com.
     * @return array Summary of all 3 attempts.
     */
    public function run_sandbox_joint_debugging($uuid = '') {
        $uuid = trim((string) $uuid);
        if ($uuid === '') {
            $uuid = trim((string) get_option('jnt_sandbox_uuid', self::DEFAULT_SANDBOX_UUID));
        }

        $payload = [
            'id'   => self::SANDBOX_API_ACCOUNT,
            'list' => [
                [
                    'traceNode'   => self::TRACE_NODES,
                    'waybillCode' => self::SANDBOX_TEST_WAYBILL,
                ],
            ],
        ];

        $attempts    = [];
        $all_success = true;

        for ($i = 1; $i <= 3; $i++) {
            $res = $this->send_request(
                'trace/subscribe',
                $payload,
                self::SANDBOX_API_ACCOUNT,
                self::SANDBOX_PRIVATE_KEY,
                self::SANDBOX_BASE_URL,
                $uuid
            );

            $attempts[] = [
                'attempt'   => $i,
                'success'   => $res['success'],
                'http_code' => $res['http_code'],
                'code'      => $res['code'],
                'msg'       => $res['msg'],
            ];

            if (!$res['success']) {
                $all_success = false;
            }

            if ($i < 3) {
                usleep(250000);
            }
        }

        return [
            'all_success' => $all_success,
            'uuid'        => $uuid,
            'waybill'     => self::SANDBOX_TEST_WAYBILL,
            'attempts'    => $attempts,
        ];
    }

    /**
     * AJAX handler for the Sandbox Joint Debugging button on the settings page.
     */
    public function ajax_run_sandbox_debug() {
        check_ajax_referer('bsi_jnt_sandbox_debug', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Insufficient permissions.', 'bosta-woocommerce')], 403);
        }

        $uuid   = isset($_POST['uuid']) ? sanitize_text_field(wp_unslash($_POST['uuid'])) : '';
        $result = $this->run_sandbox_joint_debugging($uuid);

        wp_send_json_success($result);
    }
}
