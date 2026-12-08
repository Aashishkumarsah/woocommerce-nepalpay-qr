<?php
/**
 * WordPress REST API & Payment Confirmation callback endpoints for NEPALPAY QR:
 * - POST /wp-json/nepalpay-qr/v1/initiate
 * - POST /wp-json/nepalpay-qr/v1/verify (Check Status fallback & server verification)
 * - GET  /wp-json/nepalpay-qr/v1/watch-sse (Optional server-side STOMP SSE stream with concurrency cap)
 * - POST /wp-json/nepalpay-qr/v1/confirm-payment + /nepalpay/confirm-payment rewrite alias
 */

defined('ABSPATH') || exit;

final class Nepalpay_QR_REST_Controller {

    public const NAMESPACE = 'nepalpay-qr/v1';

    /**
     * Singleton instance.
     *
     * @var Nepalpay_QR_REST_Controller|null
     */
    private static $instance = null;

    /**
     * Returns singleton instance.
     */
    public static function instance(): Nepalpay_QR_REST_Controller {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('rest_api_init', array($this, 'register_routes'));
        add_action('init', array($this, 'register_literal_confirm_route'));
        add_action('parse_request', array($this, 'maybe_handle_literal_confirm_route'), 1);
        add_action('template_redirect', array($this, 'maybe_handle_literal_confirm_route'));
    }

    /**
     * Register WordPress REST API routes.
     */
    public function register_routes(): void {
        register_rest_route(
            self::NAMESPACE,
            '/initiate',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_initiate'),
                'permission_callback' => '__return_true',
            )
        );

