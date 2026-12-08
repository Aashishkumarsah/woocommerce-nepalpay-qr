<?php
/**
 * Shortcode [nepalpay_qr_pay] and shared scan-to-pay UI widget renderer.
 */

defined('ABSPATH') || exit;

final class Nepalpay_QR_Shortcode {

    /**
     * Singleton instance.
     *
     * @var Nepalpay_QR_Shortcode|null
     */
    private static $instance = null;

    /**
     * Returns singleton instance.
     */
    public static function instance(): Nepalpay_QR_Shortcode {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_shortcode('nepalpay_qr_pay', array($this, 'handle_shortcode'));
    }

    /**
     * Shortcode handler: [nepalpay_qr_pay amount="500.00" reference="INV01" description="SaaS Plan"]
     *
     * @param array<string, string>|string $atts Shortcode attributes.
     */
    public function handle_shortcode($atts): string {
        $atts = shortcode_atts(
            array(
                'amount'       => '',
                'reference'    => '',
                'description'  => '',
                'button_label' => __('Pay with NEPALPAY QR', 'nepalpay-qr-gateway'),
            ),
            is_array($atts) ? $atts : array(),
            'nepalpay_qr_pay'
        );

        $cfg = Nepalpay_QR_Settings::get_active_config();
        if (! Nepalpay_QR_Settings::is_config_ready($cfg)) {
            return '<div class="nepalpay-notice">' . esc_html__('NEPALPAY QR payments are currently unavailable.', 'nepalpay-qr-gateway') . '</div>';
        }

        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (! headers_sent()) {
            nocache_headers();
        }

        $raw_amount   = trim((string) $atts['amount']);
        $fixed_amount = '' !== $raw_amount;
        if ($fixed_amount && ! Nepalpay_QR_Crypto::is_valid_npr_amount($raw_amount)) {
            return '<div class="nepalpay-notice">' . esc_html__('Invalid NEPALPAY QR payment amount configured.', 'nepalpay-qr-gateway') . '</div>';
        }
        $amount    = $fixed_amount ? Nepalpay_QR_Crypto::format_npr_amount($raw_amount) : '';
        $reference = sanitize_text_field((string) $atts['reference']);

        try {
            $form_token = $fixed_amount
                ? Nepalpay_QR_REST_Controller::create_session_token('shortcode_fixed', $reference, $amount, 43200)
                : Nepalpay_QR_REST_Controller::create_session_token('shortcode_open', $reference, '', 43200);
        } catch (RuntimeException $e) {
            return '<div class="nepalpay-notice">' . esc_html__('NEPALPAY QR payments are temporarily unavailable.', 'nepalpay-qr-gateway') . '</div>';
        }

        return self::render_payment_widget(
            array(
                'order_id'     => 0,
                'order_key'    => '',
                'amount'       => $amount,
                'fixed_amount' => $fixed_amount,
                'reference'    => $reference,
                'description'  => sanitize_text_field((string) $atts['description']),
                'button_label' => sanitize_text_field((string) $atts['button_label']),
                'form_token'   => $form_token,
            )
        );
    }

