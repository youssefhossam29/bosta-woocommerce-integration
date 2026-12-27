<?php
/**
 * Bosta & J&T Settings Page
 *
 * @version 3.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class BSI_Settings {

    public function __construct() {
        add_filter('woocommerce_settings_tabs_array', [$this, 'add_settings_tab'], 50);
        add_action('woocommerce_settings_tabs_bosta', [$this, 'settings_tab_content']);
        add_action('woocommerce_update_options_bosta', [$this, 'update_settings']);
    }

    public function add_settings_tab($settings_tabs) {
        $settings_tabs['bosta'] = __('Bosta status Integration', 'bosta-woocommerce');
        return $settings_tabs;
    }

    public function settings_tab_content() {
        woocommerce_admin_fields($this->get_settings());
        $this->render_jnt_sandbox_box();
    }

    public function update_settings() {
        woocommerce_update_options($this->get_settings());

        // Trim whitespace from J&T API credentials and UUID after saving.
        foreach (['jnt_api_account', 'jnt_private_key', 'jnt_sandbox_uuid'] as $option_key) {
            $val = get_option($option_key, '');
            if (is_string($val)) {
                $trimmed = trim($val);
                if ($trimmed !== $val) {
                    update_option($option_key, $trimmed);
                }
            }
        }
    }

    public function get_settings() {
        $webhook_url     = rest_url('bosta/v1/webhook');
        $jnt_webhook_url = rest_url('jnt/v1/webhook');
        
        return [
            [
                'title' => __('Bosta status Integration Settings', 'bosta-woocommerce'),
                'type' => 'title',
                'desc' => __('Configure your Bosta shipping integration', 'bosta-woocommerce'),
                'id' => 'bosta_integration_settings'
            ],
            [
                'title' => __('Webhook Secret', 'bosta-woocommerce'),
                'type' => 'text',
                'desc' => __('Secret key for webhook authentication. Copy this to Bosta dashboard.', 'bosta-woocommerce'),
                'id' => 'bosta_webhook_secret',
                'default' => wp_generate_password(32, false),
                'css' => 'min-width:300px;'
            ],
            [
                'title' => __('Webhook URL', 'bosta-woocommerce'),
                'type' => 'text',
                'desc' => sprintf(
                    __('Copy this URL to Bosta dashboard: <code style="display:block;margin-top:10px;padding:10px;background:#f5f5f5;border:1px solid #ddd;">%s</code>', 'bosta-woocommerce'),
                    $webhook_url
                ),
                'id' => 'bosta_webhook_url_display',
                'default' => $webhook_url,
                'custom_attributes' => ['readonly' => 'readonly'],
                'css' => 'min-width:500px;'
            ],
            [
                'title' => __('Business URL', 'bosta-woocommerce'),
                'type' => 'text',
                'desc' => __('Bosta business dashboard URL', 'bosta-woocommerce'),
                'id' => 'bosta_business_url',
                'default' => 'https://business.bosta.co',
                'css' => 'min-width:300px;'
            ],
            [
                'title' => __('Auto Status Change', 'bosta-woocommerce'),
                'type' => 'checkbox',
                'desc' => __('Automatically update order status after syncing with Bosta', 'bosta-woocommerce'),
                'id' => 'bosta_auto_status_change',
                'default' => 'yes'
            ],
            [
                'title' => __('Enable Tracking Button', 'bosta-woocommerce'),
                'type' => 'checkbox',
                'desc' => __('Show Bosta tracking button on admin order page', 'bosta-woocommerce'),
                'id' => 'bosta_enable_tracking_button',
                'default' => 'yes'
            ],
            [
                'title' => __('Default Status After Payment', 'bosta-woocommerce'),
                'type' => 'select',
                'desc' => __('Order status after successful online payment', 'bosta-woocommerce'),
                'id' => 'bosta_default_payment_status',
                'options' => [
                    'processing' => __('Processing', 'woocommerce'),
                    'wc-confirm_preparing' => __('Confirm Preparing', 'bosta-woocommerce'),
                ],
                'default' => 'wc-confirm_preparing'
            ],
            [
                'type' => 'sectionend',
                'id' => 'bosta_integration_settings'
            ],
            
            // Role Permissions Section
            [
                'title' => __('Role-Based Permissions', 'bosta-woocommerce'),
                'type' => 'title',
                'desc' => __('Configure which order statuses each role can access', 'bosta-woocommerce'),
                'id' => 'bosta_permissions_settings'
            ],
            [
                'title' => __('Customer Service Statuses', 'bosta-woocommerce'),
                'type' => 'multiselect',
                'desc' => __('Order statuses that Customer Service can modify', 'bosta-woocommerce'),
                'id' => 'bosta_customer_service_statuses',
                'options' => $this->get_all_order_statuses(),
                'default' => ['pending', 'processing', 'cancelled', 'awaiting_confirm', 'confirm_preparing', 'delivered', 'returned'],
                'class' => 'wc-enhanced-select'
            ],
            [
                'title' => __('Warehouse Admin Statuses', 'bosta-woocommerce'),
                'type' => 'multiselect',
                'desc' => __('Order statuses that Warehouse Admin can modify', 'bosta-woocommerce'),
                'id' => 'bosta_warehouse_admin_statuses',
                'options' => $this->get_all_order_statuses(),
                'default' => ['ready_ship_agent', 'ready_ship_bosta', 'ready_ship_jnt'],
                'class' => 'wc-enhanced-select'
            ],
            [
                'title' => __('Packaging Team Statuses', 'bosta-woocommerce'),
                'type' => 'multiselect',
                'desc' => __('Order statuses that Packaging Team can modify', 'bosta-woocommerce'),
                'id' => 'bosta_packaging_team_statuses',
                'options' => $this->get_all_order_statuses(),
                'default' => ['sent_to_bosta', 'handed_to_agent', 'sent_to_jnt'],
                'class' => 'wc-enhanced-select'
            ],
            [
                'type' => 'sectionend',
                'id' => 'bosta_permissions_settings'
            ],

            // J&T Express Integration Settings Section
            [
                'title' => __('J&T Express Integration Settings', 'bosta-woocommerce'),
                'type'  => 'title',
                'desc'  => __('Configure your J&T Express Egypt shipping integration (completely independent from Bosta settings above).', 'bosta-woocommerce'),
                'id'    => 'jnt_integration_settings',
            ],
            [
                'title' => __('J&T API Account / API Key', 'bosta-woocommerce'),
                'type'  => 'text',
                'desc'  => __('Enter your account apiAccount value from the J&T Open Platform (open.jtjms-eg.com).', 'bosta-woocommerce'),
                'id'    => 'jnt_api_account',
                'default' => '',
                'css'   => 'min-width:300px;',
            ],
            [
                'title' => __('J&T Private Key', 'bosta-woocommerce'),
                'type'  => 'text',
                'desc'  => __('Enter your account privateKey used to verify the webhook security signature (digest).', 'bosta-woocommerce'),
                'id'    => 'jnt_private_key',
                'default' => '',
                'css'   => 'min-width:300px;',
            ],
            [
                'title' => __('J&T Webhook URL', 'bosta-woocommerce'),
                'type'  => 'text',
                'desc'  => sprintf(
                    __('Copy this URL to Logistics trajectory return on the J&T Open Platform: <code style="display:block;margin-top:10px;padding:10px;background:#f5f5f5;border:1px solid #ddd;">%s</code>', 'bosta-woocommerce'),
                    esc_html($jnt_webhook_url)
                ),
                'id'    => 'jnt_webhook_url_display',
                'value' => $jnt_webhook_url,
                'default' => $jnt_webhook_url,
                'custom_attributes' => ['readonly' => 'readonly'],
                'css'   => 'min-width:500px;',
            ],
            [
                'title'   => __('J&T Sandbox Debugging Mode', 'bosta-woocommerce'),
                'type'    => 'checkbox',
                'desc'    => __('Enable temporarily during Sandbox Mgt. testing only to accept the official Sandbox signature key. Disable after moving to Online.', 'bosta-woocommerce'),
                'id'      => 'jnt_sandbox_mode',
                'default' => 'no',
            ],
            [
                'title'   => __('J&T Sandbox UUID', 'bosta-woocommerce'),
                'type'    => 'text',
                'desc'    => __('Your developer account UUID from open.jtjms-eg.com used for Sandbox Joint Debugging.', 'bosta-woocommerce'),
                'id'      => 'jnt_sandbox_uuid',
                'default' => '3bbb49bc590745c7891b7b80c330da20',
                'css'     => 'min-width:350px;',
            ],
            [
                'title'   => __('Auto Status Change (J&T)', 'bosta-woocommerce'),
                'type'    => 'checkbox',
                'desc'    => __('Automatically update order status to sent_to_jnt when a J&T waybill (jtawb) is created.', 'bosta-woocommerce'),
                'id'      => 'jnt_auto_status_change',
                'default' => 'yes',
            ],
            [
                'title'   => __('Auto Subscribe Trace (J&T)', 'bosta-woocommerce'),
                'type'    => 'checkbox',
                'desc'    => __('Automatically send background trace/subscribe requests for new waybills. Keep disabled until Logistics track subscription is Online.', 'bosta-woocommerce'),
                'id'      => 'jnt_auto_subscribe_trace',
                'default' => 'no',
            ],
            [
                'type' => 'sectionend',
                'id'   => 'jnt_integration_settings',
            ],
        ];
    }

    /**
     * Render standalone AJAX box for J&T Sandbox Joint Debugging (trace/subscribe only).
     */
    private function render_jnt_sandbox_box() {
        $uuid  = trim((string) get_option('jnt_sandbox_uuid', '3bbb49bc590745c7891b7b80c330da20'));
        $nonce = wp_create_nonce('bsi_jnt_sandbox_debug');
        ?>
        <div style="margin-top:24px;padding:18px 20px;background:#fff;border:1px solid #ccd0d4;border-left:4px solid #dc2626;border-radius:4px;max-width:780px;">
            <h3 style="margin:0 0 8px 0;">
                <?php esc_html_e('J&T Sandbox Testing (Joint Debugging - Logistics track subscription)', 'bosta-woocommerce'); ?>
            </h3>
            <p style="margin:0 0 12px 0;color:#475569;">
                <?php
                printf(
                    esc_html__('Sends 3 consecutive test requests to trace/subscribe using the official Sandbox test waybill (%s) and the UUID saved above.', 'bosta-woocommerce'),
                    '<code>UEG000000190252</code>'
                );
                ?>
            </p>
            <button type="button" id="bsi-jnt-sandbox-btn" class="button button-secondary">
                <?php esc_html_e('Run Sandbox Test (Joint Debugging)', 'bosta-woocommerce'); ?>
            </button>
            <div id="bsi-jnt-sandbox-result" style="display:none;margin-top:12px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:4px;"></div>
        </div>
        <script type="text/javascript">
        jQuery(function($) {
            $('#bsi-jnt-sandbox-btn').on('click', function() {
                var $btn = $(this);
                var $out = $('#bsi-jnt-sandbox-result');
                var uuid = $('#jnt_sandbox_uuid').val() || '<?php echo esc_js($uuid); ?>';

                $btn.prop('disabled', true).text('Sending 3 test requests...');
                $out.hide().empty();

                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'bsi_jnt_sandbox_debug',
                        nonce: '<?php echo esc_js($nonce); ?>',
                        uuid: uuid
                    },
                    success: function(response) {
                        if (!response || !response.success || !response.data) {
                            $out.html('<strong style="color:#dc2626;">Test failed.</strong>').show();
                            return;
                        }
                        var data = response.data;
                        var html = '<p style="margin:0 0 6px 0;"><strong>Waybill:</strong> <code>' + $('<div>').text(data.waybill).html() + '</code> | <strong>UUID:</strong> <code>' + $('<div>').text(data.uuid).html() + '</code></p><ul style="margin:0;padding-inline-start:18px;">';
                        (data.attempts || []).forEach(function(item) {
                            var color = item.success ? '#16a34a' : '#dc2626';
                            var label = item.success ? '✓ Passed' : '✗ Failed';
                            html += '<li style="color:' + color + ';">Attempt #' + item.attempt + ': ' + label + ' (HTTP ' + item.http_code + ' | code: ' + $('<div>').text(item.code || '-').html() + ' | msg: ' + $('<div>').text(item.msg || '-').html() + ')</li>';
                        });
                        html += '</ul>';
                        $out.html(html).show();
                    },
                    error: function() {
                        $out.html('<strong style="color:#dc2626;">Server connection error while running the test.</strong>').show();
                    },
                    complete: function() {
                        $btn.prop('disabled', false).text('Run Sandbox Test (Joint Debugging)');
                    }
                });
            });
        });
        </script>
        <?php
    }

    private function get_all_order_statuses() {
        $statuses = wc_get_order_statuses();
        $clean_statuses = [];
        
        foreach ($statuses as $key => $label) {
            $clean_key = str_replace('wc-', '', $key);
            $clean_statuses[$clean_key] = $label;
        }
        
        return $clean_statuses;
    }
}
