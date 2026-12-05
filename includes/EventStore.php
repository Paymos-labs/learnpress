<?php

declare(strict_types=1);

namespace PaymosLearnPress;

defined('ABSPATH') || exit;

final class EventStore
{
    public static function table(): string
    {
        return Install::tableName('events');
    }

    public static function has(int $blogId, string $eventId): bool
    {
        global $wpdb;
        $table = self::table();
        $found = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$table} WHERE blog_id = %d AND event_id = %s LIMIT 1",
                $blogId,
                $eventId
            )
        );

        return $found !== null && $found !== false && $found !== '';
    }

    public static function record(int $blogId, string $eventId, string $eventType, string $invoiceId): bool
    {
        if (self::has($blogId, $eventId)) {
            return false;
        }

        global $wpdb;
        $inserted = $wpdb->insert(
            self::table(),
            [
                'blog_id' => $blogId,
                'event_id' => $eventId,
                'event_type' => $eventType,
                'invoice_id' => $invoiceId,
                'processed_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['%d', '%s', '%s', '%s', '%s']
        );

        return $inserted === 1;
    }
}
