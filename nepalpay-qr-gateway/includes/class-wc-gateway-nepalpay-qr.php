<?php
/**
 * WooCommerce Payment Gateway implementation for NEPALPAY Dynamic QR.
 * Compatible with Classic Checkout, WooCommerce Checkout Blocks, and HPOS.
 */

defined('ABSPATH') || exit;

class WC_Gateway_Nepalpay_QR extends WC_Payment_Gateway {

    /**
     * One-shot flag indicating Checkout Blocks Store API request supports the inline QR popup.
     *
     * @var bool
     */
    private static $store_api_popup = false;

    /**
     * One-shot flag indicating Checkout Blocks Store API request is from a mobile viewport.
     *
     * @var bool
     */
    private static $store_api_mobile = false;

    /**
     * Mark whether the current WooCommerce Store API checkout request supports popup mode.
     */
    public static function set_store_api_popup_flag(bool $enabled, bool $is_mobile = false): void {
        self::$store_api_popup  = $enabled;
        self::$store_api_mobile = $is_mobile;
    }

    /**
     * One-shot guard preventing duplicate awaiting-payment banners in a single request.
     *
     * @var bool
     */
    private static $awaiting_banner_rendered = false;

    /**
     * Reset the awaiting-payment banner guard (for isolated test runs).
     */
    public static function reset_awaiting_banner_guard(): void {
        self::$awaiting_banner_rendered = false;
    }

    /**
     * Return the current session's awaiting NEPALPAY order only if owned by the active customer.
     *
     * @return \WC_Order|object|null
     */
    private static function get_owned_awaiting_order() {
        if (! function_exists('WC') || ! WC() || ! isset(WC()->session) || ! WC()->session || ! function_exists('wc_get_order')) {
            return null;
        }
        $awaiting_id = absint(WC()->session->get('order_awaiting_payment'));
        if ($awaiting_id <= 0) {
            return null;
        }
        $order = wc_get_order($awaiting_id);
        if (! $order || 'nepalpay_qr' !== (string) $order->get_payment_method()) {
            return null;
        }
        $order_cid = method_exists($order, 'get_customer_id') ? (int) $order->get_customer_id() : 0;
        $curr_uid  = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        if ($order_cid !== $curr_uid) {
            return null;
        }
        return $order;
    }

    /**
     * Redirect customer to Thank You if an awaiting NEPALPAY order on session was already paid while away.
     */
    public static function maybe_redirect_paid_awaiting_order(): void {
        if (! function_exists('is_checkout') || ! is_checkout()) {
            return;
        }
        if (function_exists('is_wc_endpoint_url') && (is_wc_endpoint_url('order-pay') || is_wc_endpoint_url('order-received'))) {
            return;
        }
        $order = self::get_owned_awaiting_order();
        if ($order && $order->is_paid() && function_exists('wp_safe_redirect')) {
            wp_safe_redirect($order->get_checkout_order_received_url());
            if ('cli' !== PHP_SAPI) {
                exit;
            }
        }
    }