        register_rest_route(
            self::NAMESPACE,
            '/verify',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_verify'),
                'permission_callback' => '__return_true',
            )
        );

        register_rest_route(
            self::NAMESPACE,
            '/watch-sse',
            array(
                'methods'             => 'GET',
                'callback'            => array($this, 'handle_watch_sse'),
                'permission_callback' => '__return_true',
            )
        );

        register_rest_route(
            self::NAMESPACE,
            '/confirm-payment',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle_confirm_payment'),
                'permission_callback' => '__return_true',
            )
        );
    }

    /**
     * Add rewrite rule for literal /nepalpay/confirm-payment path (PDF Section C.5).
     */
    public function register_literal_confirm_route(): void {
        add_rewrite_rule('^nepalpay/confirm-payment/?$', 'index.php?nepalpay_confirm_payment=1', 'top');
        add_filter(
            'query_vars',
            static function (array $vars): array {
                $vars[] = 'nepalpay_confirm_payment';
                return $vars;
            }
        );
    }

    /**
     * Dispatch literal /nepalpay/confirm-payment POST requests to confirm-payment handler.
     * Supports both rewrite-rule dispatch and direct REQUEST_URI fallback before flush.
     *
     * @param mixed $wp Optional WP object passed by parse_request hook.
     */
    public function maybe_handle_literal_confirm_route($wp = null): void {
        $req_uri  = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $req_path = rtrim((string) wp_parse_url($req_uri, PHP_URL_PATH), '/');
        $exp_path = rtrim((string) wp_parse_url(home_url('/nepalpay/confirm-payment'), PHP_URL_PATH), '/');

        $is_match = ('1' === (string) get_query_var('nepalpay_confirm_payment'))
            || (is_object($wp) && isset($wp->query_vars['nepalpay_confirm_payment']) && '1' === (string) $wp->query_vars['nepalpay_confirm_payment'])
            || ('' !== $exp_path && $req_path === $exp_path);

        if (! $is_match) {
            return;
        }
        if ('POST' !== strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''))) {
            nocache_headers();
            status_header(405);
            exit;
        }

        $request = new WP_REST_Request('POST', '/' . self::NAMESPACE . '/confirm-payment');
        $raw     = (string) file_get_contents('php://input');
        $request->set_body($raw);
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body_params($decoded);
        } elseif (! empty($_POST)) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $request->set_body_params(wp_unslash($_POST)); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        }

        $response = $this->handle_confirm_payment($request);
        $data     = $response instanceof WP_REST_Response ? $response->get_data() : $response;
        $status   = $response instanceof WP_REST_Response ? $response->get_status() : 200;

        nocache_headers();
        status_header($status);
        header('Content-Type: application/json; charset=utf-8');
        echo wp_json_encode($data);
        exit;
    }

    /**
     * Extract JSON or form parameters safely across standard REST and custom WP_REST_Request dispatch.
     */
    public static function extract_request_params(WP_REST_Request $request): array {
        if (method_exists($request, 'get_json_params')) {
            $json = $request->get_json_params();
            if (is_array($json) && ! empty($json)) {
                return $json;
            }
        }
        if (method_exists($request, 'get_body')) {
            $raw = (string) $request->get_body();
            if ('' !== trim($raw)) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && ! empty($decoded)) {
                    return $decoded;
                }
            }
        }
        if (method_exists($request, 'get_params')) {
            $all = $request->get_params();
            if (is_array($all)) {
                return $all;
            }
        }
        return array();
    }

    /**
     * Safely read a scalar REST input parameter without PHP array-to-string notices.
     */
    private static function scalar_param(array $params, string $key): string {
        if (! array_key_exists($key, $params) || ! is_scalar($params[$key])) {
            return '';
        }
        return sanitize_text_field((string) $params[$key]);
    }

    /**
     * Build a non-cacheable REST JSON response.
     */
    private static function json_response(array $data, int $status = 200): WP_REST_Response {
        $resp = new WP_REST_Response($data, $status);
        if (method_exists($resp, 'header')) {
            $resp->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $resp->header('Pragma', 'no-cache');
        }
        return $resp;
    }

    /**
     * Derive HMAC secret for session tokens (fail closed if WordPress salts are missing).
     */
    private static function get_session_secret(): string {
        if (function_exists('wp_salt')) {
            $salt = (string) wp_salt('nonce');
            if ('' !== trim($salt) && false === stripos($salt, 'put your unique phrase here')) {
                return $salt;
            }
        } elseif (defined('AUTH_KEY')) {
            $auth = (string) AUTH_KEY;
            if ('' !== trim($auth) && false === stripos($auth, 'put your unique phrase here')) {
                return $auth;
            }
        }

        throw new RuntimeException('WordPress authentication salts must be configured before creating NEPALPAY session tokens.');
    }

    /**
     * Generate an expiring client HMAC authorization token ({exp}.{hmac}).
     */
    public static function create_session_token(string $scope, string $identifier, string $amount = '', int $ttl_seconds = 3600): string {
        $exp     = time() + max(60, $ttl_seconds);
        $secret  = self::get_session_secret();
        $payload = function_exists('wp_json_encode')
            ? (string) wp_json_encode(array($scope, $identifier, $amount, (string) $exp))
            : (string) json_encode(array($scope, $identifier, $amount, (string) $exp));
        $hmac    = hash_hmac('sha256', $payload, $secret);
        return "{$exp}.{$hmac}";
    }

    /**
     * Verify an expiring client HMAC session token.
     */
    public static function verify_session_token(string $token, string $scope, string $identifier, string $amount = ''): bool {
        if ('' === $token || false === strpos($token, '.')) {
            return false;
        }

        list($exp_str, $provided_hmac) = explode('.', $token, 2);
        if (! ctype_digit($exp_str) || (int) $exp_str < time()) {
            return false;
        }

        try {
            $secret = self::get_session_secret();
        } catch (RuntimeException $e) {
            return false;
        }

        $payload       = function_exists('wp_json_encode')
            ? (string) wp_json_encode(array($scope, $identifier, $amount, $exp_str))
            : (string) json_encode(array($scope, $identifier, $amount, $exp_str));
        $expected_hmac = hash_hmac('sha256', $payload, $secret);
        return hash_equals($expected_hmac, $provided_hmac);
    }

    /**
     * POST /initiate: Create or reuse active dynamic QR session.
     */
    public function handle_initiate(WP_REST_Request $request): WP_REST_Response {
        if (! $this->check_rate_limit('init_ip|' . $this->get_client_ip(), 60, 60)) {
            return self::json_response(array('error' => __('Too many payment initiation requests. Please wait a minute and try again.', 'nepalpay-qr-gateway')), 429);
        }

        $params     = self::extract_request_params($request);
        $order_id   = absint(self::scalar_param($params, 'order_id'));
        $order_key  = self::scalar_param($params, 'order_key');
        $regenerate = ! empty($params['regenerate']);

        if ($order_id > 0 && $regenerate && ! $this->check_rate_limit('regen_order|' . $order_id, 5, 600)) {
            return self::json_response(array('error' => __('QR regeneration limit reached for this order. Please click Check status or try again later.', 'nepalpay-qr-gateway')), 429);
        }

        $cfg = Nepalpay_QR_Settings::get_active_config();
        if (! $cfg['enabled']) {
            return self::json_response(array('error' => __('NEPALPAY QR gateway is disabled.', 'nepalpay-qr-gateway')), 400);
        }

        if ($order_id > 0) {
            $resolved = $this->resolve_wc_order_context($order_id, $order_key);
            if (is_wp_error($resolved)) {
                return self::json_response(array('error' => $resolved->get_error_message()), 403);
            }
            $amount      = $resolved['amount'];
            $bill_number = Nepalpay_QR_Transactions::generate_bill_number($order_id);
        } else {
            $raw_amount = $params['amount'] ?? 0;
            if (! Nepalpay_QR_Crypto::is_valid_npr_amount($raw_amount)) {
                return self::json_response(array('error' => __('Please enter a valid NPR amount.', 'nepalpay-qr-gateway')), 400);
            }
            $amount     = Nepalpay_QR_Crypto::format_npr_amount($raw_amount);
            $reference  = self::scalar_param($params, 'reference');
            $form_token = self::scalar_param($params, 'form_token');
            $is_fixed   = ! empty($params['fixed_amount']);

            if ($is_fixed && ! self::verify_session_token($form_token, 'shortcode_fixed', $reference, $amount)) {
                return self::json_response(array('error' => __('Invalid or expired payment form token.', 'nepalpay-qr-gateway')), 403);
            }
            if (! $is_fixed && ! self::verify_session_token($form_token, 'shortcode_open', $reference, '')) {
                return self::json_response(array('error' => __('Invalid or expired payment session.', 'nepalpay-qr-gateway')), 403);
            }

            $bill_number = Nepalpay_QR_Transactions::generate_shortcode_bill_number($reference);
        }

        $tx = (! $regenerate && $order_id > 0)
            ? Nepalpay_QR_Transactions::get_active_for_order($order_id, $amount, $cfg['env'])
            : null;

        if (! $tx) {
            if (! $this->check_rate_limit('init_gen_ip|' . $this->get_client_ip(), 20, 60)) {
                return self::json_response(array('error' => __('Too many QR generation attempts. Please wait a minute and try again.', 'nepalpay-qr-gateway')), 429);
            }
            $generated = Nepalpay_QR_API_Client::generate_qr(
                array(
                    'order_id'    => $order_id,
                    'bill_number' => $bill_number,
                    'amount'      => $amount,
                ),
                $cfg
            );

            if (is_wp_error($generated)) {
                $err_data = $generated->get_error_data();
                Nepalpay_QR_API_Client::log_error(
                    'generate_qr',
                    $generated->get_error_message(),
                    array(
                        'order_id'      => $order_id,
                        'bill_number'   => $bill_number,
                        'environment'   => $cfg['env'],
                        'http_status'   => is_array($err_data) ? ($err_data['http_status'] ?? null) : null,
                        'response_code' => is_array($err_data) ? ($err_data['response_code'] ?? '') : '',
                    )
                );
                return self::json_response(
                    array('error' => __('Unable to generate NEPALPAY QR right now. Please try again or contact support.', 'nepalpay-qr-gateway')),
                    502
                );
            }

            $insert_id = Nepalpay_QR_Transactions::create_pending(
                array(
                    'order_id'            => $order_id,
                    'bill_number'         => $generated['bill_number'],
                    'validation_trace_id' => $generated['validation_trace_id'],
                    'amount'              => $generated['amount'],
                    'qr_string'           => $generated['qr_string'],
                    'qr_image'            => $generated['qr_image'],
                    'environment'         => $generated['environment'],
                    'terminal_id'         => $generated['terminal_id'],
                    'ttl_seconds'         => $cfg['qr_ttl_seconds'],
                    'gateway_trace'       => array(
                        array(
                            'event'             => 'generateQR',
                            'validationTraceId' => $generated['validation_trace_id'],
                            'terminalLabel'     => $generated['terminal_id'],
                            'at'                => gmdate('c'),
                        ),
                    ),
                )
            );

            if (! $insert_id) {
                Nepalpay_QR_API_Client::log_error(
                    'db_insert_failed',
                    'Unable to insert newly generated NEPALPAY QR transaction.',
                    array(
                        'order_id'    => $order_id,
                        'bill_number' => $generated['bill_number'],
                    )
                );
                return self::json_response(array('error' => __('Unable to persist transaction.', 'nepalpay-qr-gateway')), 500);
            }

            $tx = Nepalpay_QR_Transactions::get_by_id((int) $insert_id);
        }

        if (! $tx) {
            return self::json_response(array('error' => __('Unable to persist transaction.', 'nepalpay-qr-gateway')), 500);
        }

        try {
            $payload = self::build_client_checkout_payload($tx, $cfg, $order_key);
        } catch (RuntimeException $e) {
            return self::json_response(array('error' => __('Server security configuration error.', 'nepalpay-qr-gateway')), 500);
        }

        return self::json_response($payload, 200);
    }

    /**
     * POST /verify: Server-side status verification & manual Check Status fallback.
     * Rate-limited and cooled down per bill_number to prevent outbound API flooding.
     */
    public function handle_verify(WP_REST_Request $request): WP_REST_Response {
        $params      = self::extract_request_params($request);
        $bill_number = self::scalar_param($params, 'bill_number');
        $tx_token    = self::scalar_param($params, 'tx_token');

        if (! $this->check_rate_limit('verify|' . $this->get_client_ip() . '|' . $bill_number, 30, 60)) {
            return self::json_response(array('error' => __('Too many status checks. Please wait briefly.', 'nepalpay-qr-gateway')), 429);
        }

        $tx = Nepalpay_QR_Transactions::get_by_bill_number($bill_number);
        if (! $tx) {
            return self::json_response(array('error' => __('Transaction not found.', 'nepalpay-qr-gateway')), 404);
        }

        if (! self::verify_session_token($tx_token, 'tx', $tx->bill_number, $tx->amount)) {
            return self::json_response(array('error' => __('Unauthorized or expired transaction token.', 'nepalpay-qr-gateway')), 403);
        }

        if ('completed' === $tx->status) {
            return self::json_response(self::format_status_response($tx), 200);
        }

        $active_cfg = Nepalpay_QR_Settings::get_active_config();
        if ($tx->environment !== $active_cfg['env']) {
            return self::json_response(array('error' => __('Transaction environment mismatch.', 'nepalpay-qr-gateway')), 403);
        }

        $siblings = ((int) $tx->order_id > 0)
            ? Nepalpay_QR_Transactions::get_recent_active_for_order((int) $tx->order_id, $active_cfg['env'], (string) $tx->amount, 5)
            : array();
        foreach ($siblings as $sib) {
            if ('completed' === $sib->status) {
                return self::json_response(self::format_status_response($sib), 200);
            }
        }

        // Enforce 3-second cooldown per bill_number before hitting NCHL outbound APIs.
        $cooldown_key = 'nepalpay_qr_vcd_' . md5($tx->bill_number);
        if (false !== get_transient($cooldown_key)) {
            return self::json_response(self::format_status_response($tx), 200);
        }
        set_transient($cooldown_key, 1, 3);

        $cfg = $active_cfg;

        // 1. Primary server-side check: NCHL REST Individual Transaction Report (/nQR/v1/merchanttxnreport).
        $report = ('failed' !== $tx->status && '' !== (string) $tx->validation_trace_id)
            ? Nepalpay_QR_API_Client::check_status_via_report((string) $tx->validation_trace_id, (string) $tx->amount, $cfg)
            : null;
        if (is_array($report) && 'completed' === ($report['state'] ?? '')) {
            $tx = Nepalpay_QR_Transactions::mark_completed(
                $tx->bill_number,
                (string) ($report['debit_status'] ?? '000'),
                (string) ($report['credit_status'] ?? ''),
                'merchanttxnreport',
                $report['raw'] ?? array()
            );
            return self::json_response(self::format_status_response($tx), 200);
        }

        // Multi-QR safety net: check up to 3 earlier active QRs for the same order before failing the latest QR,
        // so paying an earlier saved QR always wins even if a newer QR was later cancelled or failed.
        $checked_siblings = 0;
        foreach ($siblings as $sib) {
            if ($sib->bill_number === $tx->bill_number || '' === (string) $sib->validation_trace_id || $sib->validation_trace_id === $tx->validation_trace_id) {
                continue;
            }
            if ($checked_siblings >= 3) {
                break;
            }
            $checked_siblings++;
            $sib_report = Nepalpay_QR_API_Client::check_status_via_report((string) $sib->validation_trace_id, (string) $sib->amount, $cfg);
            if (! is_wp_error($sib_report) && 'completed' === ($sib_report['state'] ?? '')) {
                $completed_sib = Nepalpay_QR_Transactions::mark_completed(
                    $sib->bill_number,
                    (string) ($sib_report['debit_status'] ?? '000'),
                    (string) ($sib_report['credit_status'] ?? ''),
                    'merchanttxnreport_sibling',
                    $sib_report['raw'] ?? array()
                );
                return self::json_response(self::format_status_response($completed_sib), 200);
            }
        }

        if (is_array($report) && 'failed' === ($report['state'] ?? '')) {
            Nepalpay_QR_Transactions::mark_failed($tx->bill_number, 'merchanttxnreport_failed', $report['raw'] ?? array());
            $tx = Nepalpay_QR_Transactions::get_by_bill_number($bill_number);
            return self::json_response(self::format_status_response($tx), 200);
        }

        if ('failed' === $tx->status) {
            return self::json_response(self::format_status_response($tx), 200);
        }

        // 2. Fallback server-side short STOMP WebSocket query if report was unavailable or inconclusive.
        $ws_probe = Nepalpay_QR_STOMP_Client::watch_transaction((string) $tx->validation_trace_id, 4, null, $cfg);
        if (! is_wp_error($ws_probe)) {
            if ('completed' === ($ws_probe['state'] ?? '')) {
                $tx = Nepalpay_QR_Transactions::mark_completed(
                    $tx->bill_number,
                    (string) ($ws_probe['debit_status'] ?? '000'),
                    (string) ($ws_probe['credit_status'] ?? ''),
                    'server_stomp',
                    $ws_probe['raw'] ?? array()
                );
            } elseif ('failed' === ($ws_probe['state'] ?? '')) {
                Nepalpay_QR_Transactions::mark_failed($tx->bill_number, 'server_stomp_failed', $ws_probe['raw'] ?? array());
                $tx = Nepalpay_QR_Transactions::get_by_bill_number($bill_number);
            } elseif (in_array(strtoupper((string) ($ws_probe['status'] ?? '')), array('ENTR', 'PARSED'), true)) {
                Nepalpay_QR_Transactions::record_scan_activity($tx->bill_number, (string) $ws_probe['status'], $ws_probe['raw'] ?? array());
                $tx = Nepalpay_QR_Transactions::get_by_bill_number($bill_number);
            }
        }

        return self::json_response(self::format_status_response($tx), 200);
    }

    /**
     * Flush nested WordPress output buffers and prepare headers for live SSE streaming.
     */
    private function prepare_sse_headers(int $time_limit): void {
        if (function_exists('ini_set')) {
            @ini_set('zlib.output_compression', '0'); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
        }
        while (ob_get_level() > 0) {
            if (! @ob_end_clean()) {
                break;
            }
        }
        @set_time_limit($time_limit);
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');
        echo ': ' . str_repeat(' ', 2048) . "\n\n";
        flush();
    }

    /**
     * GET /watch-sse: Server-Side STOMP WebSocket stream over SSE with concurrency & per-tx locks.
     */
    public function handle_watch_sse(WP_REST_Request $request) {
        if (! $this->check_rate_limit('sse_ip|' . $this->get_client_ip(), 60, 60)) {
            return self::json_response(array('error' => __('Too many live stream requests. Please wait briefly.', 'nepalpay-qr-gateway')), 429);
        }

        $params      = self::extract_request_params($request);
        $bill_number = self::scalar_param($params, 'bill_number');
        $tx_token    = self::scalar_param($params, 'tx_token');

        $tx = Nepalpay_QR_Transactions::get_by_bill_number($bill_number);
        if (! $tx || ! self::verify_session_token($tx_token, 'tx', $tx->bill_number, $tx->amount)) {
            return self::json_response(array('error' => __('Unauthorized SSE stream.', 'nepalpay-qr-gateway')), 403);
        }

        $active_cfg = Nepalpay_QR_Settings::get_active_config();
        if ($tx->environment !== $active_cfg['env']) {
            return self::json_response(array('error' => __('Transaction environment mismatch.', 'nepalpay-qr-gateway')), 403);
        }

        // Release any active PHP session lock immediately so concurrent requests are not blocked for 3 minutes.
        if (function_exists('session_status') && PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        if ('completed' === $tx->status) {
            $this->prepare_sse_headers(30);
            echo 'data: ' . wp_json_encode(self::format_status_response($tx)) . "\n\n";
            flush();
            exit;
        }

        $tx_lock_key = 'nepalpay_qr_sse_tx_' . md5($tx->bill_number);
        $max_streams = max(1, (int) apply_filters('nepalpay_qr_max_sse_streams', 5));

        if (! $this->acquire_atomic_lock($tx_lock_key, 210)) {
            return self::json_response(
                array('error' => __('Live stream busy; falling back to polling.', 'nepalpay-qr-gateway')),
                503
            );
        }

        $slot_key = '';
        for ($i = 1; $i <= $max_streams; $i++) {
            $candidate = 'nepalpay_qr_sse_slot_' . $i;
            if ($this->acquire_atomic_lock($candidate, 210)) {
                $slot_key = $candidate;
                break;
            }
        }

        if ('' === $slot_key) {
            $this->release_atomic_lock($tx_lock_key);
            return self::json_response(
                array('error' => __('Live stream busy; falling back to polling.', 'nepalpay-qr-gateway')),
                503
            );
        }

        $released   = false;
        $release_fn = function () use (&$released, $tx_lock_key, $slot_key): void {
            if ($released) {
                return;
            }
            $released = true;
            $this->release_atomic_lock($tx_lock_key);
            $this->release_atomic_lock($slot_key);
        };

        register_shutdown_function($release_fn);

        $this->prepare_sse_headers(210);

        $cfg = $active_cfg;

        try {
            $ws_res = Nepalpay_QR_STOMP_Client::watch_transaction(
                (string) $tx->validation_trace_id,
                (int) $cfg['ws_window_seconds'],
                static function (array $rec) use ($tx): bool {
                    if ('completed' === $rec['state']) {
                        $updated = Nepalpay_QR_Transactions::mark_completed(
                            $tx->bill_number,
                            (string) ($rec['debit_status'] ?? '000'),
                            (string) ($rec['credit_status'] ?? ''),
                            'server_sse',
                            $rec['raw'] ?? array()
                        );
                        echo 'data: ' . wp_json_encode(self::format_status_response($updated)) . "\n\n";
                        @ob_flush();
                        flush();
                        return true;
                    }

                    if ('failed' === $rec['state']) {
                        Nepalpay_QR_Transactions::mark_failed($tx->bill_number, 'ws_failed', $rec['raw'] ?? array());
                        $updated = Nepalpay_QR_Transactions::get_by_bill_number($tx->bill_number);
                        echo 'data: ' . wp_json_encode(self::format_status_response($updated)) . "\n\n";
                        @ob_flush();
                        flush();
                        return true;
                    }

                    if (in_array(strtoupper((string) ($rec['status'] ?? '')), array('ENTR', 'PARSED'), true)) {
                        $before_tx   = Nepalpay_QR_Transactions::get_by_bill_number($tx->bill_number);
                        $prev_status = $before_tx ? (string) $before_tx->status : '';
                        Nepalpay_QR_Transactions::record_scan_activity($tx->bill_number, (string) $rec['status'], $rec['raw'] ?? array());
                        $updated = Nepalpay_QR_Transactions::get_by_bill_number($tx->bill_number);
                        if ($updated && (string) $updated->status !== $prev_status) {
                            echo 'data: ' . wp_json_encode(self::format_status_response($updated)) . "\n\n";
                            @ob_flush();
                            flush();
                        }
                    }

                    return connection_aborted() === 1;
                },
                $cfg
            );

            if (is_wp_error($ws_res)) {
                Nepalpay_QR_API_Client::log_error(
                    'watch_sse',
                    $ws_res->get_error_message(),
                    array(
                        'bill_number' => $tx->bill_number,
                        'environment' => $cfg['env'],
                    )
                );
                echo "event: fallback\ndata: {}\n\n";
            } else {
                echo "event: timeout\ndata: {}\n\n";
            }
            flush();
        } finally {
            $release_fn();
        }

        exit;
    }

    /**
     * POST /confirm-payment (and /nepalpay/confirm-payment):
     * Signed server-to-server Payment Confirmation callback from NCHL (Section C.5).
     */
    public function handle_confirm_payment(WP_REST_Request $request): WP_REST_Response {
        $client_ip   = $this->get_client_ip();
        $max_confirm = max(60, (int) apply_filters('nepalpay_qr_confirm_max_per_min', 600));
        if (! $this->check_rate_limit('confirm_ip|' . $client_ip, $max_confirm, 60)) {
            return self::json_response(
                array('responseCode' => 'E429', 'responseMessage' => 'Too many requests'),
                429
            );
        }
        if ($this->is_rate_limited('confirm_fail_ip|' . $client_ip, 15)) {
            return self::json_response(
                array('responseCode' => 'E429', 'responseMessage' => 'Too many invalid callback attempts'),
                429
            );
        }

        $cfg            = Nepalpay_QR_Settings::get_active_config();
        $expected_user  = trim((string) ($cfg['confirm_callback_user'] ?? ''));
        $expected_pass  = (string) ($cfg['confirm_callback_password'] ?? '');
        $has_pubkey     = '' !== trim((string) ($cfg['confirm_public_key'] ?? ''));
        $has_basic_auth = ('' !== $expected_user && '' !== $expected_pass);

        // Reject partial Basic Auth misconfiguration or completely unauthenticated callback setups before any DB lookup.
        if (('' !== $expected_user) xor ('' !== $expected_pass)) {
            return self::json_response(
                array('responseCode' => 'E403', 'responseMessage' => 'Incomplete callback Basic Auth configuration'),
                403
            );
        }
        if (! $has_pubkey && ! $has_basic_auth) {
            return self::json_response(
                array('responseCode' => 'E403', 'responseMessage' => 'Callback endpoint disabled'),
                403
            );
        }

        if ($has_basic_auth) {
            $creds = $this->extract_basic_auth_credentials();
            if (! hash_equals($expected_user, $creds['user']) || ! hash_equals($expected_pass, $creds['pass'])) {
                $this->record_rate_limit_hit('confirm_fail_ip|' . $client_ip, 60);
                return self::json_response(
                    array('responseCode' => 'E401', 'responseMessage' => 'Unauthorized'),
                    401
                );
            }
        }

        $params = self::extract_request_params($request);

        $trace_id         = self::scalar_param($params, 'validationTraceId') ?: self::scalar_param($params, 'validation_trace_id');
        $merchant_bill_no = self::scalar_param($params, 'merchantBillNo') ?: (self::scalar_param($params, 'mchantBillNo') ?: self::scalar_param($params, 'billNumber'));
        $payment_ref      = self::scalar_param($params, 'paymentRef');

        if ('' !== $trace_id) {
            $tx = Nepalpay_QR_Transactions::get_by_validation_trace_id($trace_id);
        } elseif ('' !== $merchant_bill_no) {
            $tx = Nepalpay_QR_Transactions::get_by_bill_number($merchant_bill_no);
        } elseif ('' !== $payment_ref) {
            $tx = Nepalpay_QR_Transactions::get_by_bill_number($payment_ref);
        } else {
            $tx = null;
        }

        if (! $tx) {
            $this->record_rate_limit_hit('confirm_fail_ip|' . $client_ip, 60);
            return self::json_response(
                array('responseCode' => 'E404', 'responseMessage' => 'Transaction not found'),
                404
            );
        }

        if ('' !== $trace_id && '' !== (string) $tx->validation_trace_id && ! hash_equals((string) $tx->validation_trace_id, $trace_id)) {
            $this->record_rate_limit_hit('confirm_fail_ip|' . $client_ip, 60);
            return self::json_response(
                array('responseCode' => 'E422', 'responseMessage' => 'validationTraceId mismatch'),
                422
            );
        }

        if ($tx->environment !== $cfg['env']) {
            $this->record_rate_limit_hit('confirm_fail_ip|' . $client_ip, 60);
            return self::json_response(
                array('responseCode' => 'E403', 'responseMessage' => 'Environment mismatch'),
                403
            );
        }

        $incoming_mid = self::scalar_param($params, 'merchantId') ?: self::scalar_param($params, 'merchant_id');
        if ('' !== $incoming_mid && ! hash_equals((string) $cfg['merchant_id'], $incoming_mid)) {
            $this->record_rate_limit_hit('confirm_fail_ip|' . $client_ip, 60);
            return self::json_response(
                array('responseCode' => 'E403', 'responseMessage' => 'Merchant ID mismatch'),
                403
            );
        }

        if ('' !== $merchant_bill_no && ! hash_equals((string) $tx->bill_number, $merchant_bill_no)) {
            $this->record_rate_limit_hit('confirm_fail_ip|' . $client_ip, 60);
            return self::json_response(
                array('responseCode' => 'E422', 'responseMessage' => 'merchantBillNo mismatch'),
                422
            );
        }

        $resp_bill_no = $tx->bill_number;
        $raw_cb_amt   = $params['txnAmount'] ?? ($params['transactionAmount'] ?? ($params['amount'] ?? null));
        if (null !== $raw_cb_amt && ! is_scalar($raw_cb_amt)) {
            $raw_cb_amt = 'INVALID_NON_SCALAR';
        }

        if ($has_pubkey) {
            if (! self::verify_confirm_payment_signature($params, $tx, $cfg)) {
                $this->record_rate_limit_hit('confirm_fail_ip|' . $client_ip, 60);
                Nepalpay_QR_API_Client::log_error('confirm_payment', 'Callback signature or merchant/bill verification failed.', array('bill_number' => $tx->bill_number));
                return self::json_response(
                    array('responseCode' => 'E403', 'responseMessage' => 'Signature verification failed'),
                    403
                );
            }

            if ('completed' === $tx->status) {
                return self::json_response(
                    self::build_confirm_payment_response('SUCCESS', 'Payment already confirmed', $resp_bill_no, $payment_ref, $cfg),
                    200
                );
            }

            if (null !== $raw_cb_amt && '' !== trim((string) $raw_cb_amt)) {
                if (Nepalpay_QR_Crypto::format_npr_amount($raw_cb_amt) !== $tx->amount) {
                    return self::json_response(
                        self::build_confirm_payment_response('FAILED', 'Amount mismatch', $resp_bill_no, $payment_ref, $cfg),
                        422
                    );
                }
            } else {
                // When callback payload omits amount, cross-check against NCHL Report API if configured.
                $report = Nepalpay_QR_API_Client::check_status_via_report((string) $tx->validation_trace_id, (string) $tx->amount, $cfg);
                if (! is_wp_error($report) && 'failed' === ($report['state'] ?? '')) {
                    return self::json_response(
                        self::build_confirm_payment_response('FAILED', 'Report verification mismatch', $resp_bill_no, $payment_ref, $cfg),
                        422
                    );
                }
                if (! is_wp_error($report) && 'completed' === ($report['state'] ?? '')) {
                    Nepalpay_QR_Transactions::mark_completed(
                        $tx->bill_number,
                        (string) ($report['debit_status'] ?? '000'),
                        (string) ($report['credit_status'] ?? '000'),
                        'confirm_payment_webhook',
                        $params
                    );
                    return self::json_response(
                        self::build_confirm_payment_response('SUCCESS', 'Payment confirmed', $resp_bill_no, $payment_ref, $cfg),
                        200
                    );
                }
            }

            $has_debit_field = array_key_exists('debitStatus', $params) || array_key_exists('debit_status', $params);
            $debit_status    = array_key_exists('debitStatus', $params)
                ? self::scalar_param($params, 'debitStatus')
                : self::scalar_param($params, 'debit_status');
            $raw_credit      = array_key_exists('creditStatus', $params)
                ? self::scalar_param($params, 'creditStatus')
                : self::scalar_param($params, 'credit_status');
            $credit_status   = '' !== $raw_credit ? $raw_credit : '000';
            $raw_cb_status   = array_key_exists('status', $params) ? self::scalar_param($params, 'status') : 'SUCCESS';
            $cb_status       = strtoupper(trim($raw_cb_status));
            $is_success      = $has_debit_field
                ? ('000' === $debit_status)
                : in_array($cb_status, array('SUCCESS', 'COMPLETED', '000'), true);

            if ($is_success) {
                Nepalpay_QR_Transactions::mark_completed(
                    $tx->bill_number,
                    '' !== $debit_status ? $debit_status : '000',
                    $credit_status,
                    'confirm_payment_webhook',
                    $params
                );
                return self::json_response(
                    self::build_confirm_payment_response('SUCCESS', 'Payment confirmed', $resp_bill_no, $payment_ref, $cfg),
                    200
                );
            }

            Nepalpay_QR_Transactions::mark_failed($tx->bill_number, 'confirm_payment_non_000', $params);
            return self::json_response(
                self::build_confirm_payment_response('FAILED', 'Payment not successful', $resp_bill_no, $payment_ref, $cfg),
                200
            );
        }

        // Basic-Auth-only mode (no confirm_public_key): derive state, debit_status, and credit_status strictly from NCHL Report API.
        if ('completed' === $tx->status) {
            return self::json_response(
                self::build_confirm_payment_response('SUCCESS', 'Payment already confirmed', $resp_bill_no, $payment_ref, $cfg),
                200
            );
        }

        if (null !== $raw_cb_amt && '' !== trim((string) $raw_cb_amt)) {
            if (Nepalpay_QR_Crypto::format_npr_amount($raw_cb_amt) !== $tx->amount) {
                return self::json_response(
                    self::build_confirm_payment_response('FAILED', 'Amount mismatch', $resp_bill_no, $payment_ref, $cfg),
                    422
                );
            }
        }

        $report = Nepalpay_QR_API_Client::check_status_via_report((string) $tx->validation_trace_id, (string) $tx->amount, $cfg);
        if (! is_wp_error($report) && 'completed' === ($report['state'] ?? '')) {
            Nepalpay_QR_Transactions::mark_completed(
                $tx->bill_number,
                (string) ($report['debit_status'] ?? '000'),
                (string) ($report['credit_status'] ?? '000'),
                'confirm_payment_webhook',
                $params
            );
            return self::json_response(
                self::build_confirm_payment_response('SUCCESS', 'Payment confirmed', $resp_bill_no, $payment_ref, $cfg),
                200
            );
        }

        if (! is_wp_error($report) && 'failed' === ($report['state'] ?? '')) {
            Nepalpay_QR_Transactions::mark_failed($tx->bill_number, 'confirm_payment_report_failed', $report['raw'] ?? array());
            return self::json_response(
                self::build_confirm_payment_response('FAILED', 'Payment not successful', $resp_bill_no, $payment_ref, $cfg),
                200
            );
        }

        return self::json_response(
            array('responseCode' => 'E403', 'responseMessage' => 'Server verification pending or unavailable'),
            403
        );
    }

    /**
     * Verify incoming /nepalpay/confirm-payment RSA signature strictly against local merchantId & tx bill_number.
     * Prevents cross-merchant NCHL callback replay attacks.
     */
    public static function verify_confirm_payment_signature(array $params, object $tx, array $cfg): bool {
        $pubkey    = trim((string) ($cfg['confirm_public_key'] ?? ''));
        $sig_token = trim((string) ($params['signature'] ?? ($params['token'] ?? '')));
        if ('' === $pubkey || '' === $sig_token) {
            return false;
        }

        $incoming_mid = trim(is_scalar($params['merchantId'] ?? null) ? (string) $params['merchantId'] : (is_scalar($params['merchant_id'] ?? null) ? (string) $params['merchant_id'] : ''));
        if ('' !== $incoming_mid && ! hash_equals((string) $cfg['merchant_id'], $incoming_mid)) {
            return false;
        }

        $raw_bill      = $params['merchantBillNo'] ?? ($params['mchantBillNo'] ?? ($params['billNumber'] ?? ''));
        $incoming_bill = trim(is_scalar($raw_bill) ? (string) $raw_bill : '');
        if ('' !== $incoming_bill && ! hash_equals((string) $tx->bill_number, $incoming_bill)) {
            return false;
        }

        $safe_scalar = static function ($val): string {
            return is_scalar($val) ? (string) $val : '';
        };

        $canonical_candidates = apply_filters(
            'nepalpay_qr_confirm_canonical_candidates',
            array(
                implode(',', array(
                    (string) $tx->bill_number,
                    (string) $cfg['merchant_id'],
                    $safe_scalar($params['merchantName'] ?? $cfg['merchant_name']),
                    $safe_scalar($params['paymentRef'] ?? ''),
                    $safe_scalar($params['channel'] ?? ''),
                    $safe_scalar($params['payerMobileNumber'] ?? ''),
                    $safe_scalar($params['sessionNo'] ?? ($params['sessionSrlNo'] ?? '')),
                )),
                implode(',', array(
                    (string) $cfg['merchant_id'],
                    (string) $tx->validation_trace_id,
                    (string) $tx->amount,
                )),
                implode(',', array(
                    (string) $tx->validation_trace_id,
                    (string) $tx->amount,
                    $safe_scalar($params['paymentRef'] ?? $tx->bill_number),
                )),
            ),
            $params,
            $tx,
            Nepalpay_QR_API_Client::strip_secrets_from_config($cfg)
        );

        foreach ($canonical_candidates as $cand) {
            if (Nepalpay_QR_Crypto::verify_sha256_rsa($cand, $sig_token, $pubkey)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build and sign the NCHL Payment Confirmation API response payload:
     * Token String = <txnDate>,<status>,<message>,<merchantBillNo>,<paymentRef>
     */
    public static function build_confirm_payment_response(
        string $status,
        string $message,
        string $merchant_bill_no,
        string $payment_ref,
        array $cfg
    ): array {
        $txn_date      = gmdate('Y-m-d H:i:s');
        $response_code = ('SUCCESS' === strtoupper($status)) ? '000' : 'E422';
        $canonical     = implode(',', array($txn_date, $status, $message, $merchant_bill_no, $payment_ref));
        $sig           = '';

        if (! empty($cfg['rsa_private_key'])) {
            $signed = Nepalpay_QR_Crypto::sign_sha256_rsa($canonical, (string) $cfg['rsa_private_key']);
            if (! is_wp_error($signed)) {
                $sig = $signed;
            }
        }

        return array(
            'txnDate'         => $txn_date,
            'status'          => $status,
            'message'         => $message,
            'merchantBillNo'  => $merchant_bill_no,
            'mchantBillNo'    => $merchant_bill_no,
            'paymentRef'      => $payment_ref,
            'responseCode'    => $response_code,
            'responseMessage' => $message,
            'signature'       => $sig,
            'token'           => $sig,
        );
    }

    /**
     * Build sanitized JSON checkout state for frontend JS.
     * Never emits WebSocket credentials or pre-completion validationTraceId to the browser.
     */
    public static function build_client_checkout_payload(object $tx, array $cfg, string $order_key = ''): array {
        $tx_ttl   = min(86400, max(300, (int) ($cfg['qr_ttl_seconds'] ?? 86400)));
        $tx_token = self::create_session_token('tx', $tx->bill_number, $tx->amount, $tx_ttl);
        $ws_ready = '' !== trim((string) ($cfg['ws_url'] ?? ''))
            && '' !== trim((string) ($cfg['ws_username'] ?? ''))
            && '' !== trim((string) ($cfg['ws_api_token'] ?? ''))
            && '' !== trim((string) ($cfg['ws_public_key'] ?? ''));
        $mode     = ('server_sse' === ($cfg['watch_mode'] ?? 'server_sse') && $ws_ready) ? 'server_sse' : 'poll_only';

        $order_number = '';
        if ((int) $tx->order_id > 0 && function_exists('wc_get_order')) {
            $wc_order = wc_get_order((int) $tx->order_id);
            if ($wc_order) {
                $order_number = (string) $wc_order->get_order_number();
            }
        }

        $data = array(
            'bill_number'       => $tx->bill_number,
            'order_number'      => $order_number,
            'amount'            => $tx->amount,
            'status'            => $tx->status,
            'qr_image'          => $tx->qr_image,
            'qr_string'         => $tx->qr_string,
            'tx_token'          => $tx_token,
            'watch_mode'        => $mode,
            'ws_window_seconds' => (int) $cfg['ws_window_seconds'],
            'verify_url'        => rest_url(self::NAMESPACE . '/verify'),
            'logo_url'          => $cfg['logo_url'],
            'redirect_url'      => ('completed' === $tx->status) ? self::get_success_redirect_url($tx, $order_key) : '',
        );

        if ('completed' === $tx->status) {
            $data['validation_trace_id'] = $tx->validation_trace_id;
        }

        if ('server_sse' === $mode && 'completed' !== $tx->status) {
            $data['sse_url'] = add_query_arg(
                array(
                    'bill_number' => $tx->bill_number,
                    'tx_token'    => $tx_token,
                ),
                rest_url(self::NAMESPACE . '/watch-sse')
            );
        }

        return $data;
    }

    /**
     * Format lightweight status response for polling / verify calls.
     */
    private static function format_status_response(?object $tx): array {
        if (! $tx) {
            return array('status' => 'unknown');
        }
        $out = array(
            'status'        => $tx->status,
            'bill_number'   => $tx->bill_number,
            'debit_status'  => $tx->debit_status,
            'credit_status' => $tx->credit_status,
            'redirect_url'  => ('completed' === $tx->status) ? self::get_success_redirect_url($tx) : '',
        );
        if ('completed' === $tx->status) {
            $out['validation_trace_id'] = $tx->validation_trace_id;
        }
        return $out;
    }

    /**
     * Resolve WooCommerce thankyou URL when order is paid.
     */
    private static function get_success_redirect_url(object $tx, string $order_key = ''): string {
        if ((int) $tx->order_id > 0 && function_exists('wc_get_order')) {
            $order = wc_get_order((int) $tx->order_id);
            if ($order) {
                return $order->get_checkout_order_received_url();
            }
        }
        return '';
    }

    /**
     * Verify WooCommerce order ownership via order_key, payable status, NPR currency, and valid positive total.
     *
     * @return array|\WP_Error
     */
    private function resolve_wc_order_context(int $order_id, string $order_key) {
        if (! function_exists('wc_get_order')) {
            return new WP_Error('nepalpay_no_wc', __('WooCommerce is not active.', 'nepalpay-qr-gateway'));
        }
        if ('' === $order_key) {
            return new WP_Error('nepalpay_bad_order_key', __('Missing order key.', 'nepalpay-qr-gateway'));
        }
        $order = wc_get_order($order_id);
        if (! $order || ! hash_equals((string) $order->get_order_key(), $order_key)) {
            return new WP_Error('nepalpay_bad_order_key', __('Invalid order key.', 'nepalpay-qr-gateway'));
        }
        if ($order->is_paid()) {
            return new WP_Error('nepalpay_already_paid', __('Order is already paid.', 'nepalpay-qr-gateway'));
        }
        if ((method_exists($order, 'has_status') && $order->has_status(array('cancelled', 'refunded', 'trash')))
            || (method_exists($order, 'needs_payment') && ! $order->needs_payment())
        ) {
            return new WP_Error('nepalpay_not_payable', __('This order cannot be paid right now.', 'nepalpay-qr-gateway'));
        }
        $allowed_currencies = apply_filters('nepalpay_qr_allowed_currencies', array('NPR'));
        if (! in_array((string) $order->get_currency(), (array) $allowed_currencies, true)) {
            return new WP_Error('nepalpay_bad_currency', __('NEPALPAY QR is only available for NPR orders.', 'nepalpay-qr-gateway'));
        }
        if (! Nepalpay_QR_Crypto::is_valid_npr_amount($order->get_total())) {
            return new WP_Error('nepalpay_bad_amount', __('Order total must be a valid positive NPR amount.', 'nepalpay-qr-gateway'));
        }
        return array(
            'order'  => $order,
            'amount' => Nepalpay_QR_Crypto::format_npr_amount($order->get_total()),
        );
    }

    /**
     * Extract HTTP Basic Auth username and password across Apache/Nginx/PHP-FPM SAPIs.
     *
     * @return array{user: string, pass: string}
     */
    private function extract_basic_auth_credentials(): array {
        if (isset($_SERVER['PHP_AUTH_USER']) || isset($_SERVER['PHP_AUTH_PW'])) {
            return array(
                'user' => (string) ($_SERVER['PHP_AUTH_USER'] ?? ''),
                'pass' => (string) ($_SERVER['PHP_AUTH_PW'] ?? ''),
            );
        }

        $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if (0 === stripos($header, 'Basic ')) {
            $decoded = base64_decode(substr($header, 6), true);
            if (false !== $decoded && false !== strpos($decoded, ':')) {
                list($u, $p) = explode(':', $decoded, 2);
                return array('user' => $u, 'pass' => $p);
            }
        }

        return array('user' => '', 'pass' => '');
    }

    /**
     * Return client REMOTE_ADDR safely.
     */
    private function get_client_ip(): string {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field((string) $_SERVER['REMOTE_ADDR']) : '';
        return '' !== $ip ? $ip : 'unknown';
    }

    /**
     * Check whether a rate-limit bucket has exceeded $max_hits without incrementing it.
     */
    private function is_rate_limited(string $bucket, int $max_hits): bool {
        $key   = 'nepalpay_qr_rl_' . md5($bucket);
        $now   = time();
        $state = get_transient($key);
        if (! is_array($state) || empty($state['reset_at']) || (int) $state['reset_at'] <= $now) {
            return false;
        }
        return (int) ($state['count'] ?? 0) >= $max_hits;
    }

    /**
     * Record one hit in a transient rate-limit bucket.
     */
    private function record_rate_limit_hit(string $bucket, int $window_seconds): void {
        $key   = 'nepalpay_qr_rl_' . md5($bucket);
        $now   = time();
        $state = get_transient($key);

        if (! is_array($state) || empty($state['reset_at']) || (int) $state['reset_at'] <= $now) {
            set_transient(
                $key,
                array('count' => 1, 'reset_at' => $now + $window_seconds),
                $window_seconds
            );
            return;
        }

        $count = (int) ($state['count'] ?? 0) + 1;
        $ttl   = max(1, (int) $state['reset_at'] - $now);
        set_transient(
            $key,
            array('count' => $count, 'reset_at' => (int) $state['reset_at']),
            $ttl
        );
    }

    /**
     * Transient-backed sliding/fixed window rate limiter.
     */
    private function check_rate_limit(string $bucket, int $max_hits, int $window_seconds): bool {
        $key   = 'nepalpay_qr_rl_' . md5($bucket);
        $now   = time();
        $state = get_transient($key);

        if (! is_array($state) || empty($state['reset_at']) || (int) $state['reset_at'] <= $now) {
            set_transient(
                $key,
                array('count' => 1, 'reset_at' => $now + $window_seconds),
                $window_seconds
            );
            return true;
        }

        $count = (int) ($state['count'] ?? 0) + 1;
        if ($count > $max_hits) {
            return false;
        }

        $ttl = max(1, (int) $state['reset_at'] - $now);
        set_transient(
            $key,
            array('count' => $count, 'reset_at' => (int) $state['reset_at']),
            $ttl
        );
        return true;
    }

    /**
     * Public wrapper around atomic DB lock for scheduled background reconciliation.
     */
    public static function acquire_cron_lock(string $lock_name, int $ttl_seconds): bool {
        return self::instance()->acquire_atomic_lock($lock_name, $ttl_seconds);
    }

    /**
     * Release atomic DB lock acquired by scheduled background reconciliation.
     */
    public static function release_cron_lock(string $lock_name): void {
        self::instance()->release_atomic_lock($lock_name);
    }

    /**
     * Acquire an atomic DB-backed lock in wp_options (reclaiming expired locks safely).
     */
    private function acquire_atomic_lock(string $lock_name, int $ttl_seconds): bool {
        global $wpdb;
        $now     = time();
        $expires = (string) ($now + $ttl_seconds);

        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $lock_name,
                $expires
            )
        );
        if (1 === (int) $inserted) {
            return true;
        }

        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
                $expires,
                $lock_name,
                $now
            )
        );
        return 1 === (int) $updated;
    }

    /**
     * Release an atomic DB-backed lock.
     */
    private function release_atomic_lock(string $lock_name): void {
        global $wpdb;
        $wpdb->delete($wpdb->options, array('option_name' => $lock_name), array('%s'));
    }
}