    /**
     * Render the Scan-to-Pay NEPALPAY QR widget (used by WooCommerce receipt page & shortcode).
     */
    public static function render_payment_widget(array $ctx): string {
        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (! headers_sent()) {
            nocache_headers();
        }

        wp_enqueue_style('nepalpay-qr-style');
        wp_enqueue_script('nepalpay-qr-encoder');
        wp_enqueue_script('nepalpay-qr-checkout');

        $cfg        = Nepalpay_QR_Settings::get_active_config();
        $order_id   = (int) ($ctx['order_id'] ?? 0);
        $auto_start = $order_id > 0;
        $widget_id  = 'nepalpay-qr-' . wp_generate_uuid4();

        $raw_merchant  = (string) (! empty($cfg['merchant_name']) ? $cfg['merchant_name'] : get_bloginfo('name'));
        $merchant_name = function_exists('wp_specialchars_decode')
            ? wp_specialchars_decode($raw_merchant, ENT_QUOTES)
            : html_entity_decode($raw_merchant, ENT_QUOTES, 'UTF-8');

        $config_json = wp_json_encode(
            array(
                'widgetId'       => $widget_id,
                'autoStart'      => $auto_start,
                'initiateUrl'    => rest_url(Nepalpay_QR_REST_Controller::NAMESPACE . '/initiate'),
                'verifyUrl'      => rest_url(Nepalpay_QR_REST_Controller::NAMESPACE . '/verify'),
                'orderId'        => $order_id,
                'orderKey'       => (string) ($ctx['order_key'] ?? ''),
                'amount'         => (string) ($ctx['amount'] ?? ''),
                'fixedAmount'    => ! empty($ctx['fixed_amount']) || $order_id > 0,
                'reference'      => (string) ($ctx['reference'] ?? ''),
                'formToken'      => (string) ($ctx['form_token'] ?? ''),
                'wsWindowSec'    => (int) $cfg['ws_window_seconds'],
                'watchMode'      => (string) $cfg['watch_mode'],
                'merchantName'   => $merchant_name,
                'logoUrl'        => (string) ($cfg['logo_url'] ?? ''),
            ),
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        ob_start();
        ?>
        <div id="<?php echo esc_attr($widget_id); ?>" class="nepalpay-qr-card" data-nepalpay-config="<?php echo esc_attr((string) $config_json); ?>">
            <div class="nepalpay-qr-header">
                <?php if (! empty($cfg['logo_url'])) : ?>
                    <img class="nepalpay-qr-logo" src="<?php echo esc_url((string) $cfg['logo_url']); ?>" alt="<?php esc_attr_e('NEPALPAY QR', 'nepalpay-qr-gateway'); ?>" />
                <?php endif; ?>
                <div class="nepalpay-qr-title-wrap">
                    <h3 class="nepalpay-qr-title"><?php esc_html_e('Scan to pay with NEPALPAY QR', 'nepalpay-qr-gateway'); ?></h3>
                    <?php if (! empty($ctx['description'])) : ?>
                        <p class="nepalpay-qr-desc"><?php echo esc_html((string) $ctx['description']); ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (! $auto_start) : ?>
                <div class="nepalpay-qr-form">
                    <?php if (empty($ctx['fixed_amount'])) : ?>
                        <label class="nepalpay-field">
                            <span><?php esc_html_e('Amount (NPR)', 'nepalpay-qr-gateway'); ?></span>
                            <input type="number" step="0.01" min="1" class="nepalpay-amount-input" placeholder="5.00" value="<?php echo esc_attr((string) ($ctx['amount'] ?? '')); ?>" />
                        </label>
                    <?php else : ?>
                        <div class="nepalpay-summary-row">
                            <span><?php esc_html_e('Amount:', 'nepalpay-qr-gateway'); ?></span>
                            <strong>NPR <?php echo esc_html((string) $ctx['amount']); ?></strong>
                        </div>
                    <?php endif; ?>
                    <button type="button" class="nepalpay-btn nepalpay-btn-primary nepalpay-start-btn">
                        <?php echo esc_html((string) ($ctx['button_label'] ?? __('Pay with NEPALPAY QR', 'nepalpay-qr-gateway'))); ?>
                    </button>
                </div>
            <?php endif; ?>

            <div class="nepalpay-qr-stage" style="<?php echo $auto_start ? '' : 'display:none;'; ?>">
                <div class="nepalpay-qr-meta">
                    <div class="nepalpay-meta-item">
                        <span><?php esc_html_e('Amount', 'nepalpay-qr-gateway'); ?></span>
                        <strong class="nepalpay-display-amount"><?php echo ! empty($ctx['amount']) ? esc_html('NPR ' . $ctx['amount']) : '—'; ?></strong>
                    </div>
                    <div class="nepalpay-meta-item">
                        <span><?php esc_html_e('Reference', 'nepalpay-qr-gateway'); ?></span>
                        <code class="nepalpay-display-ref">—</code>
                    </div>
                </div>

                <div class="nepalpay-qr-visual">
                    <div class="nepalpay-qr-box">
                        <div class="nepalpay-qr-loading"><?php esc_html_e('Generating NEPALPAY QR...', 'nepalpay-qr-gateway'); ?></div>
                    </div>
                </div>

                <div class="nepalpay-save-wrap">
                    <button type="button" class="nepalpay-btn nepalpay-btn-outline nepalpay-save-qr-btn" disabled>
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        <span><?php esc_html_e('Save QR image', 'nepalpay-qr-gateway'); ?></span>
                    </button>
                    <p class="nepalpay-save-hint"><?php esc_html_e('Paying from this phone? Save the QR, then open it from your banking app\'s gallery.', 'nepalpay-qr-gateway'); ?></p>
                    <div class="nepalpay-save-preview" style="display:none;"></div>
                </div>

                <p class="nepalpay-return-hint" style="display:none;"></p>

                <div class="nepalpay-status-banner nepalpay-status-waiting" role="status" aria-live="polite">
                    <span class="nepalpay-status-dot"></span>
                    <span class="nepalpay-status-text"><?php esc_html_e('Waiting for bank confirmation...', 'nepalpay-qr-gateway'); ?></span>
                    <span class="nepalpay-countdown"></span>
                </div>

                <p class="nepalpay-guidance-note">
                    <?php esc_html_e("Keep this screen open while paying. Auto-confirmation listens for ~3 minutes; the QR remains valid for ~1 day. If you paid after the 3-minute timer ends, click I've paid — Check status instead of regenerating.", 'nepalpay-qr-gateway'); ?>
                </p>

                <div class="nepalpay-qr-actions">
                    <button type="button" class="nepalpay-btn nepalpay-btn-secondary nepalpay-check-status-btn" disabled>
                        <?php esc_html_e("I've paid — Check status", 'nepalpay-qr-gateway'); ?>
                    </button>
                    <button type="button" class="nepalpay-btn nepalpay-btn-ghost nepalpay-regen-btn" style="display:none;">
                        <?php esc_html_e('Generate fresh QR', 'nepalpay-qr-gateway'); ?>
                    </button>
                </div>
            </div>

            <div class="nepalpay-error-box" style="display:none;" role="alert"></div>
        </div>
        <?php
        return (string) ob_get_clean();
    }
}
