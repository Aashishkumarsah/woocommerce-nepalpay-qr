<?php
/**
 * Admin settings management for NEPALPAY Dynamic QR.
 * Enforces separate Sandbox (UAT) & Production credentials (Mistake M9),
 * encrypted secret storage, and Mistake M4/M5 validations.
 */

defined('ABSPATH') || exit;

final class Nepalpay_QR_Settings {

    public const OPTION_NAME = 'nepalpay_qr_settings';

    private const SECRET_FIELDS = array(
        'basic_auth_password',
        'api_key',
        'rsa_private_key',
        'ws_api_token',
        'confirm_callback_password',
    );

    /**
     * Guard flag preventing circular sync with WooCommerce option hooks.
     *
     * @var bool
     */
    private static $syncing_wc = false;

    /**
     * Singleton instance.
     *
     * @var Nepalpay_QR_Settings|null
     */
    private static $instance = null;

    /**
     * Returns singleton instance.
     */
    public static function instance(): Nepalpay_QR_Settings {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', array($this, 'register_admin_menus'));
        add_action('admin_init', array($this, 'handle_admin_actions'));
        add_action('update_option_woocommerce_nepalpay_qr_settings', array($this, 'sync_from_wc_option'), 10, 2);
        add_action('add_option_woocommerce_nepalpay_qr_settings', array($this, 'sync_from_wc_option_added'), 10, 2);
    }

    /**
     * Sync enable/title/description changes made from WooCommerce Payments screen (including AJAX toggles).
     *
     * @param mixed $old_value Previous option value.
     * @param mixed $new_value Updated option value.
     */
    public function sync_from_wc_option($old_value, $new_value): void {
        if (self::$syncing_wc || ! is_array($new_value)) {
            return;
        }
        self::$syncing_wc = true;
        $all = self::get_raw_settings();
        if (isset($new_value['enabled'])) {
            $all['enabled'] = ('yes' === $new_value['enabled']);
        }
        if (isset($new_value['title']) && '' !== (string) $new_value['title']) {
            $all['gateway_title'] = sanitize_text_field((string) $new_value['title']);
        }
        if (isset($new_value['description'])) {
            $all['gateway_description'] = sanitize_textarea_field((string) $new_value['description']);
        }
        update_option(self::OPTION_NAME, $all, false);
        self::$syncing_wc = false;
    }

    /**
     * Sync initial WooCommerce Payments option addition.
     *
     * @param string $option Option name.
     * @param mixed  $value  Option value.
     */
    public function sync_from_wc_option_added(string $option, $value): void {
        $this->sync_from_wc_option(array(), $value);
    }

    /**
     * Default structure for each environment block (sandbox or production).
     */
    public static function get_env_defaults(string $env): array {
        $is_sandbox = ('sandbox' === $env);
        return array(
            'merchant_id'           => '',
            'terminal_id'           => 'Terminal1',
            'store_label'           => 'Store1',
            'acquirer_id'           => '',
            'mcc'                   => '',
            'merchant_name'         => '',
            'merchant_country'      => 'NP',
            'merchant_city'         => '',
            'merchant_postal_code'  => '44600',
            'point_of_init'         => 12,
            'api_base_url'          => $is_sandbox ? 'https://devopennpi.connectips.com' : '',
            'generate_path'         => '/qr/generateQR',
            'report_path'           => '/nQR/v1/merchanttxnreport',
            'basic_auth_username'   => '',
            'basic_auth_password'   => '',
            'api_key'               => '',
            'api_key_header'        => 'X-API-KEY',
            'token_user_id'         => '',
            'rsa_private_key'       => '',
            'ws_url'                => $is_sandbox ? 'wss://devws.nepalpay.com.np' : '',
            'ws_connect_path'       => '/nqrws',
            'ws_username'               => '',
            'ws_api_token'              => '',
            'ws_public_key'             => '',
            'confirm_callback_user'     => '',
            'confirm_callback_password' => '',
            'confirm_public_key'        => '',
        );
    }

    /**
     * Normalize bundled logo URL with plugin version query param for cache busting.
     */
    public static function normalize_logo_url(string $url): string {
        $url = trim($url);
        if ('' === $url) {
            $url = NEPALPAY_QR_PLUGIN_URL . 'assets/images/nepalpay-logo.svg';
        }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if ('' !== $path && 1 === preg_match('#/assets/images/nepalpay-logo\.svg$#', $path)) {
            if (function_exists('remove_query_arg') && function_exists('add_query_arg')) {
                $url = (string) add_query_arg(array('ver' => NEPALPAY_QR_VERSION), (string) remove_query_arg('ver', $url));
            }
        }
        return $url;
    }

    /**
     * Full default plugin settings.
     */
    public static function get_defaults(): array {
        return array(
            'enabled'               => false,
            'sandbox'               => true,
            'watch_mode'            => 'server_sse', // server_sse | poll_only
            'checkout_display_mode' => 'dedicated_page', // dedicated_page | smart_auto | popup_always
            'ws_window_seconds'     => 180,
            'qr_ttl_seconds'        => 86400,
            'gateway_title'         => 'NEPALPAY QR',
            'gateway_description'   => 'Scan & pay using any NEPALPAY-enabled mobile banking or wallet app.',
            'logo_url'              => self::normalize_logo_url(NEPALPAY_QR_PLUGIN_URL . 'assets/images/nepalpay-logo.svg'),
            'sandbox_config'        => self::get_env_defaults('sandbox'),
            'production_config'     => self::get_env_defaults('production'),
        );
    }

    /**
     * Retrieve raw settings merged with defaults.
     */
    public static function get_raw_settings(): array {
        $saved    = get_option(self::OPTION_NAME, array());
        $defaults = self::get_defaults();

        if (! is_array($saved)) {
            $saved = array();
        }

        $merged = array_merge($defaults, $saved);
        $merged['logo_url']          = self::normalize_logo_url((string) ($merged['logo_url'] ?? ''));
        $merged['sandbox_config']    = array_merge($defaults['sandbox_config'], $saved['sandbox_config'] ?? array());
        $merged['production_config'] = array_merge($defaults['production_config'], $saved['production_config'] ?? array());

        return $merged;
    }

