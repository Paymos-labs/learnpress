<?php

declare(strict_types=1);

namespace PaymosLearnPress;

use PaymosLearnPressVendor\Paymos\Plugin\AmountGuard;
use PaymosLearnPressVendor\Paymos\Plugin\EnvironmentGuard;
use PaymosLearnPressVendor\Paymos\Plugin\StatusMapper;

defined('ABSPATH') || exit;

final class Reconciler
{
    public static function registerHooks(): void
    {
        if (function_exists('add_filter')) {
            add_filter('cron_schedules', [self::class, 'addSchedule']);
        }

        if (function_exists('add_action')) {
            add_action(Install::CRON_HOOK, [self::class, 'run']);
        }
    }

    /**
     * @param array<string, array<string, mixed>> $schedules
     * @return array<string, array<string, mixed>>
     */
    public static function addSchedule(array $schedules): array
    {
        $display = function_exists('__') && (!function_exists('did_action') || did_action('init'))
            ? (string) __('Every 5 Minutes (Paymos LearnPress)', 'paymos-stablecoin-payments-for-learnpress')
            : 'Every 5 Minutes (Paymos LearnPress)';

        $schedules[Install::CRON_SCHEDULE] = [
            'interval' => 300,
            'display' => $display,
        ];

        return $schedules;
    }

    public static function run(int $limit = 20): int
    {
        if (!Install::ready()) {
            return 0;
        }

        $blogId = self::currentBlogId();
        $safeLimit = max(1, min(200, $limit));

        $attempts = [];
        foreach (AttemptStore::listPendingForReconcile($blogId, $safeLimit) as $row) {
            $attempts[(int) $row['id']] = $row;
        }
        foreach (AttemptStore::listUnpaidTerminalUnnoted($blogId, $safeLimit) as $row) {
            $rowId = (int) $row['id'];
            if (!isset($attempts[$rowId])) {
                $attempts[$rowId] = $row;
            }
        }

        $processed = 0;

        foreach ($attempts as $attempt) {
            $attemptId = (int) $attempt['id'];
            $orderId = (int) $attempt['order_id'];
            $environment = isset($attempt['environment']) ? (string) $attempt['environment'] : '';

            $creds = CredentialStore::forEnvironment($environment, $blogId);
            if ($creds === null) {
                continue;
            }

            try {
                $lock = AttemptStore::lock($orderId);
                if (!$lock->acquire()) {
                    continue;
                }
            } catch (\Throwable $e) {
                continue;
            }

            try {
                $lock->assertOwned();

                $current = AttemptStore::findById($attemptId);
                if ($current === null) {
                    continue;
                }

                $currentStatus = strtolower(trim((string) $current['status']));
                $manualReview = (int) ($current['manual_review'] ?? 0) === 1;
                $isPending = !$manualReview && !StatusMapper::isFinalStatus($currentStatus);
                $isUnnotedTerminal = !$manualReview
                    && in_array($currentStatus, ['expired', 'underpaid'], true)
                    && (int) ($current['paid_late_noted'] ?? 0) === 0;

                if (!$isPending && !$isUnnotedTerminal) {
                    continue;
                }

                $client = CredentialStore::buildClient($creds);
                $invoice = $client->invoices()->get((string) $current['invoice_id']);

                if (!self::matchesAttempt($current, $invoice)) {
                    AttemptStore::markManualReview($attemptId);
                    continue;
                }

                if (!$isPending && empty($invoice['paid_late_at'])) {
                    AttemptStore::touchUpdatedAt($attemptId);
                    continue;
                }

                $lock->assertOwned();
                $activeEnv = CredentialStore::activeEnvironment();
                if (!EnvironmentGuard::isSettlementAllowed((string) $current['environment'], $activeEnv)) {
                    Settlement::applyInvoiceState($current, $invoice, null);
                    AttemptStore::touchUpdatedAt($attemptId);
                    continue;
                }

                Settlement::applyInvoiceState($current, $invoice, null);
                AttemptStore::touchUpdatedAt($attemptId);
                $processed++;
            } catch (\Throwable $e) {
                // Transient API or lock error: leave attempt for the next cron cycle.
                continue;
            } finally {
                $lock->release();
            }
        }

        return $processed;
    }

    /**
     * @param array<string, mixed> $attempt
     * @param mixed $invoice
     */
    private static function matchesAttempt(array $attempt, $invoice): bool
    {
        if (!is_array($invoice)) {
            return false;
        }

        if (!isset($invoice['invoice_id']) || !is_string($invoice['invoice_id'])
            || $invoice['invoice_id'] !== (string) $attempt['invoice_id']) {
            return false;
        }

        if (!isset($invoice['project_id']) || !is_string($invoice['project_id'])
            || $invoice['project_id'] !== (string) $attempt['project_id']) {
            return false;
        }

        $rawIsTest = array_key_exists('is_test', $invoice) ? $invoice['is_test'] : null;
        if (!EnvironmentGuard::matchesIsTest($rawIsTest, isset($attempt['environment']) ? $attempt['environment'] : '')) {
            return false;
        }

        if (!isset($invoice['order']) || !is_array($invoice['order'])) {
            return false;
        }

        $order = $invoice['order'];
        if (!isset($order['external_id']) || !is_string($order['external_id'])
            || $order['external_id'] !== (string) $attempt['external_order_id']) {
            return false;
        }

        if (!isset($order['amount']) || !is_scalar($order['amount'])
            || !AmountGuard::amountsEqual((string) $order['amount'], (string) $attempt['amount'])) {
            return false;
        }

        if (!isset($order['currency']) || !is_string($order['currency'])
            || strtoupper(trim($order['currency'])) !== strtoupper(trim((string) $attempt['currency']))) {
            return false;
        }

        return true;
    }

    private static function currentBlogId(): int
    {
        return function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1;
    }
}