    /**
     * Build the checkout recovery banner HTML when session has an unpaid active NEPALPAY QR order.
     */
    public static function get_awaiting_payment_banner_html(): string {
        if (function_exists('is_wc_endpoint_url') && (is_wc_endpoint_url('order-pay') || is_wc_endpoint_url('order-received'))) {
            return '';
        }
        $order = self::get_owned_awaiting_order();
        if (! $order || $order->is_paid()) {
            return '';
        }
        $cfg = Nepalpay_QR_Settings::get_active_config();
        $tx  = Nepalpay_QR_Transactions::get_active_for_order(
            (int) $order->get_id(),
            Nepalpay_QR_Crypto::format_npr_amount($order->get_total()),
            $cfg['env']
        );
        if (! $tx) {
            return '';
        }
        $pay_url = $order->get_checkout_payment_url(true);
        ob_start();
        ?>
        <div class="nepalpay-awaiting-banner" role="region" aria-label="<?php esc_attr_e('Pending NEPALPAY Payment', 'nepalpay-qr-gateway'); ?>">
            <div class="nepalpay-awaiting-text">
                <strong>
                    <?php
                    echo esc_html(
                        sprintf(
                            /* translators: 1: order number, 2: NPR amount */
                            __('Order #%1$s (NPR %2$s) already has an active NEPALPAY QR.', 'nepalpay-qr-gateway'),
                            (string) $order->get_order_number(),
                            (string) $tx->amount
                        )
                    );
                    ?>
                </strong>
                <span><?php esc_html_e('If you already paid from your banking app, return to the payment page to confirm without paying twice.', 'nepalpay-qr-gateway'); ?></span>
            </div>
            <a class="button nepalpay-btn nepalpay-btn-primary" href="<?php echo esc_url($pay_url); ?>">
                <?php esc_html_e('Return to Payment & Check Status', 'nepalpay-qr-gateway'); ?>
            </a>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Show a recovery banner on Classic checkout when customer hits Back or reloads with an unpaid NEPALPAY QR order.
     */
    public static function render_awaiting_payment_banner(): void {
        if (self::$awaiting_banner_rendered) {
            return;
        }
        $html = self::get_awaiting_payment_banner_html();
        if ('' === $html) {
            return;
        }
        self::$awaiting_banner_rendered = true;
        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    /**
     * Prepend the recovery banner onto WooCommerce Checkout Blocks when customer reloads or hits Back.
     *
     * @param mixed $block_content Rendered block markup.
     */
    public static function prepend_blocks_awaiting_banner($block_content): string {
        $content = (string) $block_content;
        if (self::$awaiting_banner_rendered) {
            return $content;
        }
        $html = self::get_awaiting_payment_banner_html();
        if ('' === $html) {
            return $content;
        }
        self::$awaiting_banner_rendered = true;
        return $html . $content;
    }

    /**
     * Gateway constructor.
     */
    public function __construct() {
        $settings = Nepalpay_QR_Settings::get_raw_settings();

        $this->id                 = 'nepalpay_qr';
        $this->icon               = $settings['logo_url'];
        $this->has_fields         = false;
        $this->method_title       = __('NEPALPAY Dynamic QR', 'nepalpay-qr-gateway');
        $this->method_description = __('Accept instant scan-to-pay NEPALPAY Dynamic QR payments via NCHL OpenNPI & STOMP WebSocket.', 'nepalpay-qr-gateway');
        $this->supports           = array('products');

        $this->init_form_fields();
        $this->init_settings();

        $this->enabled                    = ! empty($settings['enabled']) ? 'yes' : 'no';
        $this->title                      = (string) ($settings['gateway_title'] ?: $this->get_option('title'));
        $this->description                = (string) ($settings['gateway_description'] ?: $this->get_option('description'));
        $this->settings['enabled']        = $this->enabled;
        $this->settings['title']          = $this->title;
        $this->settings['description']    = $this->description;

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        add_action('woocommerce_receipt_' . $this->id, array($this, 'render_receipt_page'));
        add_action('woocommerce_thankyou_' . $this->id, array($this, 'render_thankyou_details'));
    }

    /**
     * WooCommerce Payments tab settings (credentials live in encrypted NEPALPAY QR settings page).
     */
    public function init_form_fields() {
        $this->form_fields = array(
            'enabled' => array(
                'title'   => __('Enable/Disable', 'nepalpay-qr-gateway'),
                'type'    => 'checkbox',
                'label'   => __('Enable NEPALPAY Dynamic QR in WooCommerce', 'nepalpay-qr-gateway'),
                'default' => 'no',
            ),
            'title' => array(
                'title'       => __('Title', 'nepalpay-qr-gateway'),
                'type'        => 'text',
                'description' => __('Payment method title shown during checkout.', 'nepalpay-qr-gateway'),
                'default'     => __('NEPALPAY QR', 'nepalpay-qr-gateway'),
                'desc_tip'    => true,
            ),
            'description' => array(
                'title'       => __('Description', 'nepalpay-qr-gateway'),
                'type'        => 'textarea',
                'description' => __('Customer instructions shown on checkout.', 'nepalpay-qr-gateway'),
                'default'     => __('Scan & pay using any NEPALPAY-enabled mobile banking or wallet app.', 'nepalpay-qr-gateway'),
            ),
        );
    }

    /**
     * Render admin options screen with link to main encrypted credentials page.
     */
    public function admin_options() {
        $settings_url = admin_url('admin.php?page=nepalpay-qr-settings');
        ?>
        <h2><?php echo esc_html($this->get_method_title()); ?></h2>
        <div class="notice notice-info inline">
            <p>
                <?php esc_html_e('API keys, PFX RSA private key, Terminal ID, and WebSocket credentials are managed securely in the NEPALPAY QR Settings panel.', 'nepalpay-qr-gateway'); ?>
                <a class="button button-secondary" style="margin-left:8px;" href="<?php echo esc_url($settings_url); ?>">
                    <?php esc_html_e('Configure NEPALPAY Credentials & UAT', 'nepalpay-qr-gateway'); ?>
                </a>
            </p>
        </div>
        <table class="form-table">
            <?php $this->generate_settings_html(); ?>
        </table>
        <?php
    }

    /**
     * Sync WooCommerce enabled/title/description back to unified plugin settings.
     */
    public function process_admin_options() {
        $saved = parent::process_admin_options();
        $all   = Nepalpay_QR_Settings::get_raw_settings();

        $title                = sanitize_text_field((string) $this->get_option('title', $all['gateway_title']));
        $all['enabled']       = ('yes' === $this->get_option('enabled'));
        $all['gateway_title'] = '' !== $title ? $title : 'NEPALPAY QR';
        $all['gateway_description'] = sanitize_textarea_field((string) $this->get_option('description', $all['gateway_description']));
        update_option(Nepalpay_QR_Settings::OPTION_NAME, $all, false);

        return $saved;
    }

    /**
     * Check gateway availability (must be enabled, NPR currency, active env configured).
     */
    public function is_available() {
        $cfg = Nepalpay_QR_Settings::get_active_config();
        if (! Nepalpay_QR_Settings::is_config_ready($cfg)) {
            return false;
        }

        $allowed_currencies = apply_filters('nepalpay_qr_allowed_currencies', array('NPR'));
        if (function_exists('get_woocommerce_currency') && ! in_array(get_woocommerce_currency(), $allowed_currencies, true)) {
            return false;
        }

        return parent::is_available();
    }

    /**
     * Process checkout and send customer to order-pay screen displaying the dynamic QR modal/card.
     *
     * @param int $order_id WooCommerce Order ID.
     * @return array<string, string>
     */
    public function process_payment($order_id) {
        $order = wc_get_order($order_id);
        if (! $order) {
            wc_add_notice(__('Unable to locate order for NEPALPAY QR payment.', 'nepalpay-qr-gateway'), 'error');
            return array('result' => 'failure');
        }

        $allowed_currencies = apply_filters('nepalpay_qr_allowed_currencies', array('NPR'));
        if (! in_array((string) $order->get_currency(), (array) $allowed_currencies, true)) {
            wc_add_notice(__('NEPALPAY QR is only available for NPR orders.', 'nepalpay-qr-gateway'), 'error');
            return array('result' => 'failure');
        }

        if (! Nepalpay_QR_Crypto::is_valid_npr_amount($order->get_total())) {
            wc_add_notice(__('Order total must be a valid positive NPR amount.', 'nepalpay-qr-gateway'), 'error');
            return array('result' => 'failure');
        }

        $order->update_status('pending', __('Awaiting NEPALPAY Dynamic QR payment.', 'nepalpay-qr-gateway'));

        $cfg         = Nepalpay_QR_Settings::get_active_config();
        $mode        = (string) ($cfg['checkout_display_mode'] ?? 'dedicated_page');
        $post_popup  = isset($_POST['nepalpay_qr_popup']) && '1' === sanitize_text_field((string) wp_unslash($_POST['nepalpay_qr_popup'])); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $post_mobile = isset($_POST['nepalpay_qr_mobile']) && '1' === sanitize_text_field((string) wp_unslash($_POST['nepalpay_qr_mobile'])); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $is_pay_form = ! empty($_POST['woocommerce_pay']); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $client_ok   = $post_popup || self::$store_api_popup;
        $is_mobile   = (function_exists('wp_is_mobile') && wp_is_mobile()) || $post_mobile || self::$store_api_mobile;

        self::$store_api_popup  = false;
        self::$store_api_mobile = false;

        $use_popup = (! $is_pay_form) && $client_ok && (
            'popup_always' === $mode
            || ('smart_auto' === $mode && ! $is_mobile)
        );

        if ($use_popup) {
            return array(
                'result'   => 'success',
                'redirect' => '#nepalpay-qr-pay=' . (int) $order->get_id() . '.' . rawurlencode((string) $order->get_order_key()),
            );
        }

        return array(
            'result'   => 'success',
            'redirect' => $order->get_checkout_payment_url(true),
        );
    }

    /**
     * Render dynamic QR payment interface on WooCommerce order-pay receipt page.
     *
     * @param mixed $order_id WooCommerce Order ID.
     */
    public function render_receipt_page($order_id): void {
        $order_id = absint($order_id);
        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (! headers_sent()) {
            nocache_headers();
        }

        $order = wc_get_order($order_id);
        if (! $order) {
            return;
        }

        $provided_key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ('' === $provided_key || ! hash_equals((string) $order->get_order_key(), $provided_key)) {
            echo '<p>' . esc_html__('Invalid or missing order verification key.', 'nepalpay-qr-gateway') . '</p>';
            return;
        }

        if ($order->is_paid()) {
            $thankyou_url = $order->get_checkout_order_received_url();
            echo '<p>' . esc_html__('Payment completed. ', 'nepalpay-qr-gateway')
                . '<a href="' . esc_url($thankyou_url) . '">' . esc_html__('Continue to order confirmation', 'nepalpay-qr-gateway') . '</a></p>';
            echo '<script>window.location.replace(' . wp_json_encode($thankyou_url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');</script>';
            return;
        }

        echo Nepalpay_QR_Shortcode::render_payment_widget(
            array(
                'order_id'    => $order->get_id(),
                'order_key'   => $order->get_order_key(),
                'amount'      => Nepalpay_QR_Crypto::format_npr_amount($order->get_total()),
                'reference'   => '#' . $order->get_order_number(),
                'description' => sprintf(
                    /* translators: %s: order number */
                    __('Order #%s', 'nepalpay-qr-gateway'),
                    $order->get_order_number()
                ),
            )
        );
    }

    /**
     * Render payment confirmation metadata on order thank-you page.
     *
     * @param mixed $order_id WooCommerce Order ID.
     */
    public function render_thankyou_details($order_id): void {
        $order_id = absint($order_id);
        $order    = wc_get_order($order_id);
        if (! $order) {
            return;
        }

        $trace = (string) $order->get_meta('_nepalpay_validation_trace_id');
        $bill  = (string) $order->get_meta('_nepalpay_bill_number');

        if ($order->is_paid() && ('' !== $trace || '' !== $bill)) {
            ?>
            <section class="nepalpay-thankyou-box">
                <h3><?php esc_html_e('NEPALPAY QR Payment Confirmation', 'nepalpay-qr-gateway'); ?></h3>
                <p>
                    <?php esc_html_e('Payment completed.', 'nepalpay-qr-gateway'); ?>
                    <?php if ('' !== $bill) : ?>
                        <br /><strong><?php esc_html_e('Reference:', 'nepalpay-qr-gateway'); ?></strong> <code><?php echo esc_html($bill); ?></code>
                    <?php endif; ?>
                    <?php if ('' !== $trace) : ?>
                        <br /><strong><?php esc_html_e('Validation Trace ID:', 'nepalpay-qr-gateway'); ?></strong> <code><?php echo esc_html($trace); ?></code>
                    <?php endif; ?>
                </p>
            </section>
            <?php
        } elseif (! $order->is_paid()) {
            ?>
            <p>
                <a class="button" href="<?php echo esc_url($order->get_checkout_payment_url(true)); ?>">
                    <?php esc_html_e('Complete NEPALPAY QR Payment', 'nepalpay-qr-gateway'); ?>
                </a>
            </p>
            <?php
        }
    }
}
