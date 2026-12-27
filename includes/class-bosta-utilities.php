<?php
/**
 * Bosta Utilities
 * Helper functions and utilities for the plugin
 */

if (!defined('ABSPATH')) {
    exit;
}

class BSI_Utilities {

    /**
     * Get Bosta tracking URL for order
     */
    public static function get_tracking_url($order_id) {
        $order = wc_get_order($order_id);

        if (!$order) {
            return null;
        }

        $tracking_number = $order->get_meta('bosta_tracking_number');

        if (empty($tracking_number)) {
            return null;
        }

        $business_url = get_option('bosta_business_url', 'https://business.bosta.co');
        return trailingslashit($business_url) . 'orders/' . esc_attr($tracking_number);
    }

    /**
     * Log error to a single dedicated log file (not WordPress default, not daily rotated)
     *
     * @param string $message
     * @param array  $context
     */
    public static function log_error($message, $context = []) {
        $log_dir = WP_CONTENT_DIR . '/bosta-logs';

        if (!is_dir($log_dir)) {
            wp_mkdir_p($log_dir);
            $htaccess_file = $log_dir . '/.htaccess';
            if (!file_exists($htaccess_file)) {
                @file_put_contents($htaccess_file, "deny from all\n");
            }
            $index_file = $log_dir . '/index.php';
            if (!file_exists($index_file)) {
                @file_put_contents($index_file, "<?php\n// Silence is golden.\n");
            }
        }

        $log_file = $log_dir . '/errors.log';
        $timestamp = current_time('mysql');
        $entry = sprintf("[%s] [ERROR] %s", $timestamp, $message);

        if (!empty($context)) {
            $entry .= ' | ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $entry .= "\n";

        @file_put_contents($log_file, $entry, FILE_APPEND | LOCK_EX);
    }
}