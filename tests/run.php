<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

// Verify tests run strictly against the real scoped PHP SDK from PAYMOS_LP_TEST_PLUGIN_DIR.
$requiredScopedClasses = [
    \PaymosLearnPressVendor\Paymos\Client::class,
    \PaymosLearnPressVendor\Paymos\Http\MockTransport::class,
    \PaymosLearnPressVendor\Paymos\Http\HttpResponse::class,
    \PaymosLearnPressVendor\Paymos\Webhook\WebhookVerifier::class,
    \PaymosLearnPressVendor\Paymos\Plugin\WordPressEncryptedOption::class,
    \PaymosLearnPressVendor\Paymos\Plugin\WordPressOrderLock::class,
    \PaymosLearnPressVendor\Paymos\Plugin\CredentialSet::class,
    \PaymosLearnPressVendor\Paymos\Plugin\InvoiceReplacement::class,
    \PaymosLearnPressVendor\Paymos\Plugin\InvoiceReverseVerifier::class,
    \PaymosLearnPressVendor\Paymos\Plugin\AmountGuard::class,
    \PaymosLearnPressVendor\Paymos\Plugin\StatusMapper::class,
    \PaymosLearnPressVendor\Paymos\Plugin\VerifiedRefund::class,
];
foreach ($requiredScopedClasses as $scopedClass) {
    if (!class_exists($scopedClass)) {
        fwrite(STDERR, 'FAIL bootstrap: missing scoped SDK class ' . $scopedClass . PHP_EOL);
        exit(1);
    }
}

require_once __DIR__ . '/CredentialStoreTest.php';
require_once __DIR__ . '/CheckoutTest.php';
require_once __DIR__ . '/WebhookSettlementTest.php';
require_once __DIR__ . '/ReconcilerTest.php';
require_once __DIR__ . '/RefundControllerTest.php';

$tests = [
    'test_saving_credentials_strips_plaintext_secrets',
    'test_rejects_payout_key_and_cross_env_key',
    'test_fresh_checkout_creates_invoice_and_redirects',
    'test_reuses_active_invoice_and_replaces_when_order_changes',
    'test_checkout_blocks_cancelled_failed_and_manual_review_orders',
    'test_gateway_get_settings_does_not_recurse_when_admin_options_filter_is_hooked',
    'test_valid_paid_webhook_settles_and_deduplicates',
    'test_invalid_signature_amount_mismatch_and_paid_late',
    'test_nonpaid_and_regression_transitions',
    'test_superseded_attempt_webhooks_do_not_cancel_active_order',
    'test_sandbox_paid_webhook_blocked_when_gateway_is_live',
    'test_live_paid_webhook_held_when_gateway_is_sandbox',
    'test_webhook_rejects_missing_null_or_non_boolean_is_test',
    'test_r10_a4_08_non_transient_4xx_returns_200_while_transient_returns_503',
    'test_reconciler_settles_paid_order',
    'test_reconciler_skips_manual_review_and_rotates_unpaid_terminal_queue',
    'test_reconciler_blocks_sandbox_attempt_when_gateway_is_live',
    'test_reconciler_holds_live_attempt_when_gateway_is_sandbox',
    'test_reconciler_rejects_missing_or_non_boolean_is_test',
    'test_full_and_overpayment_refund_projection',
    'test_unauthorized_refund_blocked',
    'test_refund_deterministic_4xx_marks_failed_and_allows_retry',
    'test_superseded_manual_review_attempts_excluded_and_non_completed_orders_guarded_on_refund',
];

$passed = 0;
$failed = 0;

foreach ($tests as $testName) {
    if (!function_exists($testName)) {
        $failed++;
        fwrite(STDERR, 'FAIL ' . $testName . ': function not defined' . PHP_EOL);
        continue;
    }

    try {
        $testName();
        $passed++;
        echo 'PASS ' . $testName . PHP_EOL;
    } catch (\Throwable $e) {
        $failed++;
        fwrite(
            STDERR,
            'FAIL ' . $testName . ': ' . $e->getMessage()
            . ' [' . basename($e->getFile()) . ':' . $e->getLine() . ']' . PHP_EOL
        );
    }
}

echo 'SUMMARY passed=' . $passed . ' failed=' . $failed . ' total=' . count($tests) . PHP_EOL;

exit($failed === 0 && $passed === count($tests) ? 0 : 1);
