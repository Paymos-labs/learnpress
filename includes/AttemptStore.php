<?php

declare(strict_types=1);

namespace PaymosLearnPress;

use PaymosLearnPressVendor\Paymos\Plugin\WordPressOrderLock;

defined('ABSPATH') || exit;

final class AttemptStore
{
    public static function table(): string
    {
        return Install::tableName('attempts');
    }

    public static function lock(int $orderId): WordPressOrderLock
    {
        return new WordPressOrderLock('paymos-learnpress-order', $orderId);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function create(array $row): int
    {
        global $wpdb;
        $table = self::table();
        $now = gmdate('Y-m-d H:i:s');

        $data = [
            'blog_id' => isset($row['blog_id']) ? (int) $row['blog_id'] : self::currentBlogId(),
            'order_id' => isset($row['order_id']) ? (int) $row['order_id'] : 0,
            'generation' => isset($row['generation']) ? (int) $row['generation'] : 1,
            'environment' => isset($row['environment']) ? (string) $row['environment'] : '',
            'project_id' => isset($row['project_id']) ? (string) $row['project_id'] : '',
            'invoice_id' => isset($row['invoice_id']) ? (string) $row['invoice_id'] : '',
            'external_order_id' => isset($row['external_order_id']) ? (string) $row['external_order_id'] : '',
            'amount' => isset($row['amount']) ? (string) $row['amount'] : '',
            'currency' => isset($row['currency']) ? strtoupper(trim((string) $row['currency'])) : '',
            'checkout_url' => isset($row['checkout_url']) ? (string) $row['checkout_url'] : '',
            'status' => isset($row['status']) && (string) $row['status'] !== '' ? (string) $row['status'] : 'awaiting_client',
            'manual_review' => isset($row['manual_review']) ? (int) $row['manual_review'] : 0,
            'paid_late_noted' => isset($row['paid_late_noted']) ? (int) $row['paid_late_noted'] : 0,
            'created_at' => isset($row['created_at']) && (string) $row['created_at'] !== '' ? (string) $row['created_at'] : $now,
            'updated_at' => isset($row['updated_at']) && (string) $row['updated_at'] !== '' ? (string) $row['updated_at'] : $now,
        ];

        $formats = [
            '%d', '%d', '%d', '%s', '%s',
            '%s', '%s', '%s', '%s', '%s',
            '%s', '%d', '%d', '%s', '%s',
        ];

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom payment attempt table insert.
        $inserted = $wpdb->insert($table, $data, $formats);
        if ($inserted === false) {
            throw new \RuntimeException('Failed to insert Paymos LearnPress payment attempt.');
        }

        return (int) $wpdb->insert_id;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function findById(int $id): ?array
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom attempt table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id), self::arrayOutput());

        return is_array($row) ? self::normalizeRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function findByInvoiceId(int $blogId, string $invoiceId): ?array
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom attempt table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE blog_id = %d AND invoice_id = %s LIMIT 1", $blogId, $invoiceId), self::arrayOutput());

        return is_array($row) ? self::normalizeRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function findByExternalOrderId(int $blogId, string $externalOrderId): ?array
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom attempt table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE blog_id = %d AND external_order_id = %s LIMIT 1", $blogId, $externalOrderId), self::arrayOutput());

        return is_array($row) ? self::normalizeRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function latestForOrder(int $blogId, int $orderId): ?array
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom attempt table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE blog_id = %d AND order_id = %d ORDER BY generation DESC, id DESC LIMIT 1", $blogId, $orderId), self::arrayOutput());

        return is_array($row) ? self::normalizeRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function latestPaidForOrder(int $blogId, int $orderId): ?array
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom attempt table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE blog_id = %d AND order_id = %d AND manual_review = 0 AND status IN ('paid', 'paid_over') ORDER BY id DESC LIMIT 1", $blogId, $orderId), self::arrayOutput());

