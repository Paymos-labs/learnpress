<?php

declare(strict_types=1);

namespace PaymosLearnPress;

use PaymosLearnPressVendor\Paymos\Plugin\AmountGuard;
use PaymosLearnPressVendor\Paymos\Plugin\EnvironmentGuard;
use PaymosLearnPressVendor\Paymos\Plugin\StatusMapper;

defined('ABSPATH') || exit;

final class Settlement
{
    /**
     * Apply a verified Paymos invoice state onto the bound LearnPress order.
     *
     * @param array<string, mixed> $attempt
     * @param array<string, mixed> $invoice
     */
    public static function applyInvoiceState(array $attempt, array $invoice, ?string $eventType = null): string
    {
        $attemptId = isset($attempt['id']) ? (int) $attempt['id'] : 0;
        if ($attemptId > 0) {
            $fresh = AttemptStore::findById($attemptId);
            if ($fresh !== null) {
                $attempt = $fresh;
            }
        }

        $orderId = isset($attempt['order_id']) ? (int) $attempt['order_id'] : 0;
        $order = $orderId > 0 ? self::getOrder($orderId) : null;
        if ($order === null) {
            return 'order_not_found';
        }

        $invoiceStatus = isset($invoice['status']) && is_string($invoice['status'])
            ? strtolower(trim($invoice['status']))
            : '';
        $invoiceId = isset($invoice['invoice_id']) && is_string($invoice['invoice_id']) && trim($invoice['invoice_id']) !== ''
            ? trim($invoice['invoice_id'])
            : (isset($attempt['invoice_id']) ? (string) $attempt['invoice_id'] : '');
        $attemptStatus = isset($attempt['status']) && is_string($attempt['status'])
            ? strtolower(trim($attempt['status']))
            : '';
        $normalizedEventType = $eventType !== null ? strtolower(trim($eventType)) : '';

        $action = StatusMapper::invoiceAction($normalizedEventType, $invoiceStatus);

        // Reconciler poll (no webhook event_type) with paid_late_at routes to idempotent late-payment note.
        if ($eventType === null && !empty($invoice['paid_late_at'])) {
            $action = StatusMapper::ACTION_NOTE_PAID_LATE;
        }

        $attemptEnv = isset($attempt['environment']) && is_string($attempt['environment'])
            ? $attempt['environment']
            : '';
        $activeEnv = CredentialStore::activeEnvironment();
        if (!EnvironmentGuard::isSettlementAllowed($attemptEnv, $activeEnv)) {
            if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
                if ((int) ($attempt['manual_review'] ?? 0) === 0) {
                    if ($attemptId > 0) {
                        AttemptStore::markManualReview($attemptId);
                    }
                    self::addOrderNote(
                        $order,
                        EnvironmentGuard::mismatchNote($invoiceId, $attemptEnv, $activeEnv)
                    );
                }

                return 'environment_mismatch';
            }

            return 'environment_mismatch_ignored';
        }

        if ($action === StatusMapper::ACTION_NOTE_PAID_LATE) {
            if ($attemptId > 0 && $invoiceStatus !== '' && $invoiceStatus !== $attemptStatus && StatusMapper::isFinalStatus($invoiceStatus)) {
                AttemptStore::updateStatus($attemptId, $invoiceStatus);
            }

            if ((int) ($attempt['paid_late_noted'] ?? 0) === 0) {
                if ($attemptId > 0) {
                    AttemptStore::markPaidLateNoted($attemptId);
                    AttemptStore::markManualReview($attemptId);
                }

                $lateAtSuffix = isset($invoice['paid_late_at']) && is_scalar($invoice['paid_late_at']) && (string) $invoice['paid_late_at'] !== ''
                    ? ' (paid_late_at: ' . (string) $invoice['paid_late_at'] . ')'
                    : '';

                self::addOrderNote(
                    $order,
                    'Paymos reported a late payment on closed invoice ' . $invoiceId
                    . ' (status: ' . ($invoiceStatus !== '' ? $invoiceStatus : $attemptStatus) . ')'
                    . $lateAtSuffix . '. Terminal order status was preserved; manual review required.'
                );

                return 'paid_late_noted';
            }

            return 'paid_late_already_noted';
        }

        // Protect active replacement orders from stale webhooks emitted for superseded attempts (R1).
        $blogId = isset($attempt['blog_id']) && (int) $attempt['blog_id'] > 0
            ? (int) $attempt['blog_id']
            : (function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1);
        $latest = $orderId > 0 ? AttemptStore::latestForOrder($blogId, $orderId) : null;
        if ($latest !== null && $attemptId > 0 && (int) $latest['id'] !== $attemptId) {
            if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
                if ($invoiceStatus !== '' && $invoiceStatus !== $attemptStatus) {
                    AttemptStore::updateStatus($attemptId, $invoiceStatus);
                }
                if ((int) ($attempt['manual_review'] ?? 0) === 0) {
                    AttemptStore::markManualReview($attemptId);
                    self::addOrderNote(
                        $order,
                        'Paymos reported payment on superseded invoice ' . $invoiceId
                        . ' while newer invoice ' . (string) $latest['invoice_id']
                        . ' is active for this order. Manual review required.'
                    );
                }

                return 'superseded_paid_manual_review';
            }

