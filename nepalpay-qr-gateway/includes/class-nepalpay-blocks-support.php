<?php
/**
 * WooCommerce Checkout Blocks integration for NEPALPAY Dynamic QR.
 */

defined('ABSPATH') || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class Nepalpay_QR_Blocks_Support extends AbstractPaymentMethodType {

    /**
     * Payment method ID matching WC_Gateway_Nepalpay_QR::$id.
     *
     * @var string
     */
    protected $name = 'nepalpay_qr';

    /**
     * Initialize settings.
     */
    public function initialize() {
        $this->settings = get_option('woocommerce_nepalpay_qr_settings', array());
    }

    /**
     * Return true if payment method is enabled and available.
     */
    public function is_active() {
        $cfg = Nepalpay_QR_Settings::get_active_config();
        if (! Nepalpay_QR_Settings::is_config_ready($cfg)) {
            return false;
        }
        $allowed_currencies = apply_filters('nepalpay_qr_allowed_currencies', array('NPR'));
        if (function_exists('get_woocommerce_currency') && ! in_array(get_woocommerce_currency(), $allowed_currencies, true)) {
            return false;
        }
        return true;
    }

    /**
     * Register frontend script for Checkout Block.
     *
     * @return array<int, string>
     */
    public function get_payment_method_script_handles() {
        if (class_exists('Nepalpay_QR_Plugin')) {
            Nepalpay_QR_Plugin::enqueue_checkout_modal_assets();
        }

        wp_register_script(
            'nepalpay-qr-blocks',
            NEPALPAY_QR_PLUGIN_URL . 'assets/js/nepalpay-blocks.js',
            array('wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'nepalpay-qr-checkout'),
            NEPALPAY_QR_VERSION,
            true
        );

        return array('nepalpay-qr-blocks');
    }

    /**
     * Expose gateway title, description, and NEPALPAY logo to Checkout Blocks.
     *
     * @return array<string, mixed>
     */
    public function get_payment_method_data() {
        $all = Nepalpay_QR_Settings::get_raw_settings();
        return array(
            'title'       => (string) ($this->get_setting('title') ?: $all['gateway_title']),
            'description' => (string) ($this->get_setting('description') ?: $all['gateway_description']),
            'logoUrl'     => (string) $all['logo_url'],
            'supports'    => array('products'),
        );
    }
}
