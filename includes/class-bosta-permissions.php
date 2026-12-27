<?php
/**
 * Bosta & J&T Permissions Manager
 * Handles role-based permissions for order status changes and bulk actions.
 *
 * @version 3.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class BSI_Permissions_Manager {

    public function __construct() {
        add_action('woocommerce_before_order_object_save', [$this, 'validate_permissions'], 10, 1);

        // Intercept J&T bulk actions at priority 5 (before J&T Express EGY runs at priority 10).
        add_filter('handle_bulk_actions-edit-shop_order', [$this, 'validate_jnt_bulk_actions'], 5, 3);
        add_filter('handle_bulk_actions-woocommerce_page_wc-orders', [$this, 'validate_jnt_bulk_actions'], 5, 3);
    }

    /**
     * Restrict J&T create/cancel bulk actions to authorized shipping roles before J&T API calls run.
     *
     * @param string $redirect_to Redirect URL.
     * @param string $action      Bulk action slug.
     * @param array  $order_ids   Selected order IDs.
     * @return string
     */
    public function validate_jnt_bulk_actions($redirect_to, $action, $order_ids) {
        if (!in_array($action, ['jnt_create_order', 'jnt_cancel_order'], true)) {
            return $redirect_to;
        }

        if (!is_user_logged_in()) {
            wp_die(
                __('You are not authorized to perform J&T Express actions.', 'bosta-woocommerce'),
                __('Permission Denied', 'bosta-woocommerce'),
                ['response' => 403, 'back_link' => true]
            );
        }

        $user          = wp_get_current_user();
        $roles         = (array) $user->roles;
        $allowed_roles = ['warehouse_admin', 'shop_manager', 'administrator'];

        if (!array_intersect($allowed_roles, $roles)) {
            wp_die(
                __('You are not authorized to send or cancel J&T Express orders. Only Warehouse Admins, Shop Managers, and Administrators can perform this action.', 'bosta-woocommerce'),
                __('Permission Denied', 'bosta-woocommerce'),
                ['response' => 403, 'back_link' => true]
            );
        }

        return $redirect_to;
    }

    /**
     * Validate user permissions before saving an order
     */
    public function validate_permissions($order) {
        // Bypass permission validation for REST API requests (webhooks, etc.)
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return;
        }

        // Bypass permission validation for trusted internal auto-status transitions (e.g. sent_to_bosta / sent_to_jnt).
        if (class_exists('BSI_Order_Status_Manager') && BSI_Order_Status_Manager::is_auto_updating()) {
            return;
        }

        if (!is_user_logged_in() || !($order instanceof WC_Order)) {
            return;
        }

        $user = wp_get_current_user();
        $roles = (array) $user->roles;
        
        // Admins and shop managers have full access
        if (array_intersect(['administrator', 'shop_manager'], $roles)) {
            return;
        }

        // Validate bulk action permissions
        $this->validate_bulk_action($roles);
        
        // Validate order status change permissions
        $this->validate_status_change($order, $roles);
    }

    /**
     * Validate order status change permissions
     */
    private function validate_status_change($order, $roles) {
        $old_status = $order->get_status();
        $new_status = isset($_POST['order_status'])
            ? str_replace('wc-', '', sanitize_text_field($_POST['order_status']))
            : $old_status;

        // Get allowed statuses for user's role
        $allowed_statuses = self::get_allowed_statuses($roles);

        // Prevent unauthorized status changes
        if (!empty($allowed_statuses) && !in_array($new_status, $allowed_statuses)) {
            $order->set_status($old_status);
            
            wp_die(
                sprintf(
                    __('You are not authorized to change the order status to "%s". Please contact an administrator.', 'bosta-woocommerce'),
                    $new_status
                ),
                __('Permission Denied', 'bosta-woocommerce'),
                ['response' => 403, 'back_link' => true]
            );
        }
    }

    /**
     * Validate bulk action permissions
     */
    private function validate_bulk_action($roles) {
        $current_action = $_REQUEST['action'] ?? '';
        if ($current_action !== 'sync_to_bosta') {
            return;
        }

        $allowed_roles = ['warehouse_admin', 'shop_manager', 'administrator'];

        if (!array_intersect($allowed_roles, $roles)) {
            wp_die(
                __('You are not authorized to send orders to Bosta. Only Warehouse Admins and Shop Managers can perform this action.', 'bosta-woocommerce'),
                __('Permission Denied', 'bosta-woocommerce'),
                ['response' => 403, 'back_link' => true]
            );
        }
    }

    /**
     * Get allowed statuses for user roles
     */
    public static function get_allowed_statuses($roles) {
        $allowed_statuses = [];

        if (in_array('customer_service', $roles)) {
            $allowed_statuses = get_option('bosta_customer_service_statuses', [
                'pending',
                'processing',
                'cancelled',
                'awaiting_confirm',
                'confirm_preparing',
                'delivered',
                'returned',
            ]);
        } elseif (in_array('warehouse_admin', $roles)) {
            $allowed_statuses = get_option('bosta_warehouse_admin_statuses', [
                'ready_ship_agent',
                'ready_ship_bosta',
                'ready_ship_jnt',
            ]);
        } elseif (in_array('packaging_team', $roles)) {
            $allowed_statuses = get_option('bosta_packaging_team_statuses', [
                'sent_to_bosta',
                'handed_to_agent',
                'sent_to_jnt',
            ]);
        }

        return (array) $allowed_statuses;
    }
}