        return is_array($row) ? self::normalizeRow($row) : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listForOrder(int $blogId, int $orderId): array
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom attempt table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE blog_id = %d AND order_id = %d ORDER BY generation DESC, id DESC", $blogId, $orderId), self::arrayOutput());

        return is_array($rows) ? array_map([self::class, 'normalizeRow'], $rows) : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listPendingForReconcile(int $blogId, int $limit = 20): array
    {
        global $wpdb;
        $table = self::table();
        $safeLimit = max(1, min(200, $limit));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom attempt table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE blog_id = %d AND manual_review = 0 AND status IN ('awaiting_client', 'awaiting_payment', 'confirming', 'underpaid_waiting') ORDER BY updated_at ASC, id ASC LIMIT %d", $blogId, $safeLimit), self::arrayOutput());

        return is_array($rows) ? array_map([self::class, 'normalizeRow'], $rows) : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listUnpaidTerminalUnnoted(int $blogId, int $limit = 20, int $maxAgeDays = 30): array
    {
        global $wpdb;
        $table = self::table();
        $safeLimit = max(1, min(200, $limit));
        $cutoff = gmdate('Y-m-d H:i:s', time() - (max(1, $maxAgeDays) * 86400));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom attempt table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE blog_id = %d AND manual_review = 0 AND status IN ('expired', 'underpaid') AND paid_late_noted = 0 AND created_at >= %s ORDER BY updated_at ASC, id ASC LIMIT %d", $blogId, $cutoff, $safeLimit), self::arrayOutput());

        return is_array($rows) ? array_map([self::class, 'normalizeRow'], $rows) : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listSettledForAdmin(int $blogId, int $limit = 50): array
    {
        global $wpdb;
        $table = self::table();
        $safeLimit = max(1, min(200, $limit));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom attempt table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE blog_id = %d AND manual_review = 0 AND status IN ('paid', 'paid_over') ORDER BY id DESC LIMIT %d", $blogId, $safeLimit), self::arrayOutput());

        return is_array($rows) ? array_map([self::class, 'normalizeRow'], $rows) : [];
    }

    public static function nextGeneration(int $blogId, int $orderId): int
    {
        $latest = self::latestForOrder($blogId, $orderId);

        return $latest === null ? 1 : ((int) $latest['generation']) + 1;
    }

    public static function updateStatus(int $id, string $status): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom payment attempt table update.
        $updated = $wpdb->update(
            self::table(),
            [
                'status' => $status,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $id],
            ['%s', '%s'],
            ['%d']
        );

        return $updated !== false;
    }

    public static function markManualReview(int $id): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom payment attempt table update.
        $updated = $wpdb->update(
            self::table(),
            [
                'manual_review' => 1,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $id],
            ['%d', '%s'],
            ['%d']
        );

        return $updated !== false;
    }

    public static function markPaidLateNoted(int $id): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom payment attempt table update.
        $updated = $wpdb->update(
            self::table(),
            [
                'paid_late_noted' => 1,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $id],
            ['%d', '%s'],
            ['%d']
        );

        return $updated !== false;
    }

    public static function touchUpdatedAt(int $id, ?string $timestamp = null): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom payment attempt table update.
        $updated = $wpdb->update(
            self::table(),
            [
                'updated_at' => $timestamp !== null && trim($timestamp) !== '' ? trim($timestamp) : gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $id],
            ['%s'],
            ['%d']
        );

        return $updated !== false;
    }

    private static function arrayOutput(): string
    {
        return defined('ARRAY_A') ? (string) \ARRAY_A : 'ARRAY_A';
    }

    private static function currentBlogId(): int
    {
        return function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalizeRow(array $row): array
    {
        foreach (['id', 'blog_id', 'order_id', 'generation', 'manual_review', 'paid_late_noted'] as $intField) {
            if (array_key_exists($intField, $row)) {
                $row[$intField] = (int) $row[$intField];
            }
        }

        return $row;
    }
}
