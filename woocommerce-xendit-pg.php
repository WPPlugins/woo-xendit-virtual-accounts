<?php
if (!defined('ABSPATH')) {
    exit;
}

/*
Plugin Name: Xendit Payment
Plugin URI: https://wordpress.org/plugins/woo-xendit-virtual-accounts
Description: Accept payments with Xendit. Seamlessly integrated into WooCommerce.
Version: 8.1.0
Requires Plugins: woocommerce
Text Domain: woo-xendit-virtual-accounts
Domain Path: /languages
Author: Xendit
Author URI: https://www.xendit.co/
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html
*/

define('WC_XENDIT_PG_VERSION', '8.1.0');
define('WC_XENDIT_PG_MAIN_FILE', __FILE__);
define('WC_XENDIT_PG_PLUGIN_PATH', untrailingslashit(plugin_dir_path(__FILE__)));

add_action('plugins_loaded', 'xendit_payment_init');

function xendit_payment_init()
{
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }

    if (!class_exists('WC_Xendit_PG')) {
        class WC_Xendit_PG
        {
            private static $instance;

            public static function get_instance()
            {
                if (self::$instance === null) {
                    self::$instance = new self();
                }

                return self::$instance;
            }

            private function __construct()
            {
                $this->init();
            }

            public function init()
            {
                require_once dirname(__FILE__) . '/libs/constants/constants.php';
                require_once dirname(__FILE__) . '/libs/class-wc-xendit-api.php';
                require_once dirname(__FILE__) . '/libs/class/integration-notification.php';
                require_once dirname(__FILE__) . '/libs/class/class-wc-xendit-notification-result.php';
                require_once dirname(__FILE__) . '/libs/class/class-wc-xendit-payment-session-notification-handler.php';
                require_once dirname(__FILE__) . '/libs/class/class-wc-xendit-oauth-handler.php';

                require_once dirname(__FILE__) . '/libs/helpers/class-wc-oauth-data.php';
                require_once dirname(__FILE__) . '/libs/helpers/class-wc-xendit-logger.php';
                require_once dirname(__FILE__) . '/libs/helpers/class-wc-xendit-site-data.php';
                require_once dirname(__FILE__) . '/libs/helpers/class-wc-sanitized-webhook.php';
                require_once dirname(__FILE__) . '/libs/helpers/class-wc-xendit-jwks-provider.php';
                require_once dirname(__FILE__) . '/libs/helpers/class-wc-xendit-signature-verifier.php';
                require_once dirname(__FILE__) . '/libs/class-wc-xendit-helper.php';
                require_once dirname(__FILE__) . '/libs/class-wc-xendit-payment-session.php';

                require_once dirname(__FILE__) . '/libs/cronjob/wc-cron-xendit-site-data.php';
                require_once dirname(__FILE__) . '/libs/blocks/class-wc-xendit-blocks.php';

                add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'plugin_action_links'));
                add_filter('woocommerce_payment_gateways', array($this, 'add_xendit_payment_gateway'));
            }

            /**
             * Adds plugin action links
             *
             * @since 1.0.0
             */
            public function plugin_action_links($links)
            {
                $setting_link = $this->get_setting_link();

                $plugin_links = array(
                    '<a href="' . $setting_link . '">' . esc_html(__('Settings', 'woo-xendit-virtual-accounts')) . '</a>',
                    '<a href="https://docs.xendit.co/integrations/woocommerce/">' . __('Docs', 'woo-xendit-virtual-accounts') . '</a>',
                    '<a href="https://help.xendit.co/hc/en-us">' . esc_html(__('Support', 'woo-xendit-virtual-accounts')) . '</a>',
                );
                return array_merge($plugin_links, $links);
            }

            /**
             * Get setting link.
             *
             * @return string Setting link
             * @since 1.0.0
             *
             */
            public function get_setting_link()
            {
                return admin_url('admin.php?page=wc-settings&tab=checkout&section=xendit_gateway');
            }

            /**
             * Add xendit payment methods
             *
             * @param array $methods
             * @return array $methods
             */
            public function add_xendit_payment_gateway($methods)
            {
                $methods[] = 'WC_Xendit_Payment_Session_Gateway';
                return $methods;
            }

            /**
             * Plugin url.
             *
             * @return string
             */
            public static function plugin_url()
            {
                return untrailingslashit(plugins_url('/', __FILE__));
            }

            /**
             * Plugin url.
             *
             * @return string
             */
            public static function plugin_abspath()
            {
                return trailingslashit(plugin_dir_path(__FILE__));
            }
        }

        $GLOBALS['wc_xendit_pg'] = WC_Xendit_PG::get_instance();
    }

    add_action('rest_api_init', function () {
        register_rest_route('xendit-wc/v1', '/disconnect', array(
            'methods' => 'DELETE',
            'callback' => 'xendit_disconect',
            'permission_callback' => function () {
                return current_user_can('administrator') || current_user_can('shop_manager');
            },
        ));
    });

    function xendit_disconect()
    {
        $handler = new WC_Xendit_Oauth_Handler();
        $handler->disconnect();

        $response = new WP_REST_Response(['message' => 'success']);
        $response->set_status(201);

        return $response;
    }

    add_action('rest_api_init', function () {
        register_rest_route('xendit-wc/v1', '/oauth_status', array(
            'methods' => 'GET',
            'callback' => 'xendit_oauth_status',
            'permission_callback' => function () {
                return current_user_can('administrator') || current_user_can('shop_manager');
            },
        ));
    });

    function xendit_oauth_status()
    {
        $data = ['is_connected' => false];
        $oauth_data = WC_Xendit_Oauth::getXenditOAuth();
        if (!empty($oauth_data)) {
            $data['is_connected'] = true;
        } else {
            $data['error_code'] = get_transient('xendit_oauth_error');
        }

        // Create the response object
        $response = new WP_REST_Response($data);
        // Add a custom status code
        $response->set_status(200);
        return $response;
    }


    add_action('woocommerce_api_xendit_integration_notification', 'check_xendit_integration_notification_response');
    function check_xendit_integration_notification_response()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('HTTP/1.1 501 Not Implemented');
            echo 'Invalid request method';
            exit;
        }

        try {
            $data = file_get_contents('php://input');
            $payload = json_decode($data, true);

            if (empty($payload) || !is_array($payload)) {
                header('HTTP/1.1 400 Bad Request');
                echo 'Invalid payload';
                exit;
            }

            $sanitized_payload = WC_Xendit_Sanitized_Webhook::map_and_sanitize_intg_notification_webhook($payload);

            if (!WC_Xendit_Signature_Verifier::verify_integration_notification_signature($sanitized_payload, $sanitized_payload->signature)) {
                header('HTTP/1.1 401 Unauthorized');
                echo 'Invalid signature';
                exit;
            }

            // Locate WooCommerce order
            $order = wc_get_order($sanitized_payload->woocommerce_order_id);

            if (!$order) {
                WC_Xendit_PG_Logger::log('[Integration notification process] Order #' . $sanitized_payload->woocommerce_order_id . ' is not found');
                header('HTTP/1.1 404 Not Found');
                echo esc_html('Order not found for id '.$sanitized_payload->woocommerce_order_id);
                exit;
            }

            $trigger = $sanitized_payload->trigger;
            switch ($trigger) {
                case 'payment_session':
                    handle_payment_session_notification($order, $sanitized_payload);
                    break;
                case 'payment_request':
                    handle_payment_request_notification($order, $sanitized_payload);
                    break;
                case 'refund':
                    handle_refund_notification($order, $sanitized_payload);
                    break;
                default:
                    WC_Xendit_PG_Logger::log('[Integration notification process] Unknown trigger: ' . $trigger);
                    header('HTTP/1.1 400 Bad Request');
                    echo 'Unknown trigger';
                    exit;
            }
        } catch (Exception $e) {
            WC_Xendit_PG_Logger::log('[Integration notification process] Error: ' . $e->getMessage());
            header('HTTP/1.1 500 Internal Server Error');
            echo 'Error processing callback';
            exit;
        }
    }

    /**
     * Handle payment_session trigger from integration notification webhook.
     *
     * Thin wrapper that delegates to WC_Xendit_Payment_Session_Notification_Handler
     * and translates the result into an HTTP response.
     *
     * @param WC_Order $order
     * @param IntegrationNotification $payload Sanitized webhook payload
     * @return void
     */
    function handle_payment_session_notification(WC_Order $order, IntegrationNotification $payload)
    {
        $result = WC_Xendit_Payment_Session_Notification_Handler::handle($order, $payload);

        header(sprintf('HTTP/1.1 %d', $result->http_status));
        echo esc_html($result->body);
        exit;
    }

    /**
     * Handle payment_request trigger from integration notification webhook.
     *
     * @param WC_Order $order
     * @param IntegrationNotification $payload Sanitized webhook payload
     * @return void
     */
    function handle_payment_request_notification(WC_Order $order, IntegrationNotification $payload)
    {
        // TODO: Implement payment request notification handling
        WC_Xendit_PG_Logger::log('[Integration notification process] payment_request trigger not yet implemented for order #' . $order->get_id());
        header('HTTP/1.1 501 Not Implemented');
        echo 'payment_request handler not implemented';
        exit;
    }

    /**
     * Handle refund trigger from integration notification webhook.
     *
     * Per ADR-009, refund notifications are no longer processed. Refunds are
     * handled synchronously in process_refund(). Return 503 so TPI knows
     * this endpoint does not handle refund triggers.
     *
     * @param WC_Order $order
     * @param IntegrationNotification $payload Sanitized webhook payload
     * @return void
     */
    function handle_refund_notification(WC_Order $order, IntegrationNotification $payload)
    {
        WC_Xendit_PG_Logger::log('[Integration notification process] refund trigger not yet implemented for order #' . $order->get_id());
        header('HTTP/1.1 501 Not Implemented');
        echo 'refund handler not implemented';
        exit;
    }

    add_action('woocommerce_api_wc_xendit_oauth', 'xendit_oauth');
    function xendit_oauth()
    {
        if (($_SERVER["REQUEST_METHOD"] !== "POST")) {
            header('HTTP/1.1 501 Not accessible on browser');
            echo 'Not accessible on browser';
            exit;
        }

        header('Content-Type: application/json; charset=utf-8');

        $data     = file_get_contents("php://input");
        $raw_data = json_decode($data, true);

        $handler = new WC_Xendit_Oauth_Handler();
        $result  = $handler->handle($raw_data);

        header("HTTP/1.1 {$result['status_code']} {$result['status_text']}");
        die(json_encode($result['body'], JSON_PRETTY_PRINT));
    }

    // register jquery and style on initialization
    add_action('init', 'xendit_register_script');
    function xendit_register_script()
    {
        wp_register_style('xendit_pg_style', plugins_url('/assets/css/xendit-pg-style.css', __FILE__), false, '1.0.1', 'all');
    }

    // use the registered jquery and style above
    add_action('wp_enqueue_scripts', 'xendit_enqueue_style');
    function xendit_enqueue_style()
    {
        wp_enqueue_style('xendit_pg_style');
    }

    add_action('admin_enqueue_scripts', 'xendit_admin_scripts');
    function xendit_admin_scripts($hook)
    {
        if ('post.php' !== $hook) {
            return;
        }

        wp_register_script('sweetalert', plugins_url().'/assets/js/frontend/sweetalert.min.js', null, null, true);
        wp_enqueue_script('sweetalert');
    }

    add_action('woocommerce_review_order_before_submit', 'xendit_add_disclaimer_text', 9);
    function xendit_add_disclaimer_text()
    {
        $chosen_payment_method = WC()->session->get('chosen_payment_method');

        if (!empty($chosen_payment_method) && strpos($chosen_payment_method, 'xendit') !== false) {
            echo '<p>'.esc_html__('By using this payment method, you agree that all submitted data for your order will be processed by payment processor.', 'woo-xendit-virtual-accounts').'</p>';
        }
    }

    add_filter('woocommerce_cart_needs_payment', 'filter_cart_needs_payment_callback', 100, 2);
    function filter_cart_needs_payment_callback($needs_payment, $cart)
    {
        return $cart->total > 0 ? $needs_payment : false;
    }

    add_filter('woocommerce_thankyou_order_received_text', 'xendit_woo_redirect_payment_url', 10, 2);
    function xendit_woo_redirect_payment_url($str, $order)
    {
        if (empty($_GET['order_id']) || !is_object($order)) {
            return $str;
        }

        if ('processing' === $order->get_status() || 'completed' === $order->get_status() || 'on-hold' === $order->get_status()) {
            return $str;
        }

        $order_id = wc_clean($_GET['order_id']);
        $order = wc_get_order($order_id);
        $payment_link_url = '';

        $payment_session_url = $order->get_meta('payment_session_payment_link_url');
        if (!empty($payment_session_url)) {
            $payment_link_url = $payment_session_url;
        }

        $delay = 3;

        include WC_XENDIT_PG_PLUGIN_PATH . '/libs/views/checkout/redirect-payment-url.php';
        return $str;
    }

    add_action('admin_notices', 'show_admin_notice_warning_on_test_mode');
    function show_admin_notice_warning_on_test_mode()
    {
        $xendit_invoice = WC_Xendit_Payment_Session_Gateway::instance();
        if ($xendit_invoice->developmentmode == 'yes' && $xendit_invoice->id == 'xendit_gateway') {
            print(wp_kses(
                '
                <div class="notice notice-warning">
                    <p>'.__('Xendit payments in TEST mode. Disable "Test Environment" in settings to accept payments. Your Xendit account must also be activated. Learn more <a href=\"https://docs.xendit.co/getting-started/activate-account\" target=\"_blank\">here</a>', 'woo-xendit-virtual-accounts').'</p>
                </div>',
                ['div' => ['class' => true], 'p' => true, 'a' => ['href' => true, 'target' => true]]
            )
            );
        }
    }
}

/**
 * Registers WC_Xendit_Blocks as a payment method for WooCommerce blocks.
 *
 * This method checks if the `AbstractPaymentMethodType` class from WooCommerce Blocks exists.
 * If it does, it registers WC_Xendit_Blocks as a payment method by adding an action to the `woocommerce_blocks_payment_method_type_registration` hook.
 *
 * @return void
 */
add_action('woocommerce_blocks_loaded', 'woocommerce_xendit_gateway_woocommerce_block_support');
function woocommerce_xendit_gateway_woocommerce_block_support()
{
    if (class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
        add_action(
            'woocommerce_blocks_payment_method_type_registration',
            function (Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry) {
                if (class_exists('WC_Xendit_Blocks')) {
                    $payment_method_registry->register(new WC_Xendit_Blocks());
                }
            }
        );
    }
}
