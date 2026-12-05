<?php

declare(strict_types=1);

namespace PaymosLearnPress;

defined('ABSPATH') || exit;

final class Install
{
    public const CRON_HOOK = 'paymos_learnpress_reconcile';
    public const CRON_SCHEDULE = 'paymos_learnpress_five_minutes';
    public const DB_VERSION = '1';
    public const DB_VERSION_OPTION = 'paymos_learnpress_db_version';

    /** @var array<string, string> */
    private const TABLE_SUFFIXES = [
        'attempts' => 'paymos_lp_attempts',
        'events' => 'paymos_lp_events',
        'refunds' => 'paymos_lp_refunds',
    ];

    public static function tableName(string $suffix): string
    {
        if (!isset(self::TABLE_SUFFIXES[$suffix])) {
            throw new \InvalidArgumentException('Unknown Paymos LearnPress table suffix: ' . $suffix);
        }

        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->prefix) || !is_string($wpdb->prefix)) {
            throw new \RuntimeException('WordPress database prefix is unavailable.');
        }

        $prefix = $wpdb->prefix;
        if (preg_match('/\A[A-Za-z0-9_]*\z/', $prefix) !== 1) {
            throw new \RuntimeException('WordPress database prefix is invalid.');
        }

        return $prefix . self::TABLE_SUFFIXES[$suffix];
    }

    public static function ready(): bool
    {
        return function_exists('get_option')
            && (string) get_option(self::DB_VERSION_OPTION, '') === self::DB_VERSION;
    }

    /**
     * @return array<string, string>
     */
    public static function schemaSql(): array
    {
        global $wpdb;
        $charsetCollate = (is_object($wpdb) && method_exists($wpdb, 'get_charset_collate'))
            ? (string) $wpdb->get_charset_collate()
            : '';

        $attempts = self::tableName('attempts');
        $events = self::tableName('events');
        $refunds = self::tableName('refunds');

        return [
            'attempts' => "CREATE TABLE {$attempts} (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    blog_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    generation INT UNSIGNED NOT NULL,
    environment VARCHAR(16) NOT NULL,
    project_id VARCHAR(64) NOT NULL,
    invoice_id VARCHAR(64) NOT NULL,
    external_order_id VARCHAR(128) NOT NULL,
    amount VARCHAR(64) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    checkout_url TEXT NOT NULL,
    status VARCHAR(32) NOT NULL,
    manual_review TINYINT(1) NOT NULL DEFAULT 0,
    paid_late_noted TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY uq_order_gen (blog_id, order_id, generation),
    UNIQUE KEY uq_invoice (blog_id, invoice_id),
    UNIQUE KEY uq_external (blog_id, external_order_id),
    KEY idx_status (blog_id, status)
) {$charsetCollate};",
            'events' => "CREATE TABLE {$events} (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    blog_id BIGINT UNSIGNED NOT NULL,
    event_id VARCHAR(128) NOT NULL,
    event_type VARCHAR(64) NOT NULL,
    invoice_id VARCHAR(64) NOT NULL,
    processed_at DATETIME NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY uq_event (blog_id, event_id)
) {$charsetCollate};",
            'refunds' => "CREATE TABLE {$refunds} (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    blog_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    environment VARCHAR(16) NOT NULL,
    project_id VARCHAR(64) NOT NULL,
    invoice_id VARCHAR(64) NOT NULL,
    mode VARCHAR(24) NOT NULL,
    external_order_id VARCHAR(128) NOT NULL,
    withdrawal_id VARCHAR(64) NOT NULL DEFAULT '',
    status VARCHAR(32) NOT NULL,
    amount VARCHAR(64) NOT NULL DEFAULT '',
    currency VARCHAR(16) NOT NULL DEFAULT '',
    projected TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY uq_ext (blog_id, external_order_id),
    KEY idx_order (blog_id, order_id)
) {$charsetCollate};",
        ];
    }

    public static function activate(bool $networkWide = false): void
    {
        if ($networkWide) {
            $message = function_exists('esc_html__')
                ? esc_html__('Activate Paymos Stablecoin Payments for LearnPress separately on each WordPress site.', 'paymos-stablecoin-payments-for-learnpress')
                : 'Activate Paymos Stablecoin Payments for LearnPress separately on each WordPress site.';
            if (function_exists('wp_die')) {
                wp_die($message);
            }
            throw new \RuntimeException($message);
        }

        if (!function_exists('dbDelta') && defined('ABSPATH')) {
            $upgradeFile = rtrim((string) ABSPATH, '/\\') . '/wp-admin/includes/upgrade.php';
            if (is_file($upgradeFile) && is_readable($upgradeFile)) {
                require_once $upgradeFile;
            }
        }

        if (function_exists('dbDelta')) {
            foreach (self::schemaSql() as $sql) {
                dbDelta($sql);
            }
        }

        if (function_exists('update_option')) {
            update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
        }

        self::scheduleCron();
    }

    public static function maybeUpgrade(): void
    {
        if (self::ready()) {
            self::scheduleCron();
            return;
        }

        if (function_exists('current_user_can') && !current_user_can('manage_options')) {
            return;
        }

        self::activate(false);
    }

    public static function deactivate(): void
    {
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
        }
    }

    public static function scheduleCron(): void
    {
        if (function_exists('wp_next_scheduled') && function_exists('wp_schedule_event')) {
            if (!wp_next_scheduled(self::CRON_HOOK)) {
                wp_schedule_event(time() + 300, self::CRON_SCHEDULE, self::CRON_HOOK);
            }
        }
    }
}
