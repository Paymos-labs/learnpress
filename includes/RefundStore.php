<?php

declare(strict_types=1);

namespace PaymosLearnPress;

defined('ABSPATH') || exit;

final class RefundStore
{
    public static function table(): string
    {
        return Install::tableName('refunds');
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
            'environment' => isset($row['environment']) ? (string) $row['environment'] : '',
            'project_id' => isset($row['project_id']) ? (string) $row['project_id'] : '',
            'invoice_id' => isset($row['invoice_id']) ? (string) $row['invoice_id'] : '',
            'mode' => isset($row['mode']) ? (string) $row['mode'] : '',
            'external_order_id' => isset($row['external_order_id']) ? (string) $row['external_order_id'] : '',
            'withdrawal_id' => isset($row['withdrawal_id']) ? (string) $row['withdrawal_id'] : '',
            'status' => isset($row['status']) && (string) $row['status'] !== '' ? self::normalizeStatus((string) $row['status']) : 'intent',
            'amount' => isset($row['amount']) ? (string) $row['amount'] : '',
            'currency' => isset($row['currency']) ? strtoupper(trim((string) $row['currency'])) : '',
            'projected' => isset($row['projected']) ? (int) $row['projected'] : 0,
            'created_at' => isset($row['created_at']) && (string) $row['created_at'] !== '' ? (string) $row['created_at'] : $now,
            'updated_at' => isset($row['updated_at']) && (string) $row['updated_at'] !== '' ? (string) $row['updated_at'] : $now,
        ];

        $formats = [
            '%d', '%d', '%s', '%s', '%s',
            '%s', '%s', '%s', '%s', '%s',
            '%s', '%d', '%s', '%s',
        ];

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom refund table insert.
        $inserted = $wpdb->insert($table, $data, $formats);
        if ($inserted === false) {
            throw new \RuntimeException('Failed to insert Paymos LearnPress refund record.');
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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom refund table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id), self::arrayOutput());

        return is_array($row) ? self::normalizeRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function findByExternalOrderId(int $blogId, string $externalOrderId): ?array
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom refund table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE blog_id = %d AND external_order_id = %s LIMIT 1", $blogId, $externalOrderId), self::arrayOutput());

        return is_array($row) ? self::normalizeRow($row) : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listForOrder(int $blogId, int $orderId): array
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom refund table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE blog_id = %d AND order_id = %d ORDER BY id DESC", $blogId, $orderId), self::arrayOutput());

        return is_array($rows) ? array_map([self::class, 'normalizeRow'], $rows) : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listRecent(int $blogId, int $limit = 50): array
    {
        global $wpdb;
        $table = self::table();
        $safeLimit = max(1, min(200, $limit));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom refund table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE blog_id = %d ORDER BY id DESC LIMIT %d", $blogId, $safeLimit), self::arrayOutput());

        return is_array($rows) ? array_map([self::class, 'normalizeRow'], $rows) : [];
    }

    public static function hasActiveOrCompleted(int $blogId, int $orderId, string $mode): bool
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom refund table identifier derives solely from $wpdb->prefix; uncached transactional read is required.
        $found = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE blog_id = %d AND order_id = %d AND mode = %s AND status IN ('intent', 'created', 'processing', 'completed') LIMIT 1", $blogId, $orderId, $mode));

        return $found !== null && $found !== false && $found !== '';
    }

    /**
     * @param array<string, mixed> $apiRefund
     */
    public static function updateFromApi(int $id, array $apiRefund): bool
    {
        global $wpdb;
        $fields = [
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
        $formats = ['%s'];

        if (isset($apiRefund['withdrawal_id']) && is_string($apiRefund['withdrawal_id']) && trim($apiRefund['withdrawal_id']) !== '') {
            $fields['withdrawal_id'] = trim($apiRefund['withdrawal_id']);
            $formats[] = '%s';
        }
        if (isset($apiRefund['status']) && is_string($apiRefund['status']) && trim($apiRefund['status']) !== '') {
            $fields['status'] = self::normalizeStatus($apiRefund['status']);
            $formats[] = '%s';
        }
        if (isset($apiRefund['amount']) && is_scalar($apiRefund['amount']) && trim((string) $apiRefund['amount']) !== '') {
            $fields['amount'] = trim((string) $apiRefund['amount']);
            $formats[] = '%s';
        }
        if (isset($apiRefund['currency']) && is_string($apiRefund['currency']) && trim($apiRefund['currency']) !== '') {
            $fields['currency'] = strtoupper(trim($apiRefund['currency']));
            $formats[] = '%s';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom refund table update.
        $updated = $wpdb->update(
            self::table(),
            $fields,
            ['id' => $id],
            $formats,
            ['%d']
        );

        return $updated !== false;
    }

    public static function updateStatus(int $id, string $status): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom refund table update.
        $updated = $wpdb->update(
            self::table(),
            [
                'status' => self::normalizeStatus($status),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $id],
            ['%s', '%s'],
            ['%d']
        );

        return $updated !== false;
    }

    public static function markProjected(int $id): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom refund table update.
        $updated = $wpdb->update(
            self::table(),
            [
                'projected' => 1,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $id],
            ['%d', '%s'],
            ['%d']
        );

        return $updated !== false;
    }

    private static function normalizeStatus(string $status): string
    {
        $normalized = strtolower(trim($status));
        switch ($normalized) {
            case 'intent':
                return 'intent';
            case 'created':
                return 'created';
            case 'processing':
            case 'signed':
            case 'pending_review':
            case 'cancelling':
                return 'processing';
            case 'completed':
                return 'completed';
            case 'failed':
                return 'failed';
            case 'cancelled':
                return 'cancelled';
            default:
                return $normalized !== '' ? $normalized : 'intent';
        }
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
        foreach (['id', 'blog_id', 'order_id', 'projected'] as $intField) {
            if (array_key_exists($intField, $row)) {
                $row[$intField] = (int) $row[$intField];
            }
        }

        return $row;
    }
}
