<?php
/**
 * PHP verification test suite for NEPALPAY Dynamic QR WordPress plugin.
 * Run with PHPUnit or directly via `php tests/php/NepalpayQrTest.php` in a PHP 7.4+/8.x environment.
 */

if ('cli' !== PHP_SAPI && 'phpdbg' !== PHP_SAPI) {
    http_response_code(403);
    exit('CLI only.');
}

if (! defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
if (! defined('AUTH_KEY')) {
    define('AUTH_KEY', 'test-auth-key-material-strong-random');
}

if (! class_exists('WP_Error')) {
    class WP_Error {
        private string $code;
        private string $message;
        public function __construct(string $code = '', string $message = '') {
            $this->code    = $code;
            $this->message = $message;
        }
        public function get_error_code(): string {
            return $this->code;
        }
        public function get_error_message(): string {
            return $this->message;
        }
    }
    class WP_REST_Request {
        private string $body = '';
        private array $json_params = array();
        private array $body_params = array();
        public function set_json_params(array $p): void { $this->json_params = $p; }
        public function set_body(string $b): void { $this->body = $b; }
        public function set_body_params(array $p): void { $this->body_params = $p; }
        public function get_json_params(): array { return $this->json_params; }
        public function get_body(): string { return $this->body; }
        public function get_params(): array { return $this->body_params; }
    }
    class WP_REST_Response {}
    function is_wp_error($thing): bool {
        return $thing instanceof WP_Error;
    }
    function __(string $text, string $domain = 'default'): string {
        return $text;
    }
    function sanitize_text_field(string $str): string {
        return trim(strip_tags($str));
    }
    function apply_filters(string $hook, $value) {
        return $value;
    }
    function wp_is_numeric_array($data): bool {
        if (! is_array($data)) {
            return false;
        }
        $keys = array_keys($data);
        return $keys === array_keys($keys);
    }
    function wp_parse_url(string $url, int $component = -1) {
        return parse_url($url, $component);
    }
}

require_once dirname(__DIR__, 2) . '/includes/class-nepalpay-crypto.php';
require_once dirname(__DIR__, 2) . '/includes/class-nepalpay-api-client.php';
require_once dirname(__DIR__, 2) . '/includes/class-nepalpay-stomp-client.php';
require_once dirname(__DIR__, 2) . '/includes/class-nepalpay-transactions.php';
require_once dirname(__DIR__, 2) . '/includes/class-nepalpay-rest-controller.php';

function assert_true(bool $cond, string $label): void {
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
}

// 1. Canonical token string (commas, no spaces).
$canonical = Nepalpay_QR_Crypto::build_generate_qr_canonical_string(array(
    'acquirerId'           => '00002501',
    'merchantId'           => '2501EXAMPLE',
    'merchantCategoryCode' => '5541',
    'transactionCurrency'  => '524',
    'transactionAmount'    => Nepalpay_QR_Crypto::format_npr_amount(5),
    'billNumber'           => '012345',
    'userId'               => 'EXAMPLEUSER@999',
));
assert_true('00002501,2501EXAMPLE,5541,524,5.00,012345,EXAMPLEUSER@999' === $canonical, 'Canonical token matches NCHL UAT format');

// 2. RSA keypair generation -> SHA256withRSA sign/verify & Mistake M4 swapped-key guards.
$res = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
openssl_pkey_export($res, $priv_pem);
$details = openssl_pkey_get_details($res);
$pub_pem = $details['key'];

assert_true(true === Nepalpay_QR_Crypto::validate_private_key_pem($priv_pem), 'Valid private key passes');
assert_true(is_wp_error(Nepalpay_QR_Crypto::validate_private_key_pem($pub_pem)), 'Public key rejected in private key field (M4)');
assert_true(true === Nepalpay_QR_Crypto::validate_public_key_pem($pub_pem), 'Valid public key passes');
assert_true(is_wp_error(Nepalpay_QR_Crypto::validate_public_key_pem($priv_pem)), 'Private key rejected in public key field (M4)');

$sig = Nepalpay_QR_Crypto::sign_sha256_rsa($canonical, $priv_pem);
assert_true(is_string($sig) && Nepalpay_QR_Crypto::verify_sha256_rsa($canonical, $sig, $pub_pem), 'SHA256withRSA sign & verify roundtrip');

// 3. WS api_token RSA/ECB/PKCS1Padding encryption roundtrip.
$enc_ws = Nepalpay_QR_Crypto::encrypt_ws_api_token('super-ws-secret-token', $pub_pem);
assert_true(is_string($enc_ws), 'WS api_token encrypts');
$dec_ws = '';
openssl_private_decrypt(base64_decode($enc_ws), $dec_ws, $priv_pem, OPENSSL_PKCS1_PADDING);
assert_true('super-ws-secret-token' === $dec_ws, 'WS api_token decrypts with PKCS1 padding');

// 4. Secret encryption at rest.
$stored = Nepalpay_QR_Crypto::encrypt_secret('my-basic-auth-pass');
assert_true('my-basic-auth-pass' === Nepalpay_QR_Crypto::decrypt_secret($stored), 'Encrypted secret roundtrip');

// 5. Report evaluator: verifies validationTraceId, amount, and non-empty creditStatus.
$eval = Nepalpay_QR_API_Client::evaluate_report_records(
    array(
        'data' => array(
            array('validationTraceId' => 'TRACE_A', 'txnAmount' => '5.00', 'debitStatus' => '1000', 'creditStatus' => '', 'status' => 'FAILED'),
            array('validationTraceId' => 'TRACE_OTHER', 'txnAmount' => '5.00', 'debitStatus' => '000', 'creditStatus' => '000', 'status' => 'COMPLETED'),
            array('validationTraceId' => 'TRACE_A', 'txnAmount' => '5.00', 'debitStatus' => '000', 'creditStatus' => '', 'status' => 'COMPLETED'),
            array('validationTraceId' => 'TRACE_A', 'txnAmount' => '1.00', 'debitStatus' => '000', 'creditStatus' => '000', 'status' => 'COMPLETED'),
            array('validationTraceId' => 'TRACE_A', 'txnAmount' => '5.00', 'debitStatus' => '000', 'creditStatus' => 'DEFER', 'status' => 'COMPLETED'),
        ),
    ),
    'TRACE_A',
    '5.00'
);
assert_true('completed' === $eval['state'] && '000' === $eval['debit_status'], 'Report evaluator detects valid matching 000 attempt');

$eval_amt_mismatch = Nepalpay_QR_API_Client::evaluate_report_records(
    array('data' => array(array('validationTraceId' => 'TRACE_A', 'txnAmount' => '1.00', 'debitStatus' => '000', 'creditStatus' => '000', 'status' => 'COMPLETED'))),
    'TRACE_A',
    '5.00'
);
assert_true('completed' !== $eval_amt_mismatch['state'], 'Report evaluator rejects mismatched txnAmount');

$eval_empty_credit = Nepalpay_QR_API_Client::evaluate_report_records(
    array('data' => array(array('validationTraceId' => 'TRACE_A', 'txnAmount' => '5.00', 'debitStatus' => '000', 'creditStatus' => '', 'status' => 'COMPLETED'))),
    'TRACE_A',
    '5.00'
);
assert_true('completed' !== $eval_empty_credit['state'], 'Report evaluator rejects empty creditStatus');

// 6. STOMP frame parser & cross-order WS record filtering.
$stomp = Nepalpay_QR_STOMP_Client::parse_stomp_frame("MESSAGE\ndestination:/user/nqrws/check-txn-status\n\n{\"status\":\"COMPLETED\",\"debit_status\":\"000\"}\0");
assert_true('MESSAGE' === $stomp['command'] && false !== strpos($stomp['body'], 'COMPLETED'), 'STOMP parser extracts command and JSON body');

assert_true(
    null === Nepalpay_QR_STOMP_Client::filter_and_classify_ws_record(array('status' => 'COMPLETED', 'debit_status' => '000'), 'TRACE_A', 'Terminal1'),
    'STOMP filter drops COMPLETED frame missing txn_id'
);
assert_true(
    null === Nepalpay_QR_STOMP_Client::filter_and_classify_ws_record(array('txn_id' => 'TRACE_B', 'merchant_id' => 'Terminal1', 'status' => 'COMPLETED', 'debit_status' => '000'), 'TRACE_A', 'Terminal1'),
    'STOMP filter drops COMPLETED frame from concurrent order (TRACE_B != TRACE_A)'
);
$ws_ok = Nepalpay_QR_STOMP_Client::filter_and_classify_ws_record(
    array('txn_id' => 'TRACE_A', 'merchant_id' => 'Terminal1', 'status' => 'COMPLETED', 'debit_status' => '000', 'credit_status' => '000'),
    'TRACE_A',
    'Terminal1'
);
assert_true(is_array($ws_ok) && 'completed' === $ws_ok['state'], 'STOMP filter accepts matching txn_id and terminal');

// 7. Data URI allowlist: permits raster PNG base64 and rejects SVG data URI.
assert_true('data:image/png;base64,iVBORw0KGgo=' === Nepalpay_QR_API_Client::normalize_qr_image_data_uri('iVBORw0KGgo='), 'Raw PNG base64 normalized cleanly');
assert_true('' === Nepalpay_QR_API_Client::normalize_qr_image_data_uri('data:image/svg+xml;base64,PHN2Zz4='), 'SVG data URI rejected');

// 8. gateway_trace whitelist strips sensitive credentials.
$clean_trace = Nepalpay_QR_Transactions::sanitize_trace_payload(array(
    'status'            => 'COMPLETED',
    'debit_status'      => '000',
    'validationTraceId' => '2107280000000075KLO',
    'token'             => 'secret-sig',
    'api_token'         => 'secret-ws',
    'password'          => 'secret-pw',
    'api_key'           => 'secret-key',
));
assert_true('000' === ($clean_trace['debit_status'] ?? ''), 'Trace keeps debit_status');
assert_true('2107280000000075KLO' === ($clean_trace['validationTraceId'] ?? ''), 'Trace keeps validationTraceId');
assert_true(! isset($clean_trace['token'], $clean_trace['api_token'], $clean_trace['password'], $clean_trace['api_key']), 'Trace strips sensitive credentials');

// 9. Expiring HMAC session tokens: accept valid TTL, reject tampered amount, reject past exp.
$tok = Nepalpay_QR_REST_Controller::create_session_token('tx', 'WC10T123', '500.00', 120);
assert_true(Nepalpay_QR_REST_Controller::verify_session_token($tok, 'tx', 'WC10T123', '500.00'), 'Valid HMAC token passes');
assert_true(! Nepalpay_QR_REST_Controller::verify_session_token($tok, 'tx', 'WC10T123', '1.00'), 'Tampered amount fails HMAC');
$past_exp = (string) (time() - 10);
$past_sig = hash_hmac('sha256', (string) json_encode(array('tx', 'WC10T123', '500.00', $past_exp)), AUTH_KEY);
assert_true(! Nepalpay_QR_REST_Controller::verify_session_token("{$past_exp}.{$past_sig}", 'tx', 'WC10T123', '500.00'), 'Expired HMAC token rejected');

// 10. Runtime production HTTPS/WSS enforcement.
$prod_http_err = Nepalpay_QR_API_Client::generate_qr(
    array('amount' => '5.00'),
    array('sandbox' => false, 'api_base_url' => 'http://example.com')
);
assert_true(is_wp_error($prod_http_err) && 'nepalpay_insecure_prod_url' === $prod_http_err->get_error_code(), 'Production rejects http:// api_base_url');

$prod_ws_err = Nepalpay_QR_API_Client::build_ws_session_payload(
    'TRACE123',
    array('sandbox' => false, 'ws_url' => 'ws://example.com')
);
assert_true(is_wp_error($prod_ws_err) && 'nepalpay_insecure_prod_ws' === $prod_ws_err->get_error_code(), 'Production rejects ws:// ws_url');

// 11. Confirm-payment response signing (<txnDate>,<status>,<message>,<merchantBillNo>,<paymentRef>).
$cb_resp = Nepalpay_QR_REST_Controller::build_confirm_payment_response(
    'SUCCESS',
    'Payment confirmed',
    'WC10T123',
    'NCHL_REF_99',
    array('rsa_private_key' => $priv_pem)
);
$cb_canonical = implode(',', array($cb_resp['txnDate'], 'SUCCESS', 'Payment confirmed', 'WC10T123', 'NCHL_REF_99'));
assert_true(
    '' !== $cb_resp['signature'] && Nepalpay_QR_Crypto::verify_sha256_rsa($cb_canonical, $cb_resp['signature'], $pub_pem),
    'Confirm-payment response signature verifies cleanly'
);

// 12. WooCommerce order_awaiting_payment mutation guard (blocks NPR 10 QR paying NPR 100010 order).
$mock_tx = (object) array(
    'bill_number'         => 'WC500T1',
    'validation_trace_id' => 'TRACE_500',
    'amount'              => '500.00',
);
$mock_order_match = new class {
    public function get_total(): string { return '500.00'; }
    public function get_currency(): string { return 'NPR'; }
};
$mock_order_mutated = new class {
    public function get_total(): string { return '100010.00'; }
    public function get_currency(): string { return 'NPR'; }
};
$mock_order_usd = new class {
    public function get_total(): string { return '500.00'; }
    public function get_currency(): string { return 'USD'; }
};
assert_true(Nepalpay_QR_Transactions::validate_wc_order_matches_transaction($mock_order_match, $mock_tx), 'Matching WC order passes validation');
assert_true(! Nepalpay_QR_Transactions::validate_wc_order_matches_transaction($mock_order_mutated, $mock_tx), 'Mutated WC order total blocked');
assert_true(! Nepalpay_QR_Transactions::validate_wc_order_matches_transaction($mock_order_usd, $mock_tx), 'Non-NPR WC order currency blocked');

// 13. Cross-merchant NCHL callback replay guard.
$attacker_str = 'WC500T1,ATTACKER_MID,Shop,REF1,APP,9800000000,S1';
$attacker_sig = Nepalpay_QR_Crypto::sign_sha256_rsa($attacker_str, $priv_pem);
$replay_params = array(
    'merchantBillNo'    => 'WC500T1',
    'merchantId'        => 'ATTACKER_MID',
    'merchantName'      => 'Shop',
    'paymentRef'        => 'REF1',
    'channel'           => 'APP',
    'payerMobileNumber' => '9800000000',
    'sessionNo'         => 'S1',
    'signature'         => $attacker_sig,
);
$victim_cfg = array(
    'merchant_id'        => 'VICTIM_MID',
    'merchant_name'      => 'Shop',
    'confirm_public_key' => $pub_pem,
);
assert_true(! Nepalpay_QR_REST_Controller::verify_confirm_payment_signature($replay_params, $mock_tx, $victim_cfg), 'Cross-merchant replay blocked');

$valid_str = 'WC500T1,VICTIM_MID,Shop,REF1,APP,9800000000,S1';
$valid_sig = Nepalpay_QR_Crypto::sign_sha256_rsa($valid_str, $priv_pem);
$valid_params = array_merge($replay_params, array('merchantId' => 'VICTIM_MID', 'signature' => $valid_sig));
assert_true(Nepalpay_QR_REST_Controller::verify_confirm_payment_signature($valid_params, $mock_tx, $victim_cfg), 'Valid local-merchant callback signature accepted');

// 14. strip_secrets_from_config strips all secret fields before hooks/filters.
$stripped_cfg = Nepalpay_QR_API_Client::strip_secrets_from_config(array(
    'merchant_id'               => 'MID_1',
    'terminal_id'               => 'Terminal1',
    'rsa_private_key'           => 'PRIVATE',
    'basic_auth_password'       => 'PASS',
    'api_key'                   => 'KEY',
    'ws_api_token'              => 'WS_TOK',
    'confirm_callback_password' => 'CB_PASS',
));
assert_true('MID_1' === $stripped_cfg['merchant_id'] && 'Terminal1' === $stripped_cfg['terminal_id'], 'strip_secrets_from_config keeps non-secrets');
assert_true(
    '[REDACTED]' === $stripped_cfg['rsa_private_key']
    && '[REDACTED]' === $stripped_cfg['basic_auth_password']
    && '[REDACTED]' === $stripped_cfg['api_key']
    && '[REDACTED]' === $stripped_cfg['ws_api_token']
    && '[REDACTED]' === $stripped_cfg['confirm_callback_password'],
    'strip_secrets_from_config redacts all secrets'
);

// 15. NPR amount parsing: handles formatted thousands & rejects invalid/oversized strings.
assert_true('1500.00' === Nepalpay_QR_Crypto::format_npr_amount('1,500.00'), 'Formatted NPR amount preserves thousands');
assert_true(Nepalpay_QR_Crypto::is_valid_npr_amount('1,500.50'), 'Valid thousands amount accepted');
assert_true(! Nepalpay_QR_Crypto::is_valid_npr_amount('1,5'), 'Malformed comma amount rejected');
assert_true(! Nepalpay_QR_Crypto::is_valid_npr_amount('NPR 500'), 'Prefixed string amount rejected');
assert_true(! Nepalpay_QR_Crypto::is_valid_npr_amount('-5.00'), 'Negative amount rejected');
assert_true(! Nepalpay_QR_Crypto::is_valid_npr_amount('0.00'), 'Zero amount rejected');
assert_true(! Nepalpay_QR_Crypto::is_valid_npr_amount('10000000000.00'), 'EMVCo >12-char amount rejected');

// 16. Shortcode billNumber generation preserves random suffix on long references.
$long_ref = 'MEMBERSHIP_ANNUAL_PLAN_2026_LONG_REF';
$bill_1   = Nepalpay_QR_Transactions::generate_shortcode_bill_number($long_ref);
$bill_2   = Nepalpay_QR_Transactions::generate_shortcode_bill_number($long_ref);
assert_true(strlen($bill_1) <= 25 && 0 === strpos($bill_1, 'MEMBERSHIP_ANN'), 'Shortcode bill_number capped at 25 chars cleanly');
assert_true($bill_1 !== $bill_2, 'Shortcode bill_numbers remain unique even with long reference');

// 17. extract_request_params falls back cleanly when get_json_params() returns empty array().
$mock_req = new WP_REST_Request();
$mock_req->set_body_params(array('validationTraceId' => 'TRACE_LITERAL_1', 'merchantBillNo' => 'WC1T1'));
$extracted = Nepalpay_QR_REST_Controller::extract_request_params($mock_req);
assert_true('TRACE_LITERAL_1' === ($extracted['validationTraceId'] ?? ''), 'extract_request_params recovers body params when get_json_params() is empty');

// 18. evaluate_report_records rejects records missing validationTraceId when trace ID is expected.
$eval_missing_trace = Nepalpay_QR_API_Client::evaluate_report_records(
    array('data' => array(array('txnAmount' => '5.00', 'debitStatus' => '000', 'creditStatus' => '000', 'status' => 'COMPLETED'))),
    'TRACE_A',
    '5.00'
);
assert_true('completed' !== $eval_missing_trace['state'], 'Report evaluator ignores records missing validationTraceId');

// 19. STOMP RFC 6455 Sec-WebSocket-Accept handshake verification.
$ws_key        = base64_encode('0123456789abcdef');
$valid_accept  = base64_encode(sha1($ws_key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
$good_headers  = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$valid_accept}\r\n\r\n";
$bad_status    = "HTTP/1.1 403 Forbidden\r\nSec-WebSocket-Accept: {$valid_accept}\r\n\r\n";
$bad_accept    = "HTTP/1.1 101 Switching Protocols\r\nSec-WebSocket-Accept: invalid\r\n\r\n";
assert_true(Nepalpay_QR_STOMP_Client::verify_upgrade_headers($good_headers, $ws_key), 'Valid 101 + Sec-WebSocket-Accept passes');
assert_true(! Nepalpay_QR_STOMP_Client::verify_upgrade_headers($bad_status, $ws_key), 'Non-101 HTTP status rejected');
assert_true(! Nepalpay_QR_STOMP_Client::verify_upgrade_headers($bad_accept, $ws_key), 'Invalid Sec-WebSocket-Accept rejected');

// 20. Endpoint URL deduplication prevents /qr/generateQR/qr/generateQR duplicates.
assert_true(
    'https://opennpi.connectips.com/qr/generateQR' === Nepalpay_QR_API_Client::build_endpoint_url('https://opennpi.connectips.com', '/qr/generateQR'),
    'build_endpoint_url joins host and path'
);
assert_true(
    'https://opennpi.connectips.com/qr/generateQR' === Nepalpay_QR_API_Client::build_endpoint_url('https://opennpi.connectips.com/qr/generateQR', '/qr/generateQR'),
    'build_endpoint_url avoids duplicating generateQR path'
);

fwrite(STDOUT, "All PHP NEPALPAY QR tests passed.\n");
