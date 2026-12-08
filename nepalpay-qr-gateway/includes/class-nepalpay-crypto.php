<?php
/**
 * Cryptographic helpers for NEPALPAY QR:
 * - Secret encryption/decryption at rest in wp_options
 * - PEM normalization and Private vs Public key validation (guards Mistake M4)
 * - Canonical token string assembly (commas, zero spaces) and SHA256withRSA signing
 * - WebSocket api_token encryption with RSA/ECB/PKCS1Padding
 */

defined('ABSPATH') || exit;

final class Nepalpay_QR_Crypto {

    private const CIPHER_PREFIX_SODIUM = 'sod1:';
    private const CIPHER_PREFIX_AESGCM = 'gcm1:';

    /**
     * Derive a 32-byte key from WordPress authentication salts (fail closed if missing/default).
     */
    private static function get_encryption_key(): string {
        if (function_exists('wp_salt')) {
            $auth        = (string) wp_salt('auth');
            $secure_auth = (string) wp_salt('secure_auth');
            if ('' !== trim($auth) && false === stripos($auth, 'put your unique phrase here')) {
                return hash('sha256', $auth . '|' . $secure_auth, true);
            }
        } elseif (defined('AUTH_KEY')) {
            $auth = (string) AUTH_KEY;
            if ('' !== trim($auth) && false === stripos($auth, 'put your unique phrase here')) {
                $secure_auth = defined('SECURE_AUTH_KEY') ? (string) SECURE_AUTH_KEY : '';
                return hash('sha256', $auth . '|' . $secure_auth, true);
            }
        }

        throw new RuntimeException('WordPress authentication salts (AUTH_KEY / SECURE_AUTH_KEY) must be configured before encrypting NEPALPAY secrets.');
    }

    /**
     * Encrypt a plaintext secret for storage in wp_options.
     */
    public static function encrypt_secret(string $plaintext): string {
        if ('' === $plaintext) {
            return '';
        }

        $key = self::get_encryption_key();

        if (function_exists('sodium_crypto_secretbox')) {
            $nonce  = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $cipher = sodium_crypto_secretbox($plaintext, $nonce, $key);
            return self::CIPHER_PREFIX_SODIUM . base64_encode($nonce . $cipher);
        }

        if (function_exists('openssl_encrypt')) {
            $iv  = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if (false !== $cipher) {
                return self::CIPHER_PREFIX_AESGCM . base64_encode($iv . $tag . $cipher);
            }
        }

        throw new RuntimeException('Neither libsodium nor OpenSSL AES-256-GCM is available to encrypt NEPALPAY secrets.');
    }

    /**
     * Decrypt a stored secret from wp_options.
     */
    public static function decrypt_secret(string $stored): string {
        if ('' === $stored) {
            return '';
        }

        $key = self::get_encryption_key();

        if (0 === strpos($stored, self::CIPHER_PREFIX_SODIUM) && function_exists('sodium_crypto_secretbox_open')) {
            $raw = base64_decode(substr($stored, strlen(self::CIPHER_PREFIX_SODIUM)), true);
            if (false === $raw || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                return '';
            }
            $nonce  = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $plain  = sodium_crypto_secretbox_open($cipher, $nonce, $key);
            return false === $plain ? '' : $plain;
        }

        if (0 === strpos($stored, self::CIPHER_PREFIX_AESGCM) && function_exists('openssl_decrypt')) {
            $raw = base64_decode(substr($stored, strlen(self::CIPHER_PREFIX_AESGCM)), true);
            if (false === $raw || strlen($raw) <= 28) {
                return '';
            }
            $iv     = substr($raw, 0, 12);
            $tag    = substr($raw, 12, 16);
            $cipher = substr($raw, 28);
            $plain  = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            return false === $plain ? '' : $plain;
        }

        return '';
    }

