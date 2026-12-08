<?php
/**
 * NCHL OpenNPI REST API client for NEPALPAY Dynamic QR:
 * - POST /qr/generateQR (Basic Auth + optional API key + SHA256withRSA token)
 * - POST /nQR/v1/merchanttxnreport (Individual Transaction Report / Check Status fallback)
 * - WebSocket session payload builder (RSA/ECB/PKCS1Padding encrypted api_token)
 */

defined('ABSPATH') || exit;

final class Nepalpay_QR_API_Client {

    public const RECENT_ERRORS_OPTION = 'nepalpay_qr_recent_errors';

    /**
     * Log server-side diagnostic errors with sensitive fields redacted.
     * Retains the latest sanitized errors in a capped ring buffer + nepalpay_qr_last_error for WP Admin Diagnostics.
     */
    public static function log_error(string $context, string $message, array $meta = array()): void {
        $redacted = self::redact_sensitive_array($meta);
        $line     = sprintf('[%s] %s | %s', $context, $message, wp_json_encode($redacted));

        if (function_exists('get_option') && function_exists('update_option')) {
            $entry = array(
                'at'      => gmdate('Y-m-d H:i:s') . ' UTC',
                'context' => $context,
                'message' => substr($message, 0, 500),
                'meta'    => $redacted,
            );
            update_option('nepalpay_qr_last_error', $entry, false);

            $recent = get_option(self::RECENT_ERRORS_OPTION, array());
            if (! is_array($recent)) {
                $recent = array();
            }
            array_unshift($recent, $entry);
            update_option(self::RECENT_ERRORS_OPTION, array_slice($recent, 0, 15), false);
        }

        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error($line, array('source' => 'nepalpay-qr-gateway'));
            return;
        }

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        error_log('NEPALPAY QR: ' . $line);
    }

    /**
     * Build endpoint URL cleanly without duplicating path segments if already included in base URL.
     */
    public static function build_endpoint_url(string $base_url, string $path): string {
        $clean_base = rtrim(trim($base_url), '/');
        $clean_path = '/' . ltrim(trim($path), '/');
        if ('' === $clean_base || '/' === $clean_path) {
            return $clean_base;
        }
        $existing_path = (string) (function_exists('wp_parse_url') ? wp_parse_url($clean_base, PHP_URL_PATH) : parse_url($clean_base, PHP_URL_PATH));
        if ('' !== $existing_path && strtolower(rtrim($existing_path, '/')) === strtolower(rtrim($clean_path, '/'))) {
            return $clean_base;
        }
        return $clean_base . $clean_path;
    }

    /**
     * Strip secret credentials from an environment config array before passing to WordPress hooks/filters.
     */
    public static function strip_secrets_from_config(array $cfg): array {
        return self::redact_sensitive_array($cfg);
    }

    /**
     * Recursively strip sensitive credential keys before writing logs.
     */
    private static function redact_sensitive_array(array $data): array {
        $sensitive = array(
            'authorization',
            'password',
            'basic_auth_password',
            'api_key',
            'token',
            'signature',
            'api_token',
            'rsa_private_key',
            'ws_api_token',
            'confirm_callback_password',
        );

        $out = array();
        foreach ($data as $key => $val) {
            if (in_array(strtolower((string) $key), $sensitive, true)) {
                $out[$key] = '[REDACTED]';
            } elseif (is_array($val)) {
                $out[$key] = self::redact_sensitive_array($val);
            } else {
                $out[$key] = $val;
            }
        }
        return $out;
    }

    /**
     * Call NCHL POST /qr/generateQR and return normalized QR + validationTraceId response.
     *
     * @return array|\WP_Error
     */
    public static function generate_qr(array $args, ?array $config_override = null) {
        $cfg = $config_override ?? Nepalpay_QR_Settings::get_active_config();

        if (empty($cfg['sandbox']) && 0 !== strpos(strtolower(trim((string) ($cfg['api_base_url'] ?? ''))), 'https://')) {
            return new WP_Error('nepalpay_insecure_prod_url', __('Production API Base URL must use https://.', 'nepalpay-qr-gateway'));
        }

        $required = array(
            'api_base_url'        => __('API Base URL', 'nepalpay-qr-gateway'),
            'acquirer_id'         => __('Acquirer ID', 'nepalpay-qr-gateway'),
            'merchant_id'         => __('Merchant ID', 'nepalpay-qr-gateway'),
            'mcc'                 => __('MCC (merchantCategoryCode)', 'nepalpay-qr-gateway'),
            'basic_auth_username' => __('Basic Auth Username', 'nepalpay-qr-gateway'),
            'basic_auth_password' => __('Basic Auth Password', 'nepalpay-qr-gateway'),
            'rsa_private_key'     => __('RSA Private Key (PEM)', 'nepalpay-qr-gateway'),
        );

        foreach ($required as $key => $label) {
            if ('' === trim((string) ($cfg[$key] ?? ''))) {
                return new WP_Error(
                    'nepalpay_missing_config',
                    sprintf(
                        /* translators: %s: missing configuration label */
                        __('NEPALPAY QR setting "%s" is missing.', 'nepalpay-qr-gateway'),
                        $label
                    )
                );
            }
        }

        $raw_amount = $args['amount'] ?? 0;
        if (! Nepalpay_QR_Crypto::is_valid_npr_amount($raw_amount)) {
            return new WP_Error('nepalpay_invalid_amount', __('Transaction amount must be a valid NPR amount between 0.01 and 999,999,999.99.', 'nepalpay-qr-gateway'));
        }
        $formatted_amount = Nepalpay_QR_Crypto::format_npr_amount($raw_amount);

        $bill_number = substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($args['bill_number'] ?? '')), 0, 25);
        if ('' === $bill_number) {
            $bill_number = Nepalpay_QR_Transactions::generate_bill_number((int) ($args['order_id'] ?? 0));
        }

        $purpose_raw = trim((string) ($cfg['purpose_of_txn'] ?? ($args['purpose'] ?? 'Bill payment')));
        $purpose     = preg_replace('/[^A-Za-z0-9 ._-]/', '', $purpose_raw);
        $purpose     = is_string($purpose) && '' !== trim($purpose) ? substr(trim($purpose), 0, 25) : 'Bill payment';
        $mcc_raw     = trim((string) $cfg['mcc']);
        $mcc_val     = ctype_digit($mcc_raw) ? (int) $mcc_raw : $mcc_raw;

        $payload = array(
            'pointOfInitialization'         => (int) ($cfg['point_of_init'] ?: 12),
            'acquirerId'                    => (string) $cfg['acquirer_id'],
            'merchantId'                    => (string) $cfg['merchant_id'],
            'merchantName'                  => (string) ($cfg['merchant_name'] ?: get_bloginfo('name')),
            'merchantCategoryCode'          => $mcc_val,
            'merchantCountry'               => strtoupper((string) ($cfg['merchant_country'] ?: 'NP')),
            'merchantCity'                  => (string) ($cfg['merchant_city'] ?: 'Kathmandu'),
            'merchantPostalCode'            => (string) ($cfg['merchant_postal_code'] ?: '44600'),
            'merchantLanguage'              => 'en',
            'transactionCurrency'           => 524,
            'transactionAmount'             => $formatted_amount,
            'valueOfConvenienceFeeFixed'    => '0.00',
            'billNumber'                    => $bill_number,
            'referenceLabel'                => null,
            'mobileNo'                      => null,
            'storeLabel'                    => (string) $cfg['store_label'],
            'terminalLabel'                 => (string) $cfg['terminal_id'],
            'purposeOfTransaction'          => $purpose,
            'additionalConsumerDataRequest' => null,
            'loyaltyNumber'                 => null,
            'userId'                        => (string) $cfg['token_user_id'],
            'token'                         => '',
        );

        /**
         * Allow overriding or augmenting the generateQR payload to match specific acquirer packet fields.
         */
        $payload = apply_filters('nepalpay_qr_generate_payload', $payload, $args, self::strip_secrets_from_config($cfg));

        if ('' === trim((string) ($payload['token'] ?? ''))) {
            $canonical = Nepalpay_QR_Crypto::build_generate_qr_canonical_string(array(
                'acquirerId'           => $payload['acquirerId'] ?? $cfg['acquirer_id'],
                'merchantId'           => $payload['merchantId'] ?? $cfg['merchant_id'],
                'merchantCategoryCode' => $payload['merchantCategoryCode'] ?? $cfg['mcc'],
                'transactionCurrency'  => $payload['transactionCurrency'] ?? '524',
                'transactionAmount'    => $payload['transactionAmount'] ?? $formatted_amount,
                'billNumber'           => $payload['billNumber'] ?? $bill_number,
                'userId'               => $payload['userId'] ?? $cfg['token_user_id'],
            ));

            $token = Nepalpay_QR_Crypto::sign_sha256_rsa($canonical, $cfg['rsa_private_key']);
            if (is_wp_error($token)) {
                return $token;
            }
            $payload['token'] = $token;
        }

        $bill_number      = (string) ($payload['billNumber'] ?? $bill_number);
        $formatted_amount = (string) ($payload['transactionAmount'] ?? $formatted_amount);

        $url      = self::build_endpoint_url((string) $cfg['api_base_url'], (string) ($cfg['generate_path'] ?: '/qr/generateQR'));
        $response = self::post_json($url, $payload, $cfg);

        // Retry once without JSON body userId if a strict Jackson server rejects unrecognized property userId.
        if (! is_wp_error($response) && 400 === (int) $response['status'] && array_key_exists('userId', $payload)) {
            $raw_err_str = (string) wp_json_encode($response['body']);
            if (false !== stripos($raw_err_str, 'userId') && (false !== stripos($raw_err_str, 'Unrecognized') || false !== stripos($raw_err_str, 'unknown'))) {
                unset($payload['userId']);
                $response = self::post_json($url, $payload, $cfg);
            }
        }

        if (is_wp_error($response)) {
            return $response;
        }

        $body = $response['body'];
        $code = $response['status'];

        $resp_code = (string) ($body['responseCode'] ?? ($body['code'] ?? ''));
        $resp_msg  = (string) ($body['responseMessage'] ?? ($body['message'] ?? ($body['responseDescription'] ?? '')));

        $data_node           = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;
        $validation_trace_id = (string) (
            $data_node['validationTraceId']
            ?? ($data_node['validation_trace_id']
            ?? ($data_node['traceId']
            ?? ($data_node['nQrTxnId']
            ?? ($body['validationTraceId'] ?? ($body['traceId'] ?? '')))))
        );
        $qr_image = self::normalize_qr_image_data_uri(
            (string) ($data_node['qrImage'] ?? ($data_node['qr_image'] ?? ($data_node['qrCodeImage'] ?? ($body['qrImage'] ?? ''))))
        );
        $qr_string = (string) (
            $data_node['qrString']
            ?? ($data_node['qr']
            ?? ($data_node['qrMessage']
            ?? ($data_node['qrData']
            ?? ($data_node['qrCode']
            ?? ($body['qrString'] ?? ($body['qr'] ?? ($body['qrMessage'] ?? ($body['qrData'] ?? ''))))))))
        );
        if ('' === $qr_string && isset($body['data']) && is_string($body['data']) && 0 === strpos(trim($body['data']), '000201')) {
            $qr_string = trim($body['data']);
        }

        $resp_code_upper = strtoupper(trim($resp_code));
        $has_error_code  = ('' !== $resp_code_upper && ! in_array($resp_code_upper, array('000', '0', '200', '201', 'SUCCESS', 'OK'), true));

        if ($code >= 400 || $has_error_code || '' === $validation_trace_id || ('' === $qr_image && '' === $qr_string)) {
            $hint = '';
            if ('E003' === $resp_code_upper || false !== stripos($resp_msg, 'INVALID TOKEN')) {
                $hint = ' ' . __('(Hint E003: verify comma-only canonical string with no spaces, exact Token userId, and matching NPI.pfx private key.)', 'nepalpay-qr-gateway');
            } elseif (401 === $code) {
                $hint = ' ' . __('(Hint HTTP 401: verify Basic Auth Username, Basic Auth Password, and API Key / header name.)', 'nepalpay-qr-gateway');
            } elseif (404 === $code) {
                $hint = ' ' . __('(Hint HTTP 404: verify API Base URL and Generate Path e.g. /qr/generateQR.)', 'nepalpay-qr-gateway');
            }
            $snippet = ('' === $resp_msg && isset($body['raw'])) ? ' ' . substr(sanitize_text_field((string) $body['raw']), 0, 200) : '';
            return new WP_Error(
                'nepalpay_generate_qr_failed',
                sprintf(
                    /* translators: 1: HTTP status, 2: response code, 3: response message */
                    __('NEPALPAY generateQR failed (HTTP %1$d, code %2$s, url %3$s): %4$s', 'nepalpay-qr-gateway'),
                    $code,
                    $resp_code ?: 'unknown',
                    $url,
                    (($resp_msg ?: __('No QR payload or validationTraceId returned.', 'nepalpay-qr-gateway')) . $snippet . $hint)
                ),
                array(
                    'http_status'   => $code,
                    'response_code' => $resp_code,
                    'url'           => $url,
                    'raw_response'  => $body,
                )
            );
        }

        return array(
            'bill_number'         => $bill_number,
            'amount'              => $formatted_amount,
            'validation_trace_id' => $validation_trace_id,
            'qr_image'            => $qr_image,
            'qr_string'           => $qr_string,
            'environment'         => $cfg['env'],
            'terminal_id'         => $cfg['terminal_id'],
            'raw_response'        => $body,
        );
    }

    /**
     * Query NCHL Individual Transaction Report REST API (/nQR/v1/merchanttxnreport)
     * as server-side verification & manual Check Status fallback.
     *
     * @return array|\WP_Error Normalized result ['state' => 'completed'|'pending'|'failed'|'unavailable', ...]
     */
    public static function check_status_via_report(string $validation_trace_id, string $expected_amount = '', ?array $config_override = null) {
        $cfg = $config_override ?? Nepalpay_QR_Settings::get_active_config();

        if (empty($cfg['sandbox']) && 0 !== strpos(strtolower(trim((string) ($cfg['api_base_url'] ?? ''))), 'https://')) {
            return new WP_Error('nepalpay_insecure_prod_url', __('Production API Base URL must use https://.', 'nepalpay-qr-gateway'));
        }

        if ('' === $validation_trace_id || '' === trim((string) $cfg['api_base_url']) || '' === trim((string) $cfg['report_path'])) {
            return array('state' => 'unavailable', 'reason' => 'Report endpoint not configured.');
        }

        if ('' === trim((string) ($cfg['basic_auth_username'] ?? '')) || '' === trim((string) ($cfg['basic_auth_password'] ?? ''))) {
            return array('state' => 'unavailable', 'reason' => 'Report credentials not configured.');
        }

        $payload = array(
            'merchantId'        => (string) $cfg['merchant_id'],
            'acquirerId'        => (string) $cfg['acquirer_id'],
            'validationTraceId' => $validation_trace_id,
        );

        $payload  = apply_filters('nepalpay_qr_report_request_body', $payload, $validation_trace_id, self::strip_secrets_from_config($cfg));
        $url      = self::build_endpoint_url((string) $cfg['api_base_url'], (string) $cfg['report_path']);
        $response = self::post_json($url, $payload, $cfg);

        if (is_wp_error($response)) {
            return $response;
        }

        if ($response['status'] >= 400) {
            return array(
                'state'  => 'unavailable',
                'status' => $response['status'],
                'raw'    => $response['body'],
            );
        }

        return self::evaluate_report_records($response['body'], $validation_trace_id, $expected_amount);
    }

    /**
     * Evaluate NCHL merchanttxnreport response (single object or list of attempts for validationTraceId).
     * Verifies validationTraceId, expected NPR amount, debitStatus === '000', and valid creditStatus.
     */
    public static function evaluate_report_records(array $body, string $expected_trace_id = '', string $expected_amount = ''): array {
        $records = array();

        if (isset($body['data']) && is_array($body['data'])) {
            $records = wp_is_numeric_array($body['data']) ? $body['data'] : array($body['data']);
        } elseif (isset($body['transactions']) && is_array($body['transactions'])) {
            $records = $body['transactions'];
        } elseif (wp_is_numeric_array($body)) {
            $records = $body;
        } else {
            $records = array($body);
        }

        foreach ($records as $record) {
            if (! is_array($record)) {
                continue;
            }

            $rec_trace = trim((string) ($record['validationTraceId'] ?? ($record['validation_trace_id'] ?? ($record['txn_id'] ?? ''))));
            if ('' !== $expected_trace_id && ('' === $rec_trace || ! hash_equals($expected_trace_id, $rec_trace))) {
                continue;
            }

            $raw_amt = $record['txnAmount'] ?? ($record['transactionAmount'] ?? ($record['amount'] ?? null));
            if ('' !== $expected_amount && null !== $raw_amt && '' !== trim((string) $raw_amt)) {
                if (Nepalpay_QR_Crypto::format_npr_amount($raw_amt) !== Nepalpay_QR_Crypto::format_npr_amount($expected_amount)) {
                    $failed_candidate = $record;
                    continue;
                }
            }

            $debit_status  = (string) ($record['debitStatus'] ?? ($record['debit_status'] ?? ''));
            $credit_status = strtoupper((string) ($record['creditStatus'] ?? ($record['credit_status'] ?? '')));
            $txn_status    = strtoupper((string) ($record['status'] ?? ($record['txnStatus'] ?? '')));

            if ('000' === $debit_status && in_array($credit_status, array('000', '999', 'DEFER'), true)) {
                return array(
                    'state'         => 'completed',
                    'debit_status'  => $debit_status,
                    'credit_status' => $credit_status,
                    'raw'           => $record,
                );
            }

            if ('FAILED' === $txn_status || '1000' === $debit_status) {
                $failed_candidate = $record;
            }
        }

        if (isset($failed_candidate)) {
            return array(
                'state' => 'failed',
                'raw'   => $failed_candidate,
            );
        }

        return array(
            'state' => 'pending',
            'raw'   => $body,
        );
    }

    /**
     * Build encrypted STOMP WebSocket subscription payload.
     * Enforces Mistake M5 rule: merchant_id === terminalLabel (Terminal ID).
     *
     * @return array|\WP_Error
     */
    public static function build_ws_session_payload(string $validation_trace_id, ?array $config_override = null) {
        $cfg = $config_override ?? Nepalpay_QR_Settings::get_active_config();

        if (empty($cfg['sandbox']) && 0 !== strpos(strtolower(trim((string) ($cfg['ws_url'] ?? ''))), 'wss://')) {
            return new WP_Error('nepalpay_insecure_prod_ws', __('Production WebSocket URL must use wss://.', 'nepalpay-qr-gateway'));
        }

        if ('' === trim((string) $cfg['ws_url']) || '' === trim((string) $cfg['ws_username'])) {
            return new WP_Error('nepalpay_ws_not_configured', __('WebSocket URL or username is not configured.', 'nepalpay-qr-gateway'));
        }

        $encrypted_token = Nepalpay_QR_Crypto::encrypt_ws_api_token($cfg['ws_api_token'], $cfg['ws_public_key']);
        if (is_wp_error($encrypted_token)) {
            return $encrypted_token;
        }

        $base_ws       = rtrim((string) $cfg['ws_url'], '/');
        $path_ws       = '/' . ltrim((string) ($cfg['ws_connect_path'] ?: '/nqrws'), '/');
        $existing_path = (string) wp_parse_url($base_ws, PHP_URL_PATH);
        $full_ws       = ('' !== $existing_path && rtrim($existing_path, '/') === rtrim($path_ws, '/'))
            ? $base_ws
            : $base_ws . $path_ws;

        return array(
            'wsUrl'          => $full_ws,
            'subscribeTopic' => '/user/nqrws/check-txn-status',
            'sendTopic'      => '/nqrws/check-txn-status',
            'payload'        => array(
                'merchant_id' => (string) $cfg['terminal_id'],
                'request_id'  => $validation_trace_id,
                'username'    => (string) $cfg['ws_username'],
                'api_token'   => $encrypted_token,
            ),
        );
    }

    /**
     * Execute HTTP POST JSON request with Basic Auth and optional API Key header.
     *
     * @return array|\WP_Error ['status' => int, 'body' => array]
     */
    private static function post_json(string $url, array $payload, array $cfg) {
        $headers = array(
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
            'Authorization' => 'Basic ' . base64_encode($cfg['basic_auth_username'] . ':' . $cfg['basic_auth_password']),
        );

        if ('' !== trim((string) ($cfg['api_key'] ?? ''))) {
            $raw_header_name = preg_replace('/[^A-Za-z0-9_-]/', '', trim((string) ($cfg['api_key_header'] ?: 'X-API-KEY')));
            $header_name     = is_string($raw_header_name) ? $raw_header_name : 'X-API-KEY';
            if (in_array(strtolower($header_name), array('', 'authorization', 'content-type', 'accept', 'host', 'content-length'), true)) {
                $header_name = 'X-API-KEY';
            }
            $headers[$header_name] = (string) $cfg['api_key'];
        }

        $response = wp_remote_post(
            $url,
            array(
                'timeout'   => 25,
                'sslverify' => true,
                'headers'   => $headers,
                'body'      => wp_json_encode($payload),
            )
        );

        if (is_wp_error($response)) {
            return new WP_Error(
                'nepalpay_http_error',
                sprintf(
                    /* translators: %s: underlying WP_Error message */
                    __('Network error reaching NCHL host (%s). Check Sandbox API base URL and DNS resolution (ENOTFOUND).', 'nepalpay-qr-gateway'),
                    $response->get_error_message()
                )
            );
        }

        $status  = (int) wp_remote_retrieve_response_code($response);
        $raw     = wp_remote_retrieve_body($response);
        $decoded = json_decode($raw, true);

        return array(
            'status' => $status,
            'body'   => is_array($decoded) ? $decoded : array('raw' => $raw),
        );
    }

    /**
     * Ensure returned base64 qrImage is strictly a safe raster image data URI (png/jpeg/webp).
     * Rejects SVG data URIs and non-base64 content so frontend falls back to local SVG encoding.
     */
    public static function normalize_qr_image_data_uri(string $qr_image): string {
        $trimmed = preg_replace('/\s+/', '', trim($qr_image));
        if (null === $trimmed || '' === $trimmed) {
            return '';
        }
        if (1 === preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,[A-Za-z0-9+\/=]+$/i', $trimmed)) {
            return $trimmed;
        }
        if (1 === preg_match('/^[A-Za-z0-9+\/=]+$/', $trimmed)) {
            return 'data:image/png;base64,' . $trimmed;
        }
        return '';
    }
}
