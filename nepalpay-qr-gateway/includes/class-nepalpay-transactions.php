<?php
/**
 * Persistent transaction store for NEPALPAY Dynamic QR payments.
 * Tracks billNumber, validationTraceId, QR payloads, validity window (~1 day),
 * and enforces idempotent completion only on verified COMPLETED (debit_status 000).
 */

defined('ABSPATH') || exit;

final class Nepalpay_QR_Transactions {

    /**
     * Returns custom table name.
     */
    public static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . 'nepalpay_qr_transactions';
    }

    /**
     * Create/upgrade custom transactions table.
     */
    public static function create_table(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table_name      = self::table_name();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            bill_number varchar(32) NOT NULL,
            validation_trace_id varchar(64) NOT NULL DEFAULT '',
            amount varchar(20) NOT NULL,
            currency varchar(8) NOT NULL DEFAULT '524',
            status varchar(24) NOT NULL DEFAULT 'pending',
            debit_status varchar(24) NOT NULL DEFAULT '',
            credit_status varchar(24) NOT NULL DEFAULT '',
            qr_string longtext NULL,
            qr_image longtext NULL,
            environment varchar(16) NOT NULL DEFAULT 'sandbox',
            terminal_id varchar(32) NOT NULL DEFAULT 'Terminal1',
            gateway_trace longtext NULL,
            expires_at datetime NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY bill_number (bill_number),
            KEY order_id (order_id),
            KEY validation_trace_id (validation_trace_id),
            KEY status (status)
        ) {$charset_collate};";

        dbDelta($sql);
    }

    /**
     * Generate a clean unique billNumber (<= 25 chars for EMVCo / NCHL compatibility).
     */
    public static function generate_bill_number(int $order_id = 0): string {
        $suffix = strtoupper(substr(bin2hex(random_bytes(5)), 0, 10));
        $prefix = $order_id > 0 ? 'WC' . substr((string) $order_id, 0, 12) . 'T' : 'NP';
        return substr($prefix . $suffix, 0, 25);
    }

    /**
     * Generate a collision-proof unique billNumber for standalone shortcodes,
     * truncating any custom reference BEFORE appending the 10-char random suffix.
     */
    public static function generate_shortcode_bill_number(string $reference = ''): string {
        $clean_ref = preg_replace('/[^A-Za-z0-9_-]/', '', $reference);
        $suffix    = strtoupper(substr(bin2hex(random_bytes(5)), 0, 10));
        if (null === $clean_ref || '' === $clean_ref) {
            return 'NP' . $suffix;
        }
        return substr($clean_ref, 0, 14) . 'T' . $suffix;
    }

    /**
     * Insert a newly generated QR transaction row.
     *
     * @return int|false Insert ID or false on failure.
     */
    public static function create_pending(array $data) {
        global $wpdb;

        $now        = gmdate('Y-m-d H:i:s');
        $ttl        = isset($data['ttl_seconds']) ? max(300, (int) $data['ttl_seconds']) : 86400;
        $expires_at = gmdate('Y-m-d H:i:s', time() + $ttl);

        $inserted = $wpdb->insert(
            self::table_name(),
            array(
                'order_id'            => isset($data['order_id']) ? (int) $data['order_id'] : 0,
                'bill_number'         => (string) $data['bill_number'],
                'validation_trace_id' => (string) ($data['validation_trace_id'] ?? ''),
                'amount'              => (string) $data['amount'],
                'currency'            => '524',
                'status'              => 'pending',
                'debit_status'        => '',
                'credit_status'       => '',
                'qr_string'           => (string) ($data['qr_string'] ?? ''),
                'qr_image'            => (string) ($data['qr_image'] ?? ''),
                'environment'         => (string) ($data['environment'] ?? 'sandbox'),
                'terminal_id'         => (string) ($data['terminal_id'] ?? 'Terminal1'),
                'gateway_trace'       => wp_json_encode($data['gateway_trace'] ?? array()),
                'expires_at'          => $expires_at,
                'created_at'          => $now,
                'updated_at'          => $now,
            ),
            array('%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s')
        );

        return $inserted ? (int) $wpdb->insert_id : false;
    }

    /**
     * Fetch transaction by primary key ID.
     */
    public static function get_by_id(int $id): ?object {
        global $wpdb;
        if ($id <= 0) {
            return null;
        }
        $table = self::table_name();
        $row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $row ?: null;
    }

    /**
     * Fetch transaction by bill_number.
     */
    public static function get_by_bill_number(string $bill_number): ?object {
        global $wpdb;
        $table = self::table_name();
        $row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE bill_number = %s LIMIT 1", $bill_number)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $row ?: null;
    }

    /**
     * Fetch transaction by validationTraceId.
     */
    public static function get_by_validation_trace_id(string $trace_id): ?object {
        global $wpdb;
        if ('' === $trace_id) {
            return null;
        }
        $table = self::table_name();
        $row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE validation_trace_id = %s ORDER BY id DESC LIMIT 1", $trace_id)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $row ?: null;
    }

    /**
     * Return an active (non-expired, non-failed) QR transaction for an order if amount & env still match.
     */
    public static function get_active_for_order(int $order_id, string $formatted_amount, string $env): ?object {
        global $wpdb;
        if ($order_id <= 0) {
            return null;
        }
        $table = self::table_name();
        $now   = gmdate('Y-m-d H:i:s');
        $row   = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table}
                WHERE order_id = %d
                  AND amount = %s
                  AND environment = %s
                  AND status IN ('pending', 'entr', 'parsed', 'completed')
                  AND expires_at > %s
                ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $order_id,
                $formatted_amount,
                $env,
                $now
            )
        );
        return $row ?: null;
    }

    /**
     * Return recent active (non-expired, non-failed) QR transactions for an order
     * so Multi-QR /verify checks succeed even if a customer pays an earlier saved QR.
     *
     * @return array<int, object>
     */
    public static function get_recent_active_for_order(
        int $order_id,
        string $env,
        string $formatted_amount = '',
        int $limit = 5
    ): array {
        global $wpdb;
        if ($order_id <= 0) {
            return array();
        }
        $table = self::table_name();
        $now   = gmdate('Y-m-d H:i:s');
        $limit = max(1, min(10, $limit));

        if ('' !== $formatted_amount) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$table}
                    WHERE order_id = %d
                      AND amount = %s
                      AND environment = %s
                      AND status IN ('pending', 'entr', 'parsed', 'completed')
                      AND expires_at > %s
                    ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $order_id,
                    $formatted_amount,
                    $env,
                    $now,
                    $limit
                )
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$table}
                    WHERE order_id = %d
                      AND environment = %s
                      AND status IN ('pending', 'entr', 'parsed', 'completed')
                      AND expires_at > %s
                    ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $order_id,
                    $env,
                    $now,
                    $limit
                )
            );
        }

        return is_array($rows) ? $rows : array();
    }

    /**
     * Return recent unpaid transactions eligible for background WP-Cron reconciliation.
     *
     * @return array<int, object>
     */
    public static function get_pending_for_reconciliation(string $env, int $limit = 10): array {
        global $wpdb;
        $table  = self::table_name();
        $now    = gmdate('Y-m-d H:i:s');
        $min_c  = gmdate('Y-m-d H:i:s', time() - 86400);
        $max_c  = gmdate('Y-m-d H:i:s', time() - 20);
        $limit  = max(1, min(20, $limit));

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table}
                WHERE environment = %s
                  AND status IN ('pending', 'entr', 'parsed')
                  AND validation_trace_id <> ''
                  AND expires_at > %s
                  AND created_at >= %s
                  AND created_at <= %s
                ORDER BY updated_at ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $env,
                $now,
                $min_c,
                $max_c,
                $limit
            )
        );
        return is_array($rows) ? $rows : array();
    }

    /**
     * Bump updated_at timestamp so background reconciliation rotates fairly across rows.
     */
    public static function touch_updated_at(int $id): void {
        global $wpdb;
        if ($id <= 0) {
            return;
        }
        $table = self::table_name();
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table} SET updated_at = %s WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                gmdate('Y-m-d H:i:s'),
                $id
            )
        );
    }

    /**
     * Record watch registration (ENTR) and QR scan (PARSED) without ever marking the transaction paid.
     */
    public static function record_scan_activity(string $bill_number, string $phase_status, array $trace = array()): void {
        global $wpdb;

        $normalized = ('PARSED' === strtoupper(trim($phase_status))) ? 'parsed' : 'entr';

        $tx = self::get_by_bill_number($bill_number);
        if (! $tx || in_array($tx->status, array('completed', 'failed'), true)) {
            return;
        }
        if ('entr' === $normalized && in_array($tx->status, array('entr', 'parsed'), true)) {
            return;
        }
        if ('parsed' === $normalized && 'parsed' === $tx->status) {
            return;
        }

        $merged_trace = self::merge_trace($tx->gateway_trace, array(
            'last_scan_event' => strtoupper(trim($phase_status)),
            'scan_payload'    => self::sanitize_trace_payload($trace),
            'at'              => gmdate('c'),
        ));

        $table = self::table_name();
        if ('parsed' === $normalized) {
            $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$table}
                     SET status = 'parsed',
                         gateway_trace = %s,
                         updated_at = %s
                     WHERE id = %d AND status IN ('pending', 'entr')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $merged_trace,
                    gmdate('Y-m-d H:i:s'),
                    (int) $tx->id
                )
            );
        } else {
            $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$table}
                     SET status = 'entr',
                         gateway_trace = %s,
                         updated_at = %s
                     WHERE id = %d AND status = 'pending'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $merged_trace,
                    gmdate('Y-m-d H:i:s'),
                    (int) $tx->id
                )
            );
        }
    }

    /**
     * Atomically & idempotently mark transaction as COMPLETED and fulfill associated WooCommerce order.
     */
    public static function mark_completed(
        string $bill_number,
        string $debit_status,
        string $credit_status = '',
        string $source = 'verify',
        array $raw_payload = array()
    ): ?object {
        global $wpdb;

        $tx = self::get_by_bill_number($bill_number);
        if (! $tx) {
            return null;
        }

        $merged_trace = self::merge_trace($tx->gateway_trace, array(
            'completion_source' => $source,
            'completion_raw'    => self::sanitize_trace_payload($raw_payload),
            'completed_at'      => gmdate('c'),
        ));

        $table         = self::table_name();
        $rows_affected = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table}
                 SET status = 'completed',
                     debit_status = %s,
                     credit_status = %s,
                     gateway_trace = %s,
                     updated_at = %s
                 WHERE id = %d AND status <> 'completed'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $debit_status,
                $credit_status,
                $merged_trace,
                gmdate('Y-m-d H:i:s'),
                (int) $tx->id
            )
        );

        $updated_tx = self::get_by_bill_number($bill_number);

        if (1 === (int) $rows_affected && $updated_tx) {
            if ((int) $updated_tx->order_id > 0 && function_exists('wc_get_order')) {
                $order = wc_get_order((int) $updated_tx->order_id);
                if ($order && ! $order->is_paid()) {
                    $trace_ref = $updated_tx->validation_trace_id ?: $updated_tx->bill_number;
                    $order->update_meta_data('_nepalpay_validation_trace_id', $updated_tx->validation_trace_id);
                    $order->update_meta_data('_nepalpay_bill_number', $updated_tx->bill_number);
                    $order->update_meta_data('_nepalpay_debit_status', $debit_status);

                    if (! self::validate_wc_order_matches_transaction($order, $updated_tx)) {
                        $order->update_status(
                            'on-hold',
                            sprintf(
                                /* translators: 1: billNumber, 2: paid amount, 3: validationTraceId, 4: order total, 5: order currency */
                                __('NEPALPAY QR security alert: paid QR (%1$s, NPR %2$s, trace %3$s) does not match order total (%4$s %5$s). Manual review required.', 'nepalpay-qr-gateway'),
                                $updated_tx->bill_number,
                                $updated_tx->amount,
                                $updated_tx->validation_trace_id ?: 'n/a',
                                (string) $order->get_total(),
                                (string) $order->get_currency()
                            )
                        );
                        $order->save();
                        Nepalpay_QR_API_Client::log_error(
                            'order_mismatch',
                            'Paid QR amount/currency did not match WooCommerce order.',
                            array(
                                'order_id'       => $order->get_id(),
                                'bill_number'    => $updated_tx->bill_number,
                                'paid_amount'    => $updated_tx->amount,
                                'order_total'    => $order->get_total(),
                                'order_currency' => $order->get_currency(),
                            )
                        );
                        return $updated_tx;
                    }

                    if (method_exists($order, 'has_status') && $order->has_status(array('cancelled', 'refunded', 'trash'))) {
                        $prev_status = method_exists($order, 'get_status') ? (string) $order->get_status() : 'cancelled';
                        $order->update_status(
                            'on-hold',
                            sprintf(
                                /* translators: 1: previous order status, 2: source, 3: validationTraceId */
                                __('Late NEPALPAY QR payment received after order status was "%1$s" (via %2$s, validationTraceId: %3$s). Placed on-hold — verify stock before fulfilling.', 'nepalpay-qr-gateway'),
                                $prev_status,
                                $source,
                                $trace_ref
                            )
                        );
                        $order->save();
                        Nepalpay_QR_API_Client::log_error(
                            'late_payment_cancelled_order',
                            'Paid QR received for cancelled/refunded/trashed WooCommerce order; placed on-hold.',
                            array(
                                'order_id'        => $order->get_id(),
                                'previous_status' => $prev_status,
                                'bill_number'     => $updated_tx->bill_number,
                            )
                        );
                        do_action('nepalpay_qr_payment_on_hold', $updated_tx, $source, $prev_status);
                        return $updated_tx;
                    }

                    if (method_exists($order, 'get_payment_method') && 'nepalpay_qr' !== (string) $order->get_payment_method() && method_exists($order, 'set_payment_method')) {
                        $order->set_payment_method('nepalpay_qr');
                    }

                    $order->add_order_note(
                        sprintf(
                            /* translators: 1: source, 2: validationTraceId, 3: debit_status */
                            __('NEPALPAY QR payment confirmed via %1$s. validationTraceId: %2$s (debit_status: %3$s)', 'nepalpay-qr-gateway'),
                            $source,
                            $trace_ref,
                            $debit_status
                        )
                    );
                    $order->payment_complete($trace_ref);
                    $order->save();
                }
            }

            do_action('nepalpay_qr_payment_completed', $updated_tx, $source, self::sanitize_trace_payload($raw_payload));
        }

        return $updated_tx;
    }

    /**
     * Ensure WooCommerce order currency and total still match the paid QR transaction
     * (blocks WooCommerce order_awaiting_payment cart mutation underpayment bypasses).
     */
    public static function validate_wc_order_matches_transaction(object $order, object $tx): bool {
        $allowed_currencies = function_exists('apply_filters')
            ? apply_filters('nepalpay_qr_allowed_currencies', array('NPR'))
            : array('NPR');

        if (! method_exists($order, 'get_currency') || ! in_array((string) $order->get_currency(), (array) $allowed_currencies, true)) {
            return false;
        }

        if (! method_exists($order, 'get_total')) {
            return false;
        }

        return Nepalpay_QR_Crypto::format_npr_amount($order->get_total()) === Nepalpay_QR_Crypto::format_npr_amount($tx->amount);
    }

    /**
     * Mark transaction failed when NCHL returns definitive FAILED status.
     */
    public static function mark_failed(string $bill_number, string $reason = '', array $raw_payload = array()): void {
        global $wpdb;

        $tx = self::get_by_bill_number($bill_number);
        if (! $tx || 'completed' === $tx->status) {
            return;
        }

        $merged_trace = self::merge_trace($tx->gateway_trace, array(
            'failure_reason' => $reason,
            'failure_raw'    => self::sanitize_trace_payload($raw_payload),
            'failed_at'      => gmdate('c'),
        ));

        $table = self::table_name();
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table}
                 SET status = 'failed',
                     gateway_trace = %s,
                     updated_at = %s
                 WHERE id = %d AND status <> 'completed'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $merged_trace,
                gmdate('Y-m-d H:i:s'),
                (int) $tx->id
            )
        );
    }

    /**
     * Whitelist only safe reconciliation fields in gateway_trace (strips tokens, credentials, PII).
     */
    public static function sanitize_trace_payload(array $payload): array {
        $allowed = array(
            'status',
            'txnStatus',
            'debit_status',
            'debitStatus',
            'credit_status',
            'creditStatus',
            'txn_id',
            'validationTraceId',
            'txnDate',
            'txnAmount',
            'paymentRef',
            'billNumber',
            'merchantBillNo',
            'sessionNo',
            'sessionSrlNo',
            'nQrTxnId',
            'instructionId',
            'responseCode',
            'responseMessage',
            'channel',
            'ws_id',
            'message',
        );

        $clean = array();
        foreach ($allowed as $key) {
            if (array_key_exists($key, $payload) && is_scalar($payload[$key])) {
                $clean[$key] = (string) $payload[$key];
            }
        }
        return $clean;
    }

    /**
     * List recent transactions for Admin screen.
     *
     * @return array<int, object>
     */
    public static function get_recent(int $limit = 50): array {
        global $wpdb;
        $table = self::table_name();
        $limit = max(1, min(200, $limit));
        $rows  = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return is_array($rows) ? $rows : array();
    }

    /**
     * Merge JSON audit trail safely without storing raw secrets.
     */
    private static function merge_trace(?string $existing_json, array $addition): string {
        $existing = $existing_json ? json_decode($existing_json, true) : array();
        if (! is_array($existing)) {
            $existing = array();
        }
        $existing[] = $addition;
        return (string) wp_json_encode($existing);
    }
}