    /**
     * Retrieve the active environment configuration with decrypted secrets.
     */
    public static function get_active_config(?string $force_env = null): array {
        $all = self::get_raw_settings();
        $env = $force_env ?? (! empty($all['sandbox']) ? 'sandbox' : 'production');
        $key = ('sandbox' === $env) ? 'sandbox_config' : 'production_config';
        $cfg = $all[$key];

        $salt_failed = false;
        foreach (self::SECRET_FIELDS as $secret_field) {
            if (! empty($cfg[$secret_field])) {
                try {
                    $cfg[$secret_field] = Nepalpay_QR_Crypto::decrypt_secret((string) $cfg[$secret_field]);
                } catch (RuntimeException $e) {
                    $cfg[$secret_field] = '';
                    $salt_failed        = true;
                }
            } else {
                $cfg[$secret_field] = '';
            }
        }

        $cfg['env']               = $env;
        $cfg['enabled']           = ! $salt_failed && ! empty($all['enabled']);
        $cfg['sandbox']           = ('sandbox' === $env);
        $raw_watch_mode               = (string) ($all['watch_mode'] ?? 'server_sse');
        $cfg['watch_mode']            = in_array($raw_watch_mode, array('server_sse', 'poll_only'), true) ? $raw_watch_mode : 'server_sse';
        $raw_display_mode             = (string) ($all['checkout_display_mode'] ?? 'dedicated_page');
        $cfg['checkout_display_mode'] = in_array($raw_display_mode, array('dedicated_page', 'smart_auto', 'popup_always'), true) ? $raw_display_mode : 'dedicated_page';
        $cfg['ws_window_seconds']     = max(60, min(300, (int) ($all['ws_window_seconds'] ?? 180)));
        $cfg['qr_ttl_seconds']    = max(300, (int) ($all['qr_ttl_seconds'] ?? 86400));
        $defaults                 = self::get_defaults();
        $cfg['logo_url']          = self::normalize_logo_url(! empty($all['logo_url']) ? (string) $all['logo_url'] : (string) $defaults['logo_url']);

        // Binding rule: same Terminal ID for generateQR terminalLabel & WS merchant_id.
        $cfg['terminal_id'] = '' !== trim((string) $cfg['terminal_id']) ? trim((string) $cfg['terminal_id']) : 'Terminal1';
        $cfg['store_label'] = '' !== trim((string) $cfg['store_label']) ? trim((string) $cfg['store_label']) : 'Store1';

        if ('' === trim((string) $cfg['token_user_id'])) {
            $cfg['token_user_id'] = (string) $cfg['basic_auth_username'];
        }

        return $cfg;
    }

    /**
     * Verify whether the active environment config is enabled and has all required credentials.
     */
    public static function is_config_ready(?array $cfg = null): bool {
        $cfg = $cfg ?? self::get_active_config();
        if (empty($cfg['enabled'])) {
            return false;
        }
        $required = array(
            'api_base_url',
            'acquirer_id',
            'merchant_id',
            'mcc',
            'basic_auth_username',
            'basic_auth_password',
            'rsa_private_key',
        );
        foreach ($required as $key) {
            if ('' === trim((string) ($cfg[$key] ?? ''))) {
                return false;
            }
        }
        if (empty($cfg['sandbox'])) {
            $prod_api = strtolower(trim((string) ($cfg['api_base_url'] ?? '')));
            $prod_ws  = strtolower(trim((string) ($cfg['ws_url'] ?? '')));
            if (0 !== strpos($prod_api, 'https://') || false !== strpos($prod_api, 'devopennpi') || false !== strpos($prod_api, 'devws.')) {
                return false;
            }
            if ('' !== $prod_ws && (0 !== strpos($prod_ws, 'wss://') || false !== strpos($prod_ws, 'devws.nepalpay.com.np') || false !== strpos($prod_ws, 'devopennpi'))) {
                return false;
            }
        }
        return true;
    }

    /**
     * Register WordPress admin menu pages.
     */
    public function register_admin_menus(): void {
        add_menu_page(
            __('NEPALPAY QR', 'nepalpay-qr-gateway'),
            __('NEPALPAY QR', 'nepalpay-qr-gateway'),
            'manage_options',
            'nepalpay-qr-settings',
            array($this, 'render_settings_page'),
            'dashicons-money-alt',
            56
        );

        add_submenu_page(
            'nepalpay-qr-settings',
            __('Gateway Settings', 'nepalpay-qr-gateway'),
            __('Gateway Settings', 'nepalpay-qr-gateway'),
            'manage_options',
            'nepalpay-qr-settings',
            array($this, 'render_settings_page')
        );

        add_submenu_page(
            'nepalpay-qr-settings',
            __('Transactions', 'nepalpay-qr-gateway'),
            __('Transactions', 'nepalpay-qr-gateway'),
            'manage_options',
            'nepalpay-qr-transactions',
            array($this, 'render_transactions_page')
        );
    }