    /**
     * Normalize pasted PEM or bare base64 key material into valid PEM format.
     */
    public static function normalize_pem(string $raw, string $expected_type): string {
        $trimmed = trim(str_replace(array("\r\n", "\r"), "\n", $raw));
        if ('' === $trimmed) {
            return '';
        }

        if (false !== strpos($trimmed, '-----BEGIN ')) {
            return $trimmed . "\n";
        }

        $clean_b64 = preg_replace('/\s+/', '', $trimmed);
        $wrapped   = chunk_split((string) $clean_b64, 64, "\n");
        $label     = ('public' === $expected_type) ? 'PUBLIC KEY' : 'PRIVATE KEY';

        return "-----BEGIN {$label}-----\n{$wrapped}-----END {$label}-----\n";
    }

    /**
     * Validate that a PEM string is genuinely a private key (not WS public key).
     *
     * @return true|\WP_Error
     */
    public static function validate_private_key_pem(string $raw) {
        $pem = self::normalize_pem($raw, 'private');
        if ('' === $pem) {
            return new WP_Error('nepalpay_empty_key', __('RSA private key is empty.', 'nepalpay-qr-gateway'));
        }
        if (false !== strpos($pem, 'BEGIN PUBLIC KEY') || false !== strpos($pem, 'BEGIN CERTIFICATE')) {
            return new WP_Error(
                'nepalpay_swapped_key',
                __('Public key or certificate detected in RSA private key field. Do not paste the WS public key here (Mistake M4).', 'nepalpay-qr-gateway')
            );
        }

        $key = openssl_pkey_get_private($pem);
        if (false === $key) {
            return new WP_Error('nepalpay_invalid_private_key', __('Unable to parse RSA private key PEM. Extract private key from NPI.pfx without passphrase or provide a valid unencrypted PKCS#8/PKCS#1 PEM.', 'nepalpay-qr-gateway'));
        }

        return true;
    }

    /**
     * Validate that a PEM string is genuinely a public key or X.509 cert (not RSA private key).
     *
     * @return true|\WP_Error
     */
    public static function validate_public_key_pem(string $raw) {
        $pem = self::normalize_pem($raw, 'public');
        if ('' === $pem) {
            return new WP_Error('nepalpay_empty_pubkey', __('WebSocket public key is empty.', 'nepalpay-qr-gateway'));
        }
        if (false !== strpos($pem, 'PRIVATE KEY')) {
            return new WP_Error(
                'nepalpay_swapped_key',
                __('Private key detected in WebSocket public key field. Do not paste the NPI private key here (Mistake M4).', 'nepalpay-qr-gateway')
            );
        }

        $key = openssl_pkey_get_public($pem);
        if (false === $key) {
            return new WP_Error('nepalpay_invalid_public_key', __('Unable to parse WebSocket public key PEM.', 'nepalpay-qr-gateway'));
        }

        return true;
    }

    /**
     * Build the exact UAT-confirmed canonical token string for POST /qr/generateQR.
     *
     * Format (commas, no spaces):
     * acquirerId,merchantId,merchantCategoryCode,transactionCurrency,transactionAmount,billNumber,userId
     */
    public static function build_generate_qr_canonical_string(array $params): string {
        $ordered_keys = array(
            'acquirerId',
            'merchantId',
            'merchantCategoryCode',
            'transactionCurrency',
            'transactionAmount',
            'billNumber',
            'userId',
        );

        $parts = array();
        foreach ($ordered_keys as $key) {
            $value   = isset($params[$key]) ? trim((string) $params[$key]) : '';
            $parts[] = $value;
        }

        return implode(',', $parts);
    }

    /**
     * Sign a canonical string using SHA256withRSA and return Base64 signature.
     *
     * @return string|\WP_Error
     */
    public static function sign_sha256_rsa(string $canonical, string $private_key_raw) {
        $pem = self::normalize_pem($private_key_raw, 'private');
        $key = openssl_pkey_get_private($pem);
        if (false === $key) {
            return new WP_Error('nepalpay_sign_key_error', __('Invalid RSA private key configured for token signing.', 'nepalpay-qr-gateway'));
        }

        $signature = '';
        $ok        = openssl_sign($canonical, $signature, $key, OPENSSL_ALGO_SHA256);
        if (! $ok) {
            return new WP_Error('nepalpay_sign_failed', __('Failed to sign canonical token string with SHA256withRSA.', 'nepalpay-qr-gateway'));
        }

        return base64_encode($signature);
    }

