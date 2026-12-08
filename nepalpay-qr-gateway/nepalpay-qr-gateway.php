<?php
/**
 * Plugin Name:       NEPALPAY Dynamic QR Gateway
 * Plugin URI:        https://github.com/Aashishkumarsah/woocommerce-nepalpay-qr
 * Description:       Merchant-presented NEPALPAY Dynamic QR payment gateway for WordPress and WooCommerce using NCHL OpenNPI (/qr/generateQR), STOMP WebSocket (/nqrws), Check Status fallback, and signed Payment Confirmation callbacks.
 * Version:           1.2.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Aashish Kumar Sah
 * Author URI:        https://github.com/Aashishkumarsah
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nepalpay-qr-gateway
 * WC requires at least: 8.0
 * WC tested up to:   9.4
 */

defined('ABSPATH') || exit;

define('NEPALPAY_QR_VERSION', '1.2.2');
define('NEPALPAY_QR_PLUGIN_FILE', __FILE__);
define('NEPALPAY_QR_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('NEPALPAY_QR_PLUGIN_URL', plugin_dir_url(__FILE__));
define('NEPALPAY_QR_DB_VERSION', '1.0.0');

require_once NEPALPAY_QR_PLUGIN_DIR . 'includes/class-nepalpay-crypto.php';
require_once NEPALPAY_QR_PLUGIN_DIR . 'includes/class-nepalpay-settings.php';
require_once NEPALPAY_QR_PLUGIN_DIR . 'includes/class-nepalpay-transactions.php';
require_once NEPALPAY_QR_PLUGIN_DIR . 'includes/class-nepalpay-api-client.php';
require_once NEPALPAY_QR_PLUGIN_DIR . 'includes/class-nepalpay-stomp-client.php';
require_once NEPALPAY_QR_PLUGIN_DIR . 'includes/class-nepalpay-rest-controller.php';
require_once NEPALPAY_QR_PLUGIN_DIR . 'includes/class-nepalpay-shortcode.php';

/**
 * Main plugin bootstrapper.
 */
final class Nepalpay_QR_Plugin {

    public const CRON_HOOK     = 'nepalpay_qr_reconcile_pending';
    public const CRON_SCHEDULE = 'nepalpay_five_minutes';

    /**
     * Guard flags for one-time asset registration and modal config localization.
     *
     * @var bool
     */
    private static $assets_registered = false;
    private static $modal_assets_enqueued = false;

    /**
     * Singleton instance.
     *
     * @var Nepalpay_QR_Plugin|null
     */
    private static $instance = null;

    /**
     * Returns singleton instance.
     */
    public static function instance(): Nepalpay_QR_Plugin {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor hooks.
     */
    private function __construct() {
        register_activation_hook(NEPALPAY_QR_PLUGIN_FILE, array(__CLASS__, 'activate'));
        if (function_exists('register_deactivation_hook')) {
            register_deactivation_hook(NEPALPAY_QR_PLUGIN_FILE, array(__CLASS__, 'deactivate'));
        }

        add_filter('cron_schedules', array(__CLASS__, 'register_cron_schedule'));
        add_action(self::CRON_HOOK, array(__CLASS__, 'run_background_reconciliation'));
        add_action('init', array($this, 'ensure_cron_scheduled'));
        add_action('plugins_loaded', array($this, 'init_components'));
        add_action('before_woocommerce_init', array($this, 'declare_wc_compatibility'));
        add_action('wp_enqueue_scripts', array($this, 'register_frontend_assets'));
        add_action('admin_enqueue_scripts', array($this, 'register_admin_assets'));
    }

    /**
     * Register 5-minute WP-Cron schedule interval for background reconciliation.
     *
     * @param mixed $schedules Existing cron schedules.
     * @return array<string, array<string, mixed>>
     */
    public static function register_cron_schedule($schedules): array {
        $schedules = is_array($schedules) ? $schedules : array();
        if (! isset($schedules[self::CRON_SCHEDULE])) {
            $schedules[self::CRON_SCHEDULE] = array(
                'interval' => 300,
                'display'  => 'Every 5 minutes (NEPALPAY QR)',
            );
        }
        return $schedules;
    }

    /**
     * Ensure 5-minute background reconciliation cron event is scheduled when gateway is active.
     */
    public function ensure_cron_scheduled(): void {
        if (! function_exists('wp_next_scheduled') || ! function_exists('wp_schedule_event')) {
            return;
        }
        $raw = Nepalpay_QR_Settings::get_raw_settings();
        if (empty($raw['enabled'])) {
            if (wp_next_scheduled(self::CRON_HOOK) && function_exists('wp_clear_scheduled_hook')) {
                wp_clear_scheduled_hook(self::CRON_HOOK);
            }
            return;
        }
        if (! wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 300, self::CRON_SCHEDULE, self::CRON_HOOK);
        }
    }

    /**
     * Reconcile recent unpaid transactions in the background via NCHL merchanttxnreport
     * so orders still complete even if a customer closes the browser after paying from gallery.
     */
    public static function run_background_reconciliation(): int {
        $cfg = Nepalpay_QR_Settings::get_active_config();
        if (! Nepalpay_QR_Settings::is_config_ready($cfg)) {
            return 0;
        }

        $lock_key = 'nepalpay_qr_cron_reconcile';
        if (! Nepalpay_QR_REST_Controller::acquire_cron_lock($lock_key, 240)) {
            return 0;
        }

        $completed_count = 0;
        try {
            $pending = Nepalpay_QR_Transactions::get_pending_for_reconciliation($cfg['env'], 10);
            foreach ($pending as $tx) {
                $trace_id = trim((string) ($tx->validation_trace_id ?? ''));
                if ('' === $trace_id) {
                    continue;
                }
                $report = Nepalpay_QR_API_Client::check_status_via_report($trace_id, (string) $tx->amount, $cfg);
                if (! is_wp_error($report) && 'completed' === ($report['state'] ?? '')) {
                    Nepalpay_QR_Transactions::mark_completed(
                        $tx->bill_number,
                        (string) ($report['debit_status'] ?? '000'),
                        (string) ($report['credit_status'] ?? ''),
                        'wp_cron_reconcile',
                        $report['raw'] ?? array()
                    );
                    $completed_count++;
                } elseif (! is_wp_error($report) && 'failed' === ($report['state'] ?? '')) {
                    Nepalpay_QR_Transactions::mark_failed($tx->bill_number, 'wp_cron_failed', $report['raw'] ?? array());
                } else {
                    Nepalpay_QR_Transactions::touch_updated_at((int) $tx->id);
                }
            }
        } finally {
            Nepalpay_QR_REST_Controller::release_cron_lock($lock_key);
        }

        return $completed_count;
    }

    /**
     * Plugin activation hook: create transaction table & register rewrite rules.
     */
    public static function activate(): void {
        Nepalpay_QR_Transactions::create_table();
        update_option('nepalpay_qr_db_version', NEPALPAY_QR_DB_VERSION);
        Nepalpay_QR_REST_Controller::instance()->register_literal_confirm_route();
        flush_rewrite_rules();
        update_option('nepalpay_qr_rewrite_version', NEPALPAY_QR_VERSION, false);
        $raw = Nepalpay_QR_Settings::get_raw_settings();
        if (! empty($raw['enabled']) && function_exists('wp_next_scheduled') && function_exists('wp_schedule_event') && ! wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 300, self::CRON_SCHEDULE, self::CRON_HOOK);
        }
    }

    /**
     * Plugin deactivation hook: clear background reconciliation cron event.
     */
    public static function deactivate(): void {
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
        }
    }

    /**
     * Declare WooCommerce HPOS and Checkout Blocks compatibility.
     */
    public function declare_wc_compatibility(): void {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'custom_order_tables',
                NEPALPAY_QR_PLUGIN_FILE,
                true
            );
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'cart_checkout_blocks',
                NEPALPAY_QR_PLUGIN_FILE,
                true
            );
        }
    }

    /**
     * Initialize core modules and optional WooCommerce integration.
     */
    public function init_components(): void {
        if (get_option('nepalpay_qr_db_version') !== NEPALPAY_QR_DB_VERSION) {
            Nepalpay_QR_Transactions::create_table();
            update_option('nepalpay_qr_db_version', NEPALPAY_QR_DB_VERSION);
        }

        Nepalpay_QR_Settings::instance();
        $rest_controller = Nepalpay_QR_REST_Controller::instance();
        Nepalpay_QR_Shortcode::instance();

        if (get_option('nepalpay_qr_rewrite_version') !== NEPALPAY_QR_VERSION) {
            add_action(
                'init',
                static function () use ($rest_controller): void {
                    $rest_controller->register_literal_confirm_route();
                    flush_rewrite_rules(false);
                    update_option('nepalpay_qr_rewrite_version', NEPALPAY_QR_VERSION, false);
                },
                20
            );
        }

        if (class_exists('WC_Payment_Gateway')) {
            require_once NEPALPAY_QR_PLUGIN_DIR . 'includes/class-wc-gateway-nepalpay-qr.php';

            add_action('template_redirect', array('WC_Gateway_Nepalpay_QR', 'maybe_redirect_paid_awaiting_order'));
            add_action('woocommerce_before_checkout_form', array('WC_Gateway_Nepalpay_QR', 'render_awaiting_payment_banner'), 5);
            add_filter('render_block_woocommerce/checkout', array('WC_Gateway_Nepalpay_QR', 'prepend_blocks_awaiting_banner'), 10, 1);

            add_filter('woocommerce_payment_gateways', array($this, 'register_wc_gateway'));
            add_action(
                'woocommerce_rest_checkout_process_payment_with_context',
                static function ($context): void {
                    if (is_object($context)
                        && isset($context->payment_method)
                        && 'nepalpay_qr' === $context->payment_method
                        && isset($context->payment_data)
                        && is_array($context->payment_data)
                    ) {
                        WC_Gateway_Nepalpay_QR::set_store_api_popup_flag(
                            ! empty($context->payment_data['nepalpay_qr_popup'])
                            && '1' === (string) $context->payment_data['nepalpay_qr_popup'],
                            ! empty($context->payment_data['nepalpay_qr_mobile'])
                            && '1' === (string) $context->payment_data['nepalpay_qr_mobile']
                        );
                    }
                },
                5,
                1
            );
            if (did_action('woocommerce_blocks_loaded')) {
                $this->register_wc_blocks_support();
            } else {
                add_action('woocommerce_blocks_loaded', array($this, 'register_wc_blocks_support'));
            }
        }
    }

    /**
     * Register WooCommerce gateway class.
     *
     * @param array<int, string> $gateways Existing gateway classes.
     * @return array<int, string>
     */
    public function register_wc_gateway(array $gateways): array {
        $gateways[] = 'WC_Gateway_Nepalpay_QR';
        return $gateways;
    }

    /**
     * Register WooCommerce Checkout Blocks payment method integration.
     */
    public function register_wc_blocks_support(): void {
        if (! class_exists('\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
            return;
        }
        require_once NEPALPAY_QR_PLUGIN_DIR . 'includes/class-nepalpay-blocks-support.php';
        add_action(
            'woocommerce_blocks_payment_method_type_registration',
            static function ($payment_method_registry) {
                $payment_method_registry->register(new Nepalpay_QR_Blocks_Support());
            }
        );
    }

    /**
     * Register public CSS/JS handles cleanly (idempotent).
     */
    public static function register_assets(): void {
        if (self::$assets_registered) {
            return;
        }
        self::$assets_registered = true;

        wp_register_style(
            'nepalpay-qr-style',
            NEPALPAY_QR_PLUGIN_URL . 'assets/css/nepalpay-qr.css',
            array(),
            NEPALPAY_QR_VERSION
        );

        wp_register_script(
            'nepalpay-qr-encoder',
            NEPALPAY_QR_PLUGIN_URL . 'assets/js/nepalpay-qr-encoder.js',
            array(),
            NEPALPAY_QR_VERSION,
            true
        );

        wp_register_script(
            'nepalpay-qr-checkout',
            NEPALPAY_QR_PLUGIN_URL . 'assets/js/nepalpay-qr-checkout.js',
            array('nepalpay-qr-encoder'),
            NEPALPAY_QR_VERSION,
            true
        );
    }

    /**
     * Enqueue NEPALPAY QR checkout modal assets and attach non-secret public modal config.
     */
    public static function enqueue_checkout_modal_assets(?array $cfg = null): void {
        $cfg = $cfg ?? Nepalpay_QR_Settings::get_active_config();
        if (! Nepalpay_QR_Settings::is_config_ready($cfg)) {
            return;
        }

        self::register_assets();
        wp_enqueue_style('nepalpay-qr-style');
        wp_enqueue_script('nepalpay-qr-encoder');
        wp_enqueue_script('nepalpay-qr-checkout');

        if (self::$modal_assets_enqueued) {
            return;
        }
        self::$modal_assets_enqueued = true;

        $modal_cfg = array(
            'initiateUrl'  => rest_url(Nepalpay_QR_REST_Controller::NAMESPACE . '/initiate'),
            'verifyUrl'    => rest_url(Nepalpay_QR_REST_Controller::NAMESPACE . '/verify'),
            'logoUrl'      => (string) ($cfg['logo_url'] ?? ''),
            'merchantName' => (string) (! empty($cfg['merchant_name']) ? $cfg['merchant_name'] : get_bloginfo('name')),
            'displayMode'  => (string) ($cfg['checkout_display_mode'] ?? 'dedicated_page'),
            'wsWindowSec'  => (int) ($cfg['ws_window_seconds'] ?? 180),
            'watchMode'    => (string) ($cfg['watch_mode'] ?? 'server_sse'),
        );

        if (function_exists('wp_add_inline_script')) {
            wp_add_inline_script(
                'nepalpay-qr-checkout',
                'window.NepalpayQRModalConfig = ' . wp_json_encode($modal_cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';',
                'before'
            );
        }
    }

    /**
     * Register public CSS/JS assets and enqueue checkout modal assets on WooCommerce checkout.
     */
    public function register_frontend_assets(): void {
        self::register_assets();

        if (function_exists('is_checkout') && is_checkout()
            && (! function_exists('is_wc_endpoint_url') || ! is_wc_endpoint_url('order-received'))
        ) {
            if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay')) {
                wp_enqueue_style('nepalpay-qr-style');
                wp_enqueue_script('nepalpay-qr-encoder');
                wp_enqueue_script('nepalpay-qr-checkout');
            }
            self::enqueue_checkout_modal_assets();
        }
    }

    /**
     * Register admin CSS/JS assets.
     *
     * @param mixed $hook_suffix Current admin hook suffix.
     */
    public function register_admin_assets($hook_suffix = ''): void {
        $hook_suffix = (string) $hook_suffix;
        if (false === strpos($hook_suffix, 'nepalpay-qr')) {
            return;
        }
        wp_enqueue_style(
            'nepalpay-qr-admin',
            NEPALPAY_QR_PLUGIN_URL . 'assets/css/nepalpay-qr.css',
            array(),
            NEPALPAY_QR_VERSION
        );
    }
}

Nepalpay_QR_Plugin::instance();