    /**
     * Handle settings save and UAT diagnostic test actions.
     */
    public function handle_admin_actions(): void {
        if (! is_admin() || ! current_user_can('manage_options')) {
            return;
        }

        if (isset($_POST['nepalpay_qr_save_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nepalpay_qr_save_nonce'])), 'nepalpay_qr_save_settings')) {
            $this->process_save_settings();
        }

        if (isset($_POST['nepalpay_qr_clear_errors_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nepalpay_qr_clear_errors_nonce'])), 'nepalpay_qr_clear_errors')) {
            delete_option(Nepalpay_QR_API_Client::RECENT_ERRORS_OPTION);
            delete_option('nepalpay_qr_last_error');
        } elseif (isset($_POST['nepalpay_qr_smoke_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nepalpay_qr_smoke_nonce'])), 'nepalpay_qr_live_smoke_test')) {
            $this->process_live_smoke_test();
        }
    }

    /**
     * Execute an admin-only live NPR 5.00 generateQR diagnostic test and save redacted outcome for display.
     */
    private function process_live_smoke_test(): void {
        $cfg = self::get_active_config();
        $res = Nepalpay_QR_API_Client::generate_qr(
            array(
                'order_id'    => 0,
                'bill_number' => Nepalpay_QR_Transactions::generate_shortcode_bill_number('DIAG'),
                'amount'      => '5.00',
                'purpose'     => 'Admin diagnostic test',
            ),
            $cfg
        );

        if (is_wp_error($res)) {
            set_transient(
                'nepalpay_qr_smoke_result_' . get_current_user_id(),
                array(
                    'ok'      => false,
                    'message' => $res->get_error_message(),
                ),
                120
            );
            return;
        }

        set_transient(
            'nepalpay_qr_smoke_result_' . get_current_user_id(),
            array(
                'ok'                  => true,
                'bill_number'         => $res['bill_number'],
                'validation_trace_id' => $res['validation_trace_id'],
                'has_qr_image'        => '' !== $res['qr_image'],
                'has_qr_string'       => '' !== $res['qr_string'],
            ),
            120
        );
    }

    /**
     * Sanitize, validate, encrypt secrets, and save settings.
     */
    private function process_save_settings(): void {
        $existing = self::get_raw_settings();
        $errors   = array();

        $watch_mode = isset($_POST['watch_mode']) ? sanitize_key(wp_unslash($_POST['watch_mode'])) : 'server_sse';
        if (! in_array($watch_mode, array('server_sse', 'poll_only'), true)) {
            $watch_mode = 'server_sse';
        }

        $display_mode = isset($_POST['checkout_display_mode']) ? sanitize_key(wp_unslash($_POST['checkout_display_mode'])) : 'dedicated_page';
        if (! in_array($display_mode, array('dedicated_page', 'smart_auto', 'popup_always'), true)) {
            $display_mode = 'dedicated_page';
        }

        $updated = array(
            'enabled'               => ! empty($_POST['enabled']),
            'sandbox'               => ! empty($_POST['sandbox']),
            'watch_mode'            => $watch_mode,
            'checkout_display_mode' => $display_mode,
            'ws_window_seconds'     => isset($_POST['ws_window_seconds']) ? max(60, min(300, absint($_POST['ws_window_seconds']))) : 180,
            'qr_ttl_seconds'      => isset($_POST['qr_ttl_seconds']) ? max(300, absint($_POST['qr_ttl_seconds'])) : 86400,
            'gateway_title'       => isset($_POST['gateway_title']) ? sanitize_text_field(wp_unslash($_POST['gateway_title'])) : 'NEPALPAY QR',
            'gateway_description' => isset($_POST['gateway_description']) ? sanitize_textarea_field(wp_unslash($_POST['gateway_description'])) : '',
            'logo_url'            => isset($_POST['logo_url']) ? esc_url_raw(wp_unslash($_POST['logo_url'])) : $existing['logo_url'],
            'sandbox_config'      => $this->sanitize_env_post('sandbox', $existing['sandbox_config'], $errors),
            'production_config'   => $this->sanitize_env_post('production', $existing['production_config'], $errors),
        );

        if (! $updated['sandbox']) {
            $prod     = $updated['production_config'];
            $prod_api = strtolower((string) ($prod['api_base_url'] ?? ''));
            $prod_ws  = strtolower((string) ($prod['ws_url'] ?? ''));

            if ('' !== $prod_api && (false !== strpos($prod_api, 'devopennpi') || false !== strpos($prod_api, 'devws.'))) {
                $errors[] = __('Production API Base URL must not point to UAT/dev hosts (Mistake M9).', 'nepalpay-qr-gateway');
            }
            if ('' !== $prod_ws && (false !== strpos($prod_ws, 'devws.nepalpay.com.np') || false !== strpos($prod_ws, 'devopennpi'))) {
                $errors[] = __('Production WebSocket URL must not point to UAT/dev hosts (Mistake M9).', 'nepalpay-qr-gateway');
            }

            if ($updated['enabled']) {
                $prod_required = array(
                    'merchant_id'         => __('Production Merchant ID', 'nepalpay-qr-gateway'),
                    'acquirer_id'         => __('Production Acquirer ID', 'nepalpay-qr-gateway'),
                    'mcc'                 => __('Production MCC', 'nepalpay-qr-gateway'),
                    'api_base_url'        => __('Production API Base URL', 'nepalpay-qr-gateway'),
                    'basic_auth_username' => __('Production Basic Auth Username', 'nepalpay-qr-gateway'),
                    'basic_auth_password' => __('Production Basic Auth Password', 'nepalpay-qr-gateway'),
                    'rsa_private_key'     => __('Production RSA Private Key (PEM)', 'nepalpay-qr-gateway'),
                );
                foreach ($prod_required as $req_key => $req_label) {
                    if ('' === trim((string) ($prod[$req_key] ?? ''))) {
                        $errors[] = sprintf(
                            /* translators: %s: missing production field label */
                            __('Cannot enable live Production mode while "%s" is empty.', 'nepalpay-qr-gateway'),
                            $req_label
                        );
                    }
                }
            }
        }

        if (! empty($errors)) {
            set_transient('nepalpay_qr_admin_errors_' . get_current_user_id(), $errors, 60);
        } else {
            self::$syncing_wc = true;
            update_option(self::OPTION_NAME, $updated, false);
            $wc_opts = get_option('woocommerce_nepalpay_qr_settings', array());
            if (! is_array($wc_opts)) {
                $wc_opts = array();
            }
            $wc_opts['enabled']     = $updated['enabled'] ? 'yes' : 'no';
            $wc_opts['title']       = $updated['gateway_title'];
            $wc_opts['description'] = $updated['gateway_description'];
            update_option('woocommerce_nepalpay_qr_settings', $wc_opts, false);
            self::$syncing_wc = false;
            set_transient('nepalpay_qr_admin_saved_' . get_current_user_id(), 1, 60);
        }
    }

    /**
     * Sanitize and encrypt one environment block (sandbox or production).
     */
    private function sanitize_env_post(string $env, array $existing_env, array &$errors): array {
        $posted = isset($_POST[$env . '_config']) && is_array($_POST[$env . '_config'])
            ? wp_unslash($_POST[$env . '_config']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            : array();

        $out = self::get_env_defaults($env);

        $text_fields = array(
            'merchant_id',
            'terminal_id',
            'store_label',
            'acquirer_id',
            'mcc',
            'merchant_name',
            'merchant_country',
            'merchant_city',
            'merchant_postal_code',
            'purpose_of_txn',
            'generate_path',
            'report_path',
            'basic_auth_username',
            'api_key_header',
            'token_user_id',
            'ws_connect_path',
            'ws_username',
            'confirm_callback_user',
        );

        foreach ($text_fields as $field) {
            if (isset($posted[$field])) {
                $out[$field] = sanitize_text_field((string) $posted[$field]);
            }
        }

        $raw_api_header = preg_replace('/[^A-Za-z0-9_-]/', '', trim((string) ($out['api_key_header'] ?? '')));
        $api_header     = is_string($raw_api_header) ? $raw_api_header : '';
        if (in_array(strtolower($api_header), array('', 'authorization', 'content-type', 'accept', 'host', 'content-length'), true)) {
            $api_header = 'X-API-KEY';
        }
        $out['api_key_header'] = $api_header;

        $out['point_of_init'] = isset($posted['point_of_init']) ? absint($posted['point_of_init']) : 12;
        if (0 === $out['point_of_init']) {
            $out['point_of_init'] = 12;
        }

        $out['api_base_url'] = isset($posted['api_base_url']) ? esc_url_raw(trim((string) $posted['api_base_url'])) : '';
        $out['ws_url']       = isset($posted['ws_url']) ? trim(sanitize_text_field((string) $posted['ws_url'])) : '';

        if ('' !== $out['api_base_url']) {
            $api_host       = strtolower((string) wp_parse_url($out['api_base_url'], PHP_URL_HOST));
            $is_local_api   = in_array($api_host, array('localhost', '127.0.0.1'), true);
            $is_https_api   = (0 === strpos(strtolower($out['api_base_url']), 'https://'));
            if ('production' === $env && ! $is_https_api) {
                $errors[] = __('Production API Base URL must use https://.', 'nepalpay-qr-gateway');
            } elseif ('sandbox' === $env && ! $is_https_api && ! ($is_local_api && 0 === strpos(strtolower($out['api_base_url']), 'http://'))) {
                $errors[] = __('Sandbox API Base URL must use https:// (http:// is allowed only for localhost/127.0.0.1).', 'nepalpay-qr-gateway');
            }
        }

        if ('' !== $out['ws_url']) {
            $ws_host     = strtolower((string) wp_parse_url($out['ws_url'], PHP_URL_HOST));
            $is_local_ws = in_array($ws_host, array('localhost', '127.0.0.1'), true);
            $is_wss      = (0 === strpos(strtolower($out['ws_url']), 'wss://'));
            if ('production' === $env && ! $is_wss) {
                $errors[] = __('Production WebSocket URL must use wss://.', 'nepalpay-qr-gateway');
            } elseif ('sandbox' === $env && ! $is_wss && ! ($is_local_ws && 0 === strpos(strtolower($out['ws_url']), 'ws://'))) {
                $errors[] = __('Sandbox WebSocket URL must use wss:// (ws:// is allowed only for localhost/127.0.0.1).', 'nepalpay-qr-gateway');
            }
        }

        if ('' === $out['terminal_id']) {
            $out['terminal_id'] = 'Terminal1';
        }
        if ('' === $out['store_label']) {
            $out['store_label'] = 'Store1';
        }
        if ('' === trim((string) ($out['merchant_postal_code'] ?? ''))) {
            $out['merchant_postal_code'] = '44600';
        }
        if ('' === trim((string) ($out['purpose_of_txn'] ?? ''))) {
            $out['purpose_of_txn'] = 'Bill payment';
        }

        // Public keys (not encrypted, but validated against key-swap Mistake M4).
        foreach (array('ws_public_key', 'confirm_public_key') as $pubkey_field) {
            $val = isset($posted[$pubkey_field]) ? trim((string) $posted[$pubkey_field]) : '';
            if ('' !== $val) {
                $valid = Nepalpay_QR_Crypto::validate_public_key_pem($val);
                if (is_wp_error($valid)) {
                    $errors[] = ucfirst($env) . ': ' . $valid->get_error_message();
                } else {
                    $out[$pubkey_field] = Nepalpay_QR_Crypto::normalize_pem($val, 'public');
                }
            } else {
                $out[$pubkey_field] = '';
            }
        }

        // Encrypted secrets: blank input preserves existing encrypted secret.
        foreach (self::SECRET_FIELDS as $secret_field) {
            $clear_flag = ! empty($posted['clear_' . $secret_field]);
            if ($clear_flag) {
                $out[$secret_field] = '';
                continue;
            }

            $raw_secret = isset($posted[$secret_field]) ? trim((string) $posted[$secret_field]) : '';
            if ('' === $raw_secret) {
                $out[$secret_field] = $existing_env[$secret_field] ?? '';
                continue;
            }

            if ('rsa_private_key' === $secret_field) {
                $valid = Nepalpay_QR_Crypto::validate_private_key_pem($raw_secret);
                if (is_wp_error($valid)) {
                    $errors[] = ucfirst($env) . ': ' . $valid->get_error_message();
                    $out[$secret_field] = $existing_env[$secret_field] ?? '';
                    continue;
                }
                $raw_secret = Nepalpay_QR_Crypto::normalize_pem($raw_secret, 'private');
            }

            try {
                $out[$secret_field] = Nepalpay_QR_Crypto::encrypt_secret($raw_secret);
            } catch (RuntimeException $e) {
                $errors[]           = ucfirst($env) . ': ' . $e->getMessage();
                $out[$secret_field] = $existing_env[$secret_field] ?? '';
            }
        }

        return $out;
    }

    /**
     * Render the NEPALPAY QR Admin Settings page.
     */
    public function render_settings_page(): void {
        if (! current_user_can('manage_options')) {
            return;
        }

        $settings   = self::get_raw_settings();
        $user_id    = get_current_user_id();
        $errors     = get_transient('nepalpay_qr_admin_errors_' . $user_id);
        $saved_flag = get_transient('nepalpay_qr_admin_saved_' . $user_id);
        delete_transient('nepalpay_qr_admin_errors_' . $user_id);
        delete_transient('nepalpay_qr_admin_saved_' . $user_id);

        $active_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'sandbox'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (! in_array($active_tab, array('sandbox', 'production', 'diagnostics'), true)) {
            $active_tab = 'sandbox';
        }
        ?>
        <div class="wrap nepalpay-admin-wrap">
            <h1><?php esc_html_e('NEPALPAY Dynamic QR Gateway Settings', 'nepalpay-qr-gateway'); ?></h1>

            <?php if (! empty($errors) && is_array($errors)) : ?>
                <div class="notice notice-error">
                    <?php foreach ($errors as $err) : ?>
                        <p><?php echo esc_html($err); ?></p>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($saved_flag) : ?>
                <div class="notice notice-success is-dismissible">
                    <p><?php esc_html_e('NEPALPAY QR settings saved securely (secrets encrypted).', 'nepalpay-qr-gateway'); ?></p>
                </div>
            <?php endif; ?>

            <div class="notice notice-info">
                <p>
                    <strong><?php esc_html_e('Critical NCHL Rules:', 'nepalpay-qr-gateway'); ?></strong>
                    <?php esc_html_e('1) Terminal ID must match WebSocket merchant_id (defaults: Store1 / Terminal1). 2) Never mix UAT and Production secrets. 3) Never paste the WS public key into the RSA private key field or vice versa.', 'nepalpay-qr-gateway'); ?>
                </p>
            </div>

            <nav class="nav-tab-wrapper">
                <a href="<?php echo esc_url(admin_url('admin.php?page=nepalpay-qr-settings&tab=sandbox')); ?>" data-nepalpay-env-tab="sandbox" class="nav-tab <?php echo 'sandbox' === $active_tab ? 'nav-tab-active' : ''; ?>">
                    <?php esc_html_e('General & Sandbox (UAT)', 'nepalpay-qr-gateway'); ?>
                </a>
                <a href="<?php echo esc_url(admin_url('admin.php?page=nepalpay-qr-settings&tab=production')); ?>" data-nepalpay-env-tab="production" class="nav-tab <?php echo 'production' === $active_tab ? 'nav-tab-active' : ''; ?>">
                    <?php esc_html_e('Production Keys', 'nepalpay-qr-gateway'); ?>
                </a>
                <a href="<?php echo esc_url(admin_url('admin.php?page=nepalpay-qr-settings&tab=diagnostics')); ?>" class="nav-tab <?php echo 'diagnostics' === $active_tab ? 'nav-tab-active' : ''; ?>">
                    <?php esc_html_e('Pre-Flight Diagnostics & Callback URL', 'nepalpay-qr-gateway'); ?>
                </a>
            </nav>

            <?php if ('diagnostics' === $active_tab) : ?>
                <?php $this->render_diagnostics_tab(); ?>
            <?php else : ?>
                <form method="post" action="">
                    <?php wp_nonce_field('nepalpay_qr_save_settings', 'nepalpay_qr_save_nonce'); ?>

                    <h2><?php esc_html_e('Core Gateway Settings', 'nepalpay-qr-gateway'); ?></h2>
                    <table class="form-table">
                        <tr>
                            <th><?php esc_html_e('Enable NEPALPAY QR', 'nepalpay-qr-gateway'); ?></th>
                            <td><label><input type="checkbox" name="enabled" value="1" <?php checked(! empty($settings['enabled'])); ?> /> <?php esc_html_e('Enable dynamic NEPALPAY QR checkout', 'nepalpay-qr-gateway'); ?></label></td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Sandbox Mode (UAT)', 'nepalpay-qr-gateway'); ?></th>
                            <td><label><input type="checkbox" name="sandbox" value="1" <?php checked(! empty($settings['sandbox'])); ?> /> <?php esc_html_e('ON for UAT (turn OFF only after Production enrollment & keys are saved)', 'nepalpay-qr-gateway'); ?></label></td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Confirmation Watch Mode', 'nepalpay-qr-gateway'); ?></th>
                            <td>
                                <select name="watch_mode">
                                    <option value="server_sse" <?php selected($settings['watch_mode'], 'server_sse'); ?>><?php esc_html_e('Server SSE: Server-Side STOMP WebSocket Stream + Poll Fallback (Default — zero WS credentials sent to browser)', 'nepalpay-qr-gateway'); ?></option>
                                    <option value="poll_only" <?php selected($settings['watch_mode'], 'poll_only'); ?>><?php esc_html_e('Poll Only: Server-Side Check Status / Webhook Polling (Recommended for strict shared hosting)', 'nepalpay-qr-gateway'); ?></option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Checkout Display Mode', 'nepalpay-qr-gateway'); ?></th>
                            <td>
                                <select name="checkout_display_mode">
                                    <option value="dedicated_page" <?php selected($settings['checkout_display_mode'], 'dedicated_page'); ?>><?php esc_html_e('Dedicated Payment Page Always (Default — safest for mobile same-phone payments; survives app switching & tab reload)', 'nepalpay-qr-gateway'); ?></option>
                                    <option value="smart_auto" <?php selected($settings['checkout_display_mode'], 'smart_auto'); ?>><?php esc_html_e('Smart Auto (Popup Modal on Desktop, Dedicated Payment Page on Mobile)', 'nepalpay-qr-gateway'); ?></option>
                                    <option value="popup_always" <?php selected($settings['checkout_display_mode'], 'popup_always'); ?>><?php esc_html_e('Popup Modal Always (On-page checkout modal on Desktop & Mobile)', 'nepalpay-qr-gateway'); ?></option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Gateway Title', 'nepalpay-qr-gateway'); ?></th>
                            <td><input type="text" class="regular-text" name="gateway_title" value="<?php echo esc_attr($settings['gateway_title']); ?>" /></td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Checkout Description', 'nepalpay-qr-gateway'); ?></th>
                            <td><textarea class="large-text" rows="2" name="gateway_description"><?php echo esc_textarea($settings['gateway_description']); ?></textarea></td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('NEPALPAY Logo URL', 'nepalpay-qr-gateway'); ?></th>
                            <td>
                                <input type="url" class="regular-text" name="logo_url" value="<?php echo esc_attr($settings['logo_url']); ?>" />
                                <p class="description"><?php esc_html_e('Replace with the official NEPALPAY logo asset shared by NCHL.', 'nepalpay-qr-gateway'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('WebSocket Window / QR TTL (seconds)', 'nepalpay-qr-gateway'); ?></th>
                            <td>
                                <input type="number" name="ws_window_seconds" min="60" max="300" value="<?php echo esc_attr((string) $settings['ws_window_seconds']); ?>" />
                                <span>/</span>
                                <input type="number" name="qr_ttl_seconds" min="300" value="<?php echo esc_attr((string) $settings['qr_ttl_seconds']); ?>" />
                                <p class="description"><?php esc_html_e('NCHL guidance: WS ≈ 180s (3 minutes), QR ≈ 86400s (1 day).', 'nepalpay-qr-gateway'); ?></p>
                            </td>
                        </tr>
                    </table>

                    <?php
                    // Render both env blocks (one visible, one hidden inputs preserved if not edited) so switching tabs doesn't wipe the other env.
                    $this->render_env_fields('sandbox', $settings['sandbox_config'], 'sandbox' === $active_tab);
                    $this->render_env_fields('production', $settings['production_config'], 'production' === $active_tab);
                    ?>

                    <?php submit_button(__('Save NEPALPAY Settings', 'nepalpay-qr-gateway')); ?>
                </form>
                <script>
                (function () {
                    var tabs = document.querySelectorAll('.nav-tab-wrapper a[data-nepalpay-env-tab]');
                    tabs.forEach(function (tab) {
                        tab.addEventListener('click', function (e) {
                            var target = tab.getAttribute('data-nepalpay-env-tab');
                            var pSandbox = document.getElementById('nepalpay-env-panel-sandbox');
                            var pProd = document.getElementById('nepalpay-env-panel-production');
                            if (!pSandbox || !pProd) return;
                            e.preventDefault();
                            pSandbox.style.display = (target === 'sandbox') ? '' : 'none';
                            pProd.style.display = (target === 'production') ? '' : 'none';
                            tabs.forEach(function (t) { t.classList.remove('nav-tab-active'); });
                            tab.classList.add('nav-tab-active');
                        });
                    });
                })();
                </script>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render credential fields for either sandbox or production environment.
     */
    private function render_env_fields(string $env, array $cfg, bool $visible): void {
        $prefix       = $env . '_config';
        $style        = $visible ? '' : 'display:none;';
        $api_url_desc = ('production' === $env)
            ? __('Production API base URL from your bank/NCHL packet (must start with https://)', 'nepalpay-qr-gateway')
            : __('e.g. https://devopennpi.connectips.com (must resolve from server)', 'nepalpay-qr-gateway');
        $ws_url_desc  = ('production' === $env)
            ? __('Production WebSocket URL from your bank/NCHL packet (must start with wss://)', 'nepalpay-qr-gateway')
            : __('e.g. wss://devws.nepalpay.com.np', 'nepalpay-qr-gateway');
        ?>
        <div id="<?php echo esc_attr('nepalpay-env-panel-' . $env); ?>" style="<?php echo esc_attr($style); ?>">
            <h2><?php echo esc_html(ucfirst($env) . ' — Merchant / generateQR Block'); ?></h2>
            <table class="form-table">
                <?php
                $this->text_row($prefix, 'merchant_id', __('Merchant ID / Code', 'nepalpay-qr-gateway'), $cfg['merchant_id']);
                $this->text_row($prefix, 'terminal_id', __('Terminal ID (terminalLabel = WS merchant_id)', 'nepalpay-qr-gateway'), $cfg['terminal_id'], __('Default: Terminal1 (unless portal-registered custom exists)', 'nepalpay-qr-gateway'));
                $this->text_row($prefix, 'store_label', __('Store Label (storeLabel)', 'nepalpay-qr-gateway'), $cfg['store_label'], __('Default: Store1', 'nepalpay-qr-gateway'));
                $this->text_row($prefix, 'acquirer_id', __('Acquirer ID', 'nepalpay-qr-gateway'), $cfg['acquirer_id']);
                $this->text_row($prefix, 'mcc', __('MCC (merchantCategoryCode)', 'nepalpay-qr-gateway'), $cfg['mcc']);
                $this->text_row($prefix, 'merchant_name', __('Merchant Name', 'nepalpay-qr-gateway'), $cfg['merchant_name']);
                $this->text_row($prefix, 'merchant_country', __('Merchant Country (ISO2)', 'nepalpay-qr-gateway'), $cfg['merchant_country'] ?: 'NP', __('2-letter ISO country code (default: NP)', 'nepalpay-qr-gateway'));
                $this->text_row($prefix, 'merchant_city', __('Merchant City', 'nepalpay-qr-gateway'), $cfg['merchant_city']);
                $this->text_row($prefix, 'merchant_postal_code', __('Merchant Postal Code', 'nepalpay-qr-gateway'), $cfg['merchant_postal_code'] ?: '44600', __('Required by NCHL /qr/generateQR (default: 44600)', 'nepalpay-qr-gateway'));
                $this->text_row($prefix, 'purpose_of_txn', __('Purpose of Transaction', 'nepalpay-qr-gateway'), (string) ($cfg['purpose_of_txn'] ?? 'Bill payment'), __('Default: Bill payment', 'nepalpay-qr-gateway'));
                $this->text_row($prefix, 'point_of_init', __('pointOfInitialization', 'nepalpay-qr-gateway'), (string) $cfg['point_of_init'], __('Number 12 for dynamic QR', 'nepalpay-qr-gateway'));
                $this->text_row($prefix, 'api_base_url', __('API Base URL', 'nepalpay-qr-gateway'), $cfg['api_base_url'], $api_url_desc);
                $this->text_row($prefix, 'generate_path', __('Generate Path', 'nepalpay-qr-gateway'), $cfg['generate_path'], __('Usually /qr/generateQR', 'nepalpay-qr-gateway'));
                $this->text_row($prefix, 'report_path', __('Check Status / Report Path', 'nepalpay-qr-gateway'), $cfg['report_path'], __('Usually /nQR/v1/merchanttxnreport', 'nepalpay-qr-gateway'));
                $this->text_row($prefix, 'basic_auth_username', __('Basic Auth Username', 'nepalpay-qr-gateway'), $cfg['basic_auth_username']);
                $this->secret_row($prefix, 'basic_auth_password', __('Basic Auth Password', 'nepalpay-qr-gateway'), ! empty($cfg['basic_auth_password']));
                $this->secret_row($prefix, 'api_key', __('API Key (optional)', 'nepalpay-qr-gateway'), ! empty($cfg['api_key']));
                $this->text_row($prefix, 'api_key_header', __('API Key Header Name', 'nepalpay-qr-gateway'), $cfg['api_key_header'], __('Header sent if API Key is configured (default X-API-KEY)', 'nepalpay-qr-gateway'));
                $this->text_row($prefix, 'token_user_id', __('Token userId', 'nepalpay-qr-gateway'), $cfg['token_user_id'], __('Exact NPI userId from bank (e.g. NAME@999) if different from Basic Auth username', 'nepalpay-qr-gateway'));
                $this->secret_textarea_row($prefix, 'rsa_private_key', __('RSA Private Key (PEM from NPI.pfx)', 'nepalpay-qr-gateway'), ! empty($cfg['rsa_private_key']), __('Extract offline from NPI.pfx. NEVER paste WS public key here.', 'nepalpay-qr-gateway'));
                ?>
            </table>

            <h2><?php echo esc_html(ucfirst($env) . ' — WebSocket & Confirmation Block'); ?></h2>
            <table class="form-table">
                <?php
                $this->text_row($prefix, 'ws_url', __('WebSocket URL', 'nepalpay-qr-gateway'), $cfg['ws_url'], $ws_url_desc);
                $this->text_row($prefix, 'ws_connect_path', __('WebSocket Connect Path', 'nepalpay-qr-gateway'), $cfg['ws_connect_path'], __('Default /nqrws', 'nepalpay-qr-gateway'));
                $this->text_row($prefix, 'ws_username', __('WebSocket Username', 'nepalpay-qr-gateway'), $cfg['ws_username']);
                $this->secret_row($prefix, 'ws_api_token', __('WebSocket API Token (plaintext)', 'nepalpay-qr-gateway'), ! empty($cfg['ws_api_token']));
                $this->textarea_row($prefix, 'ws_public_key', __('WebSocket Public Key (PEM)', 'nepalpay-qr-gateway'), $cfg['ws_public_key'], __('Used to encrypt WS API Token (RSA/ECB/PKCS1Padding). Never paste private key here.', 'nepalpay-qr-gateway'));
                $this->text_row($prefix, 'confirm_callback_user', __('Callback Basic Auth Username (optional)', 'nepalpay-qr-gateway'), $cfg['confirm_callback_user'], __('Optional Basic Auth verification for incoming /nepalpay/confirm-payment callback', 'nepalpay-qr-gateway'));
                $this->secret_row($prefix, 'confirm_callback_password', __('Callback Basic Auth Password (optional)', 'nepalpay-qr-gateway'), ! empty($cfg['confirm_callback_password']));
                $this->textarea_row($prefix, 'confirm_public_key', __('NCHL Callback Public Key PEM (optional)', 'nepalpay-qr-gateway'), $cfg['confirm_public_key'], __('Used to verify signed incoming Payment Confirmation API callbacks', 'nepalpay-qr-gateway'));
                ?>
            </table>
        </div>
        <?php
    }

    private function text_row(string $prefix, string $key, string $label, string $value, string $desc = ''): void {
        ?>
        <tr>
            <th><label for="<?php echo esc_attr($prefix . '_' . $key); ?>"><?php echo esc_html($label); ?></label></th>
            <td>
                <input type="text" class="regular-text" id="<?php echo esc_attr($prefix . '_' . $key); ?>" name="<?php echo esc_attr($prefix . '[' . $key . ']'); ?>" value="<?php echo esc_attr($value); ?>" />
                <?php if ('' !== $desc) : ?>
                    <p class="description"><?php echo esc_html($desc); ?></p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    private function secret_row(string $prefix, string $key, string $label, bool $is_configured): void {
        ?>
        <tr>
            <th><label for="<?php echo esc_attr($prefix . '_' . $key); ?>"><?php echo esc_html($label); ?></label></th>
            <td>
                <input type="password" autocomplete="new-password" class="regular-text" id="<?php echo esc_attr($prefix . '_' . $key); ?>" name="<?php echo esc_attr($prefix . '[' . $key . ']'); ?>" value="" placeholder="<?php echo $is_configured ? esc_attr__('Configured — leave blank to keep', 'nepalpay-qr-gateway') : ''; ?>" />
                <?php if ($is_configured) : ?>
                    <label style="margin-left:8px;"><input type="checkbox" name="<?php echo esc_attr($prefix . '[clear_' . $key . ']'); ?>" value="1" /> <?php esc_html_e('Clear saved secret', 'nepalpay-qr-gateway'); ?></label>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    private function secret_textarea_row(string $prefix, string $key, string $label, bool $is_configured, string $desc = ''): void {
        ?>
        <tr>
            <th><label for="<?php echo esc_attr($prefix . '_' . $key); ?>"><?php echo esc_html($label); ?></label></th>
            <td>
                <textarea class="large-text code" rows="4" id="<?php echo esc_attr($prefix . '_' . $key); ?>" name="<?php echo esc_attr($prefix . '[' . $key . ']'); ?>" placeholder="<?php echo $is_configured ? esc_attr__('Configured (encrypted) — paste new PEM only to replace', 'nepalpay-qr-gateway') : '-----BEGIN PRIVATE KEY-----'; ?>"></textarea>
                <?php if ($is_configured) : ?>
                    <p><label><input type="checkbox" name="<?php echo esc_attr($prefix . '[clear_' . $key . ']'); ?>" value="1" /> <?php esc_html_e('Clear saved private key', 'nepalpay-qr-gateway'); ?></label></p>
                <?php endif; ?>
                <?php if ('' !== $desc) : ?>
                    <p class="description"><?php echo esc_html($desc); ?></p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    private function textarea_row(string $prefix, string $key, string $label, string $value, string $desc = ''): void {
        ?>
        <tr>
            <th><label for="<?php echo esc_attr($prefix . '_' . $key); ?>"><?php echo esc_html($label); ?></label></th>
            <td>
                <textarea class="large-text code" rows="4" id="<?php echo esc_attr($prefix . '_' . $key); ?>" name="<?php echo esc_attr($prefix . '[' . $key . ']'); ?>"><?php echo esc_textarea($value); ?></textarea>
                <?php if ('' !== $desc) : ?>
                    <p class="description"><?php echo esc_html($desc); ?></p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Render pre-flight diagnostics for UAT troubleshooting (E003, ENOTFOUND, key binding).
     */
    private function render_diagnostics_tab(): void {
        $cfg = self::get_active_config();

        $raw_user_id = (string) $cfg['token_user_id'];
        if (false !== strpos($raw_user_id, '@')) {
            $parts       = explode('@', $raw_user_id, 2);
            $masked_user = substr($parts[0], 0, 2) . '***@' . $parts[1];
        } elseif (strlen($raw_user_id) > 2) {
            $masked_user = substr($raw_user_id, 0, 2) . '***';
        } else {
            $masked_user = '***';
        }

        $sample_canonical = Nepalpay_QR_Crypto::build_generate_qr_canonical_string(array(
            'acquirerId'           => $cfg['acquirer_id'],
            'merchantId'           => $cfg['merchant_id'],
            'merchantCategoryCode' => $cfg['mcc'],
            'transactionCurrency'  => '524',
            'transactionAmount'    => '5.00',
            'billNumber'           => 'TEST12345',
            'userId'               => $cfg['token_user_id'],
        ));

        $display_canonical = Nepalpay_QR_Crypto::build_generate_qr_canonical_string(array(
            'acquirerId'           => $cfg['acquirer_id'],
            'merchantId'           => $cfg['merchant_id'],
            'merchantCategoryCode' => $cfg['mcc'],
            'transactionCurrency'  => '524',
            'transactionAmount'    => '5.00',
            'billNumber'           => 'TEST12345',
            'userId'               => $masked_user,
        ));

        $sign_check = '' !== $cfg['rsa_private_key']
            ? Nepalpay_QR_Crypto::sign_sha256_rsa($sample_canonical, $cfg['rsa_private_key'])
            : new WP_Error('missing', __('RSA Private Key not configured.', 'nepalpay-qr-gateway'));

        $ws_encrypt_check = ('' !== $cfg['ws_api_token'] && '' !== $cfg['ws_public_key'])
            ? Nepalpay_QR_Crypto::encrypt_ws_api_token($cfg['ws_api_token'], $cfg['ws_public_key'])
            : new WP_Error('missing', __('WS API Token or WS Public Key not configured.', 'nepalpay-qr-gateway'));

        $api_host   = wp_parse_url($cfg['api_base_url'], PHP_URL_HOST);
        $dns_ok     = $api_host ? (false !== filter_var($api_host, FILTER_VALIDATE_IP) || gethostbyname($api_host) !== $api_host) : false;
        $ws_host    = wp_parse_url($cfg['ws_url'], PHP_URL_HOST);
        $ws_dns_ok  = $ws_host ? (false !== filter_var($ws_host, FILTER_VALIDATE_IP) || gethostbyname($ws_host) !== $ws_host) : false;
        $smoke_res  = get_transient('nepalpay_qr_smoke_result_' . get_current_user_id());
        delete_transient('nepalpay_qr_smoke_result_' . get_current_user_id());
        $last_err   = get_option('nepalpay_qr_last_error', array());
        ?>
        <h2><?php esc_html_e('Active Environment Pre-Flight Check', 'nepalpay-qr-gateway'); ?></h2>
        <?php if (is_array($smoke_res) && ! empty($smoke_res)) : ?>
            <?php if (! empty($smoke_res['ok'])) : ?>
                <div class="notice notice-success">
                    <p>
                        <strong><?php esc_html_e('Live generateQR Test SUCCEEDED!', 'nepalpay-qr-gateway'); ?></strong>
                        <?php
                        echo esc_html(
                            sprintf(
                                'billNumber=%s | validationTraceId=%s | qrImage=%s | qrString=%s',
                                (string) ($smoke_res['bill_number'] ?? ''),
                                (string) ($smoke_res['validation_trace_id'] ?? ''),
                                ! empty($smoke_res['has_qr_image']) ? 'yes' : 'no',
                                ! empty($smoke_res['has_qr_string']) ? 'yes' : 'no'
                            )
                        );
                        ?>
                    </p>
                </div>
            <?php else : ?>
                <div class="notice notice-error">
                    <p><strong><?php esc_html_e('Live generateQR Test FAILED:', 'nepalpay-qr-gateway'); ?></strong> <code><?php echo esc_html((string) ($smoke_res['message'] ?? '')); ?></code></p>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <table class="widefat striped" style="max-width: 900px;">
            <tbody>
                <tr>
                    <td><strong><?php esc_html_e('Active Mode', 'nepalpay-qr-gateway'); ?></strong></td>
                    <td><?php echo esc_html(strtoupper($cfg['env'])); ?></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('Terminal Binding (generateQR terminalLabel = WS merchant_id)', 'nepalpay-qr-gateway'); ?></strong></td>
                    <td><code><?php echo esc_html($cfg['terminal_id']); ?></code> (Store: <code><?php echo esc_html($cfg['store_label']); ?></code>)</td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('API Host DNS Resolution', 'nepalpay-qr-gateway'); ?></strong></td>
                    <td><?php echo $dns_ok ? esc_html('OK (' . $api_host . ')') : esc_html('FAILED / UNRESOLVED (' . (string) $api_host . ')'); ?></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('WebSocket Host DNS Resolution', 'nepalpay-qr-gateway'); ?></strong></td>
                    <td><?php echo $ws_dns_ok ? esc_html('OK (' . $ws_host . ')') : esc_html('FAILED / UNRESOLVED (' . (string) $ws_host . ')'); ?></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('Sample Canonical Token String (commas, no spaces — userId masked)', 'nepalpay-qr-gateway'); ?></strong></td>
                    <td><code><?php echo esc_html($display_canonical); ?></code></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('RSA Private Key Sign Test (SHA256withRSA)', 'nepalpay-qr-gateway'); ?></strong></td>
                    <td><?php echo is_wp_error($sign_check) ? esc_html('FAIL: ' . $sign_check->get_error_message()) : esc_html('OK (signature len: ' . strlen($sign_check) . ')'); ?></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('WS Token Encryption Test (RSA/ECB/PKCS1Padding)', 'nepalpay-qr-gateway'); ?></strong></td>
                    <td><?php echo is_wp_error($ws_encrypt_check) ? esc_html('FAIL: ' . $ws_encrypt_check->get_error_message()) : esc_html('OK (ciphertext len: ' . strlen($ws_encrypt_check) . ')'); ?></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('Payment Confirmation Webhook URLs (for NCHL registration)', 'nepalpay-qr-gateway'); ?></strong></td>
                    <td>
                        <code><?php echo esc_html(home_url('/nepalpay/confirm-payment')); ?></code><br />
                        <code><?php echo esc_html(rest_url('nepalpay-qr/v1/confirm-payment')); ?></code>
                    </td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('Last Gateway Error (redacted)', 'nepalpay-qr-gateway'); ?></strong></td>
                    <td>
                        <?php if (is_array($last_err) && ! empty($last_err['message'])) : ?>
                            <code><?php echo esc_html('[' . (string) ($last_err['at'] ?? '') . '] ' . (string) $last_err['message']); ?></code>
                        <?php else : ?>
                            <?php esc_html_e('None recorded.', 'nepalpay-qr-gateway'); ?>
                        <?php endif; ?>
                    </td>
                </tr>
            </tbody>
        </table>
        <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=nepalpay-qr-settings&tab=diagnostics')); ?>" style="margin-top:16px;">
            <?php wp_nonce_field('nepalpay_qr_live_smoke_test', 'nepalpay_qr_smoke_nonce'); ?>
            <?php submit_button(__('Run Live generateQR Test (NPR 5.00)', 'nepalpay-qr-gateway'), 'primary', 'nepalpay_run_smoke', false); ?>
        </form>

        <h2 style="margin-top:28px;"><?php esc_html_e('Recent Gateway Error Log (Redacted)', 'nepalpay-qr-gateway'); ?></h2>
        <?php $recent_errors = get_option(Nepalpay_QR_API_Client::RECENT_ERRORS_OPTION, array()); ?>
        <?php if (! is_array($recent_errors) || empty($recent_errors)) : ?>
            <p><?php esc_html_e('No gateway errors recorded yet.', 'nepalpay-qr-gateway'); ?></p>
        <?php else : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=nepalpay-qr-settings&tab=diagnostics')); ?>" style="margin-bottom:10px;">
                <?php wp_nonce_field('nepalpay_qr_clear_errors', 'nepalpay_qr_clear_errors_nonce'); ?>
                <?php submit_button(__('Clear Error Log', 'nepalpay-qr-gateway'), 'secondary', 'submit', false); ?>
            </form>
            <table class="widefat striped" style="max-width: 1100px;">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Time (UTC)', 'nepalpay-qr-gateway'); ?></th>
                        <th><?php esc_html_e('Context', 'nepalpay-qr-gateway'); ?></th>
                        <th><?php esc_html_e('Error Message', 'nepalpay-qr-gateway'); ?></th>
                        <th><?php esc_html_e('Details (Redacted)', 'nepalpay-qr-gateway'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recent_errors as $err_row) : ?>
                        <tr>
                            <td><?php echo esc_html((string) ($err_row['at'] ?? '')); ?></td>
                            <td><code><?php echo esc_html((string) ($err_row['context'] ?? '')); ?></code></td>
                            <td><?php echo esc_html((string) ($err_row['message'] ?? '')); ?></td>
                            <td><code><?php echo esc_html((string) wp_json_encode($err_row['meta'] ?? array())); ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <?php
    }

    /**
     * Render admin transactions table view.
     */
    public function render_transactions_page(): void {
        if (! current_user_can('manage_options')) {
            return;
        }
        $rows = Nepalpay_QR_Transactions::get_recent(50);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('NEPALPAY QR Transactions', 'nepalpay-qr-gateway'); ?></h1>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php esc_html_e('ID', 'nepalpay-qr-gateway'); ?></th>
                        <th><?php esc_html_e('Order ID', 'nepalpay-qr-gateway'); ?></th>
                        <th><?php esc_html_e('Bill Number', 'nepalpay-qr-gateway'); ?></th>
                        <th><?php esc_html_e('validationTraceId', 'nepalpay-qr-gateway'); ?></th>
                        <th><?php esc_html_e('Amount (NPR)', 'nepalpay-qr-gateway'); ?></th>
                        <th><?php esc_html_e('Status', 'nepalpay-qr-gateway'); ?></th>
                        <th><?php esc_html_e('Debit / Credit', 'nepalpay-qr-gateway'); ?></th>
                        <th><?php esc_html_e('Env', 'nepalpay-qr-gateway'); ?></th>
                        <th><?php esc_html_e('Updated', 'nepalpay-qr-gateway'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)) : ?>
                        <tr><td colspan="9"><?php esc_html_e('No transactions recorded yet.', 'nepalpay-qr-gateway'); ?></td></tr>
                    <?php else : ?>
                        <?php foreach ($rows as $row) : ?>
                            <tr>
                                <td><?php echo esc_html((string) $row->id); ?></td>
                                <td><?php echo esc_html($row->order_id ? (string) $row->order_id : '—'); ?></td>
                                <td><code><?php echo esc_html($row->bill_number); ?></code></td>
                                <td><code><?php echo esc_html((string) $row->validation_trace_id); ?></code></td>
                                <td><?php echo esc_html($row->amount); ?></td>
                                <td><strong><?php echo esc_html(strtoupper($row->status)); ?></strong></td>
                                <td><?php echo esc_html(($row->debit_status ?: '—') . ' / ' . ($row->credit_status ?: '—')); ?></td>
                                <td><?php echo esc_html($row->environment); ?></td>
                                <td><?php echo esc_html($row->updated_at); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
}