    /**
     * Verify a SHA256withRSA Base64 signature using a public key PEM.
     */
    public static function verify_sha256_rsa(string $canonical, string $base64_signature, string $public_key_raw): bool {
        $pem = self::normalize_pem($public_key_raw, 'public');
        $key = openssl_pkey_get_public($pem);
        if (false === $key) {
            return false;
        }

        $sig_bytes = base64_decode($base64_signature, true);
        if (false === $sig_bytes) {
            return false;
        }

        return 1 === openssl_verify($canonical, $sig_bytes, $key, OPENSSL_ALGO_SHA256);
    }

    /**
     * Encrypt the WebSocket API Token using RSA/ECB/PKCS1Padding (OPENSSL_PKCS1_PADDING).
     *
     * @return string|\WP_Error Base64-encoded ciphertext.
     */
    public static function encrypt_ws_api_token(string $plaintext_token, string $ws_public_key_raw) {
        if ('' === $plaintext_token) {
            return new WP_Error('nepalpay_empty_ws_token', __('WebSocket API Token is not configured.', 'nepalpay-qr-gateway'));
        }

        $pem = self::normalize_pem($ws_public_key_raw, 'public');
        $key = openssl_pkey_get_public($pem);
        if (false === $key) {
            return new WP_Error('nepalpay_invalid_ws_pubkey', __('Invalid WebSocket public key configured.', 'nepalpay-qr-gateway'));
        }

        $ciphertext = '';
        $ok         = openssl_public_encrypt($plaintext_token, $ciphertext, $key, OPENSSL_PKCS1_PADDING);
        if (! $ok) {
            return new WP_Error('nepalpay_ws_encrypt_failed', __('Failed to encrypt WebSocket API Token with RSA/ECB/PKCS1Padding.', 'nepalpay-qr-gateway'));
        }

        return base64_encode($ciphertext);
    }

    /**
     * Strictly parse an NPR monetary amount without comma-truncation or float quirks.
     * Accepts numeric ints/floats, plain decimal strings ("1500.00"), or properly grouped
     * thousands strings ("1,500.00"). Rejects non-finite, negative, malformed strings ("1,5", "NPR 500").
     */
    public static function parse_npr_amount($amount): ?float {
        if (is_int($amount) || is_float($amount)) {
            $flt = (float) $amount;
            return is_finite($flt) ? $flt : null;
        }

        if (is_string($amount)) {
            $trimmed = trim($amount);
            if ('' === $trimmed) {
                return null;
            }

            if (1 === preg_match('/^\d+(?:\.\d+)?$/', $trimmed)) {
                $normalized = $trimmed;
            } elseif (1 === preg_match('/^\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', $trimmed)) {
                $normalized = str_replace(',', '', $trimmed);
            } else {
                return null;
            }

            $flt = (float) $normalized;
            return is_finite($flt) ? $flt : null;
        }

        return null;
    }

    /**
     * Validate an NPR amount against bounds (0.01 .. 999,999,999.99), max 2 decimals for strings,
     * and EMVCo Tag 54's 13-character max length.
     */
    public static function is_valid_npr_amount($amount): bool {
        if (is_string($amount)) {
            $trimmed = trim($amount);
            if (1 !== preg_match('/^\d+(?:\.\d{1,2})?$/', $trimmed)
                && 1 !== preg_match('/^\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?$/', $trimmed)
            ) {
                return false;
            }
        }

        $parsed = self::parse_npr_amount($amount);
        if (null === $parsed || $parsed < 0.01 || $parsed > 999999999.99) {
            return false;
        }

        $formatted = number_format(round($parsed, 2), 2, '.', '');
        return strlen($formatted) <= 12 && (float) $formatted >= 0.01;
    }

    /**
     * Format NPR amount with exactly 2 decimal places (e.g. "5.00").
     */
    public static function format_npr_amount($amount): string {
        $parsed = self::parse_npr_amount($amount);
        if (null === $parsed || $parsed < 0 || $parsed > 999999999.99) {
            return '0.00';
        }
        return number_format(round($parsed, 2), 2, '.', '');
    }
}