            if ($invoiceStatus !== '' && $invoiceStatus !== $attemptStatus && !StatusMapper::isFinalStatus($attemptStatus)) {
                AttemptStore::updateStatus($attemptId, $invoiceStatus);
            }

            return 'ignored_superseded';
        }

        // Guard against out-of-order redelivery or duplicate terminal cancel/fail mutations once finalized.
        if (StatusMapper::isFinalStatus($attemptStatus)
            && in_array($action, [
                StatusMapper::ACTION_CONFIRMING,
                StatusMapper::ACTION_AWAITING_PAYMENT,
                StatusMapper::ACTION_CANCEL_ORDER,
                StatusMapper::ACTION_FAIL_ORDER,
                StatusMapper::ACTION_IGNORE,
            ], true)) {
            return 'ignored_stale';
        }

        switch ($action) {
            case StatusMapper::ACTION_PAYMENT_COMPLETE:
                return self::applyPaymentComplete($order, $attempt, $invoice, $attemptId, $attemptStatus, $invoiceId, $invoiceStatus);

            case StatusMapper::ACTION_CONFIRMING:
                if (self::orderHasStatus($order, ['pending'])) {
                    $order->update_status('processing', false);
                    self::addOrderNote(
                        $order,
                        'Paymos detected an incoming payment for invoice ' . $invoiceId . ' and is awaiting blockchain confirmations.'
                    );
                }
                if ($attemptId > 0 && $invoiceStatus !== '' && $invoiceStatus !== $attemptStatus) {
                    AttemptStore::updateStatus($attemptId, $invoiceStatus);
                }

                return 'confirming';

            case StatusMapper::ACTION_AWAITING_PAYMENT:
                if (self::orderHasStatus($order, ['processing'])) {
                    $order->update_status('pending', false);
                    $detail = $invoiceStatus === 'underpaid_waiting'
                        ? 'partially paid and awaiting the remaining balance'
                        : 'awaiting payment';
                    self::addOrderNote(
                        $order,
                        'Paymos invoice ' . $invoiceId . ' is ' . $detail . '; order returned to pending.'
                    );
                }
                if ($attemptId > 0 && $invoiceStatus !== '' && $invoiceStatus !== $attemptStatus) {
                    AttemptStore::updateStatus($attemptId, $invoiceStatus);
                }

                return 'awaiting_payment';

            case StatusMapper::ACTION_CANCEL_ORDER:
                if (self::orderHasStatus($order, ['pending', 'processing'])) {
                    $order->update_status('cancelled', false);
                    self::addOrderNote(
                        $order,
                        'Paymos invoice ' . $invoiceId . ' closed with status "' . ($invoiceStatus !== '' ? $invoiceStatus : 'cancelled') . '". Order cancelled.'
                    );
                }
                if ($attemptId > 0 && $invoiceStatus !== '' && $invoiceStatus !== $attemptStatus) {
                    AttemptStore::updateStatus($attemptId, $invoiceStatus);
                }

                return 'cancelled';

            case StatusMapper::ACTION_FAIL_ORDER:
                if (self::orderHasStatus($order, ['pending', 'processing'])) {
                    $order->update_status('failed', false);
                    self::addOrderNote(
                        $order,
                        'Paymos invoice ' . $invoiceId . ' closed underpaid. Order marked failed.'
                    );
                }
                if ($attemptId > 0 && $invoiceStatus !== '' && $invoiceStatus !== $attemptStatus) {
                    AttemptStore::updateStatus($attemptId, $invoiceStatus);
                }

                return 'failed';

            default:
                if ($attemptId > 0 && $invoiceStatus !== '' && $invoiceStatus !== $attemptStatus && !StatusMapper::isFinalStatus($attemptStatus)) {
                    AttemptStore::updateStatus($attemptId, $invoiceStatus);
                }

                return 'ignored';
        }
    }

    /**
     * @param object $order
     * @param array<string, mixed> $attempt
     * @param array<string, mixed> $invoice
     */
    private static function applyPaymentComplete(
        $order,
        array $attempt,
        array $invoice,
        int $attemptId,
        string $attemptStatus,
        string $invoiceId,
        string $invoiceStatus
    ): string {
        $invoiceOrder = isset($invoice['order']) && is_array($invoice['order']) ? $invoice['order'] : [];
        $invoiceAmount = isset($invoiceOrder['amount']) && is_scalar($invoiceOrder['amount'])
            ? (string) $invoiceOrder['amount']
            : '';
        $invoiceCurrency = isset($invoiceOrder['currency']) && is_scalar($invoiceOrder['currency'])
            ? (string) $invoiceOrder['currency']
            : '';

        $liveAmount = Money::formatOrderTotal($order);
        $liveCurrency = method_exists($order, 'get_currency')
            ? Money::normalizeCurrency($order->get_currency())
            : null;
        $attemptAmount = isset($attempt['amount']) && is_scalar($attempt['amount'])
            ? (string) $attempt['amount']
            : '';
        $attemptCurrency = isset($attempt['currency']) && is_scalar($attempt['currency'])
            ? (string) $attempt['currency']
            : '';

        $safe = $liveAmount !== null
            && $liveCurrency !== null
            && AmountGuard::isSafeToComplete(
                $invoiceAmount,
                $invoiceCurrency,
                $liveAmount,
                $liveCurrency,
                $attemptAmount,
                $attemptCurrency
            );

        if (!$safe) {
            if ($attemptId > 0) {
                AttemptStore::markManualReview($attemptId);
            }
            $rawLiveAmount = $liveAmount !== null
                ? $liveAmount
                : (method_exists($order, 'get_total') ? (string) $order->get_total() : '');
            $rawLiveCurrency = $liveCurrency !== null
                ? $liveCurrency
                : (method_exists($order, 'get_currency') ? (string) $order->get_currency() : '');

            self::addOrderNote(
                $order,
                AmountGuard::mismatchSummary(
                    $invoiceAmount,
                    $invoiceCurrency,
                    $rawLiveAmount,
                    $rawLiveCurrency,
                    $attemptAmount,
                    $attemptCurrency
                )
            );

            return 'manual_review';
        }

        $targetAttemptStatus = $invoiceStatus !== '' ? $invoiceStatus : 'paid';

        if (self::orderHasStatus($order, ['completed', 'refunded'])) {
            if ($attemptId > 0 && $attemptStatus !== $targetAttemptStatus) {
                AttemptStore::updateStatus($attemptId, $targetAttemptStatus);
            }

            return 'already_settled';
        }

        if (!self::orderHasStatus($order, ['pending', 'processing'])) {
            if ($attemptId > 0) {
                AttemptStore::markManualReview($attemptId);
            }
            self::addOrderNote(
                $order,
                'Paymos verified payment for invoice ' . $invoiceId
                . ', but LearnPress order is in status "' . self::orderStatus($order)
                . '". Order was not completed; manual review required.'
            );

            return 'manual_review';
        }

        $order->payment_complete($invoiceId);

        if (!self::orderHasStatus($order, ['completed'])) {
            if ($attemptId > 0) {
                AttemptStore::markManualReview($attemptId);
            }
            self::addOrderNote(
                $order,
                'Paymos verified payment for invoice ' . $invoiceId
                . ', but LearnPress did not transition the order to completed. Manual review required.'
            );

            return 'manual_review';
        }

        $label = $targetAttemptStatus === 'paid_over' ? 'paid (overpaid)' : 'paid';
        self::addOrderNote(
            $order,
            'Paymos invoice ' . $invoiceId . ' verified ' . $label
            . ' (' . $invoiceAmount . ' ' . strtoupper(trim($invoiceCurrency)) . '). Order completed.'
        );

        if ($attemptId > 0) {
            AttemptStore::updateStatus($attemptId, $targetAttemptStatus);
        }

        return 'completed';
    }

    /**
     * @return object|null
     */
    private static function getOrder(int $orderId)
    {
        if (function_exists('learn_press_get_order')) {
            $order = learn_press_get_order($orderId);

            return is_object($order) ? $order : null;
        }

        if (class_exists('\LP_Order')) {
            $order = new \LP_Order($orderId);

            return is_object($order) && method_exists($order, 'get_id') && (int) $order->get_id() > 0 ? $order : null;
        }

        return null;
    }

    /**
     * @param object $order
     * @param array<int, string> $statuses
     */
    private static function orderHasStatus($order, array $statuses): bool
    {
        if (method_exists($order, 'has_status')) {
            return (bool) $order->has_status($statuses);
        }

        return in_array(self::orderStatus($order), $statuses, true);
    }

    /**
     * @param object $order
     */
    private static function orderStatus($order): string
    {
        if (!method_exists($order, 'get_status')) {
            return '';
        }

        $raw = strtolower(trim((string) $order->get_status()));

        return strncmp($raw, 'lp-', 3) === 0 ? substr($raw, 3) : $raw;
    }

    /**
     * @param object $order
     */
    private static function addOrderNote($order, string $note): void
    {
        if (is_object($order) && method_exists($order, 'add_note')) {
            $order->add_note($note);
        }
    }
}
