<?php
/**
 * Pure-PHP RFC 6455 WebSocket + STOMP 1.1/1.2 client for NCHL /nqrws.
 * Used for server-side verification checks and optional Server-Sent Events (SSE) watch mode.
 */

defined('ABSPATH') || exit;

final class Nepalpay_QR_STOMP_Client {

    /**
     * Perform a short-lived server-side STOMP /nqrws query or stream events to a callback.
     *
     * @param callable|null $on_record Optional callback fn(array $ws_record): bool (return true to stop listening).
     * @return array|\WP_Error Returns final WsTxnRecord or status summary.
     */
    public static function watch_transaction(string $validation_trace_id, int $max_seconds = 5, ?callable $on_record = null, ?array $config_override = null) {
        $session = Nepalpay_QR_API_Client::build_ws_session_payload($validation_trace_id, $config_override);
        if (is_wp_error($session)) {
            return $session;
        }

        $parsed = wp_parse_url($session['wsUrl']);
        if (! is_array($parsed) || empty($parsed['host'])) {
            return new WP_Error('nepalpay_ws_bad_url', __('Invalid WebSocket URL.', 'nepalpay-qr-gateway'));
        }

        $scheme  = strtolower((string) ($parsed['scheme'] ?? 'wss'));
        $host    = (string) $parsed['host'];
        $port    = isset($parsed['port']) ? (int) $parsed['port'] : ('wss' === $scheme ? 443 : 80);
        $path    = (string) ($parsed['path'] ?? '/nqrws');
        if (! empty($parsed['query'])) {
            $path .= '?' . $parsed['query'];
        }

        $transport = ('wss' === $scheme) ? 'tls://' : 'tcp://';
        $errno     = 0;
        $errstr    = '';
        $ctx       = stream_context_create(array(
            'ssl' => array(
                'verify_peer'      => true,
                'verify_peer_name' => true,
                'peer_name'        => $host,
            ),
        ));

        $socket = @stream_socket_client("{$transport}{$host}:{$port}", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
        if (! is_resource($socket)) {
            return new WP_Error('nepalpay_ws_connect_failed', sprintf(__('WebSocket connection failed: %s (%d)', 'nepalpay-qr-gateway'), $errstr, $errno));
        }

        stream_set_timeout($socket, 2);

        $ws_key       = base64_encode(random_bytes(16));
        $default_port = ('wss' === $scheme) ? 443 : 80;
        $host_header  = ($port === $default_port) ? $host : "{$host}:{$port}";
        $handshake    = "GET {$path} HTTP/1.1\r\n"
            . "Host: {$host_header}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$ws_key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "\r\n";

        fwrite($socket, $handshake);

        $response_headers = self::read_http_headers($socket);
        if (! self::verify_upgrade_headers($response_headers, $ws_key)) {
            fclose($socket);
            return new WP_Error('nepalpay_ws_handshake_failed', __('WebSocket upgrade rejected by NCHL host.', 'nepalpay-qr-gateway'));
        }

        // 1. Send STOMP CONNECT frame.
        $connect_frame = "CONNECT\naccept-version:1.1,1.2\nhost:{$host}\nheart-beat:0,0\n\n\0";
        self::send_ws_text_frame($socket, $connect_frame);

        $deadline  = microtime(true) + max(2, $max_seconds);
        $connected = false;
        $last_rec  = array('state' => 'pending');

        while (microtime(true) < $deadline && ! feof($socket)) {
            $frame = self::read_ws_frame($socket);
            if (null === $frame) {
                continue;
            }

            if (0x8 === $frame['opcode']) {
                break; // Close frame.
            }
            if (0x9 === $frame['opcode']) {
                self::send_ws_frame($socket, 0xA, $frame['payload']); // Pong.
                continue;
            }

            if (0x1 !== $frame['opcode']) {
                continue;
            }

            $stomp = self::parse_stomp_frame($frame['payload']);
            if (! $stomp) {
                continue;
            }

            if ('CONNECTED' === $stomp['command'] && ! $connected) {
                $connected = true;
                $sub_frame = "SUBSCRIBE\nid:sub-0\ndestination:{$session['subscribeTopic']}\n\n\0";
                self::send_ws_text_frame($socket, $sub_frame);

                $json_body  = (string) wp_json_encode($session['payload']);
                $send_frame = "SEND\ndestination:{$session['sendTopic']}\ncontent-type:application/json\n\n{$json_body}\0";
                self::send_ws_text_frame($socket, $send_frame);
                continue;
            }

            if ('ERROR' === $stomp['command']) {
                Nepalpay_QR_API_Client::log_error(
                    'stomp_error',
                    'NCHL STOMP returned ERROR frame.',
                    array('message' => (string) ($stomp['headers']['message'] ?? ''))
                );
                break;
            }

            if ('MESSAGE' === $stomp['command']) {
                $decoded = json_decode($stomp['body'], true);
                if (! is_array($decoded)) {
                    continue;
                }

                $classified = self::filter_and_classify_ws_record(
                    $decoded,
                    $validation_trace_id,
                    (string) ($session['payload']['merchant_id'] ?? '')
                );
                if (null === $classified) {
                    continue;
                }

                $last_rec = $classified;

                if (null !== $on_record && true === $on_record($last_rec)) {
                    break;
                }

                if ('completed' === $last_rec['state'] || 'failed' === $last_rec['state']) {
                    break;
                }
            }
        }

        self::send_ws_text_frame($socket, "DISCONNECT\n\n\0");
        fclose($socket);

        return $last_rec;
    }

    /**
     * Filter incoming WsTxnRecord strictly by expected validationTraceId (txn_id) and Terminal ID,
     * preventing cross-order spoofing under concurrent checkouts on the same merchant WS user.
     */
    public static function filter_and_classify_ws_record(array $decoded, string $expected_trace_id, string $expected_terminal_id = ''): ?array {
        if ('' === $expected_trace_id) {
            return null;
        }

        $rec_txn_id      = trim((string) ($decoded['txn_id'] ?? ($decoded['validationTraceId'] ?? ($decoded['request_id'] ?? ''))));
        $rec_merchant_id = trim((string) ($decoded['merchant_id'] ?? ''));
        $status          = strtoupper(trim((string) ($decoded['status'] ?? '')));
        $debit_status    = trim((string) ($decoded['debit_status'] ?? ''));

        if ('' !== $expected_terminal_id && '' !== $rec_merchant_id && ! hash_equals($expected_terminal_id, $rec_merchant_id)) {
            return null;
        }

        if ('COMPLETED' === $status || 'FAILED' === $status) {
            if ('' === $rec_txn_id || ! hash_equals($expected_trace_id, $rec_txn_id)) {
                return null;
            }
        } elseif ('' !== $rec_txn_id && ! hash_equals($expected_trace_id, $rec_txn_id)) {
            return null;
        }

        return array(
            'state'         => ('COMPLETED' === $status && '000' === $debit_status)
                ? 'completed'
                : ('FAILED' === $status ? 'failed' : strtolower($status ?: 'pending')),
            'status'        => $status,
            'debit_status'  => $debit_status,
            'credit_status' => (string) ($decoded['credit_status'] ?? ''),
            'raw'           => $decoded,
        );
    }

    /**
     * Parse raw STOMP frame into command, headers, and body.
     */
    public static function parse_stomp_frame(string $raw): ?array {
        $clean = rtrim($raw, "\0");
        if ('' === trim($clean)) {
            return null;
        }

        $parts = preg_split("/\r?\n\r?\n/", $clean, 2);
        $head  = explode("\n", str_replace("\r\n", "\n", $parts[0] ?? ''));
        $cmd   = strtoupper(trim((string) array_shift($head)));
        if ('' === $cmd) {
            return null;
        }

        $headers = array();
        foreach ($head as $line) {
            $pos = strpos($line, ':');
            if (false !== $pos) {
                $headers[substr($line, 0, $pos)] = substr($line, $pos + 1);
            }
        }

        return array(
            'command' => $cmd,
            'headers' => $headers,
            'body'    => $parts[1] ?? '',
        );
    }

    /**
     * Validate RFC 6455 HTTP 101 Switching Protocols response status and Sec-WebSocket-Accept hash.
     */
    public static function verify_upgrade_headers(string $response_headers, string $ws_key): bool {
        $lines = preg_split("/\r\n|\n|\r/", trim($response_headers));
        if (! is_array($lines) || empty($lines)) {
            return false;
        }

        $status_line = trim((string) array_shift($lines));
        if (1 !== preg_match('/^HTTP\/1\.[01]\s+101\b/i', $status_line)) {
            return false;
        }

        $hdrs = array();
        foreach ($lines as $line) {
            $pos = strpos($line, ':');
            if (false !== $pos) {
                $name        = strtolower(trim(substr($line, 0, $pos)));
                $hdrs[$name] = trim(substr($line, $pos + 1));
            }
        }

        if (! isset($hdrs['sec-websocket-accept'])) {
            return false;
        }

        $expected_accept = base64_encode(sha1($ws_key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        return hash_equals($expected_accept, $hdrs['sec-websocket-accept']);
    }

    private static function read_http_headers($socket): string {
        $headers = '';
        while (! feof($socket)) {
            $line = fgets($socket, 2048);
            if (false === $line) {
                break;
            }
            $headers .= $line;
            if ("\r\n" === $line || "\n" === $line) {
                break;
            }
        }
        return $headers;
    }

    private static function send_ws_text_frame($socket, string $payload): void {
        self::send_ws_frame($socket, 0x1, $payload);
    }

    private static function send_ws_frame($socket, int $opcode, string $payload): void {
        $len   = strlen($payload);
        $mask  = random_bytes(4);
        $head  = chr(0x80 | ($opcode & 0x0F));

        if ($len <= 125) {
            $head .= chr(0x80 | $len);
        } elseif ($len <= 65535) {
            $head .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $head .= chr(0x80 | 127) . pack('J', $len);
        }

        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }

        @fwrite($socket, $head . $mask . $masked);
    }

    private static function read_exact($socket, int $length): ?string {
        if ($length <= 0) {
            return '';
        }
        $buf = '';
        while (strlen($buf) < $length) {
            $chunk = @fread($socket, $length - strlen($buf));
            if (false === $chunk || '' === $chunk) {
                return null;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private static function read_ws_frame($socket): ?array {
        $b0 = @fread($socket, 1);
        if (false === $b0 || '' === $b0) {
            return null;
        }
        $b1_raw = self::read_exact($socket, 1);
        if (null === $b1_raw) {
            return null;
        }

        $b1     = ord($b0);
        $b2     = ord($b1_raw);
        $opcode = $b1 & 0x0F;
        $masked = ($b2 & 0x80) !== 0;
        $len    = $b2 & 0x7F;

        if (126 === $len) {
            $ext = self::read_exact($socket, 2);
            if (null === $ext) {
                return null;
            }
            $len = unpack('n', $ext)[1];
        } elseif (127 === $len) {
            $ext = self::read_exact($socket, 8);
            if (null === $ext) {
                return null;
            }
            $len = unpack('J', $ext)[1];
        }

        if ($len > 1048576) {
            return array('opcode' => 0x8, 'payload' => '');
        }

        $mask_key = '';
        if ($masked) {
            $mask_key = self::read_exact($socket, 4) ?? '';
            if (strlen($mask_key) < 4) {
                return null;
            }
        }

        $data = self::read_exact($socket, (int) $len);
        if (null === $data) {
            return null;
        }

        if ($masked && '' !== $mask_key) {
            $unmasked = '';
            for ($i = 0; $i < strlen($data); $i++) {
                $unmasked .= $data[$i] ^ $mask_key[$i % 4];
            }
            $data = $unmasked;
        }

        return array(
            'opcode'  => $opcode,
            'payload' => $data,
        );
    }
}
