<?php
/**
 * Bosta & J&T Order Status Manager
 * Handles automatic status changes after Bosta sync and J&T waybill creation.
 *
 * @version 3.0.0
 */

if (!defined('ABSPATH')) {
	exit;
}

class BSI_Order_Status_Manager {

	private static $is_updating = false;

	public function __construct() {
		// Handle status after saving order (align with external script behavior)
		add_action('woocommerce_after_order_object_save', [$this, 'check_bosta_sync'], 10, 2);

		// Handle automatic J&T status update & async trace subscription when jtawb is saved.
		// Note: No deleted_post_meta hook is added so Cancel J&T Order keeps J&T Express EGY default behavior.
		add_action('added_post_meta', [$this, 'check_jnt_awb_meta'], 10, 4);
		add_action('updated_post_meta', [$this, 'check_jnt_awb_meta'], 10, 4);
	}

	/**
	 * Whether an automatic internal status transition is currently running.
	 *
	 * @return bool
	 */
	public static function is_auto_updating() {
		return self::$is_updating;
	}

	/**
	 * Check and update status after Bosta sync
	 */
	public function check_bosta_sync($order, $data_store) {
		// Prevent recursive updates
		if (self::$is_updating) {
			return;
		}
		
		if (!$order instanceof WC_Order) {
			return;
		}

		$current_action = $_REQUEST['action'] ?? '';

		// Execute only when syncing to Bosta
		if ($current_action !== 'sync_to_bosta') {
			return;
		}

		// Check if auto status change is enabled
		if (get_option('bosta_auto_status_change', 'yes') !== 'yes') {
			return;
		}

		$current_status = $order->get_status();
		$sync_status = $order->get_meta('bosta_sync_status');
		$tracking_number = $order->get_meta('bosta_tracking_number');

		if ($sync_status === 'success' && !empty($tracking_number) && $current_status !== 'sent_to_bosta') {
			self::$is_updating = true;
			try {
				$order->update_status(
					'sent_to_bosta',
					__('Order successfully synced with Bosta', 'bosta-woocommerce'),
					true
				);
			} finally {
				self::$is_updating = false;
			}
		}
	}

	/**
	 * Transition order to sent_to_jnt and optionally schedule async trace/subscribe
	 * when J&T Express EGY saves the jtawb meta key.
	 *
	 * @param int    $meta_id    Meta row ID.
	 * @param int    $object_id  Post/order ID.
	 * @param string $meta_key   Meta key name.
	 * @param mixed  $meta_value Meta value.
	 */
	public function check_jnt_awb_meta($meta_id, $object_id, $meta_key, $meta_value) {
		if ($meta_key !== 'jtawb' || self::$is_updating) {
			return;
		}

		$awb = trim((string) $meta_value);
		if ($awb === '') {
			return;
		}

		$order = wc_get_order((int) $object_id);
		if (!$order instanceof WC_Order) {
			return;
		}

		$current_status = str_replace('wc-', '', (string) $order->get_status());
		$skip_statuses  = ['sent_to_jnt', 'handed_to_jnt', 'delivered', 'cod_collected', 'returned'];

		// 1. Auto-transition status to sent_to_jnt (bypasses manual role block via is_auto_updating()).
		if (get_option('jnt_auto_status_change', 'yes') === 'yes' && !in_array($current_status, $skip_statuses, true)) {
			self::$is_updating = true;
			try {
				$order->update_status(
					'sent_to_jnt',
					sprintf(__('تم إرسال الطلب إلى J&T Express (بوليصة: %s)', 'bosta-woocommerce'), $awb),
					false
				);
			} finally {
				self::$is_updating = false;
			}
		}

		// 2. Schedule async trace/subscribe via Action Scheduler (off until J&T sets endpoint Online).
		if (get_option('jnt_auto_subscribe_trace', 'no') === 'yes') {
			$already_subscribed = trim((string) $order->get_meta('_jnt_trace_subscribed_awb', true));
			if ($already_subscribed !== $awb) {
				if (function_exists('as_schedule_single_action')) {
					$args = [(int) $object_id, $awb];
					if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action('bsi_jnt_subscribe_waybill', $args, 'bsi-jnt')) {
						as_schedule_single_action(time(), 'bsi_jnt_subscribe_waybill', $args, 'bsi-jnt');
					}
				} else {
					do_action('bsi_jnt_subscribe_waybill', (int) $object_id, $awb);
				}
			}
		}
	}
}
