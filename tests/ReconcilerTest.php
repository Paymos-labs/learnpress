<?php

declare(strict_types=1);

use PaymosLearnPress\AttemptStore;
use PaymosLearnPress\Install;
use PaymosLearnPress\Reconciler;
use PaymosLearnPress\Settlement;

function test_reconciler_settles_paid_order(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');

    // Verify 5-minute WP-Cron schedule and hook registration.
    $schedules = apply_filters('cron_schedules', []);
    paymos_lp_assert(
        is_array($schedules) && isset($schedules[Install::CRON_SCHEDULE]),
        'Reconciler must register cron schedule ' . Install::CRON_SCHEDULE
    );
    paymos_lp_assert_same(300, (int) ($schedules[Install::CRON_SCHEDULE]['interval'] ?? 0), 'Cron schedule interval must be 300 seconds.');
    paymos_lp_assert(wp_next_scheduled(Install::CRON_HOOK) !== false, 'Install::activate() must schedule paymos_learnpress_reconcile.');

    // Part 1: Pending awaiting_payment order whose webhook was missed -> GET returns paid -> completes order.
    $paidOrder = paymos_lp_test_create_order(4001, '49.99', 'USD', LP_ORDER_PENDING);
    $paidInvId = 'inv_lp_rec_paid_001';
    $paidExtId = 'lp_4001_1_1234567890abcdef';

    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 4001,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $paidInvId,
        'external_order_id' => $paidExtId,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $paidInvId,
        'status' => 'awaiting_payment',
    ]);

    $transport1 = paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(200, [
            'invoice_id' => $paidInvId,
            'project_id' => $creds['project_id'],
            'status' => 'paid',
            'is_test' => false,
            'order' => [
                'external_id' => $paidExtId,
                'amount' => '49.99',
                'currency' => 'USD',
            ],
        ]),
    ]);

    Reconciler::run();

    paymos_lp_assert_same(1, count($transport1->requests()), 'Reconciler must poll GET /v1/invoices/{id} for the pending attempt.');
    paymos_lp_assert_same('GET', $transport1->requests()[0]['method'], 'Reconciler poll must use GET.');
    paymos_lp_assert_same('https://api.paymos.io/v1/invoices/' . $paidInvId, $transport1->requests()[0]['url'], 'Reconciler must poll exact invoice URL.');
    paymos_lp_assert_same(LP_ORDER_COMPLETED, $paidOrder->get_status(), 'Reconciler must complete the paid order.');
    paymos_lp_assert_same(1, $paidOrder->get_payment_complete_calls(), 'Reconciler must call payment_complete() once.');
    paymos_lp_assert_same($paidInvId, $paidOrder->get_meta('_transaction_id'), 'Reconciler must store invoice_id in _transaction_id.');

    $settledAttempt = AttemptStore::findByInvoiceId(1, $paidInvId);
    paymos_lp_assert_same('paid', $settledAttempt['status'] ?? null, 'Reconciler must update attempt status to paid.');

    // Also verify awaiting_client pending attempt settles when reconciled via WP-Cron action hook.
    $clientOrder = paymos_lp_test_create_order(4002, '25.00', 'USD', LP_ORDER_PENDING);
    $clientInvId = 'inv_lp_rec_paid_002';
    $clientExtId = 'lp_4002_1_abcdef1234567890';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 4002,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $clientInvId,
        'external_order_id' => $clientExtId,
        'amount' => '25',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $clientInvId,
        'status' => 'awaiting_client',
    ]);
    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(200, [
            'invoice_id' => $clientInvId,
            'project_id' => $creds['project_id'],
            'status' => 'paid',
            'is_test' => false,
            'order' => [
                'external_id' => $clientExtId,
                'amount' => '25.00',
                'currency' => 'USD',
            ],
        ]),
    ]);
    do_action(Install::CRON_HOOK);
    paymos_lp_assert_same(LP_ORDER_COMPLETED, $clientOrder->get_status(), 'WP-Cron hook must settle awaiting_client paid order.');

    // Part 2: Terminal expired invoice returns paid_late_at !== null -> idempotent note without changing cancelled status.
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');

    $lateOrder = paymos_lp_test_create_order(4003, '49.99', 'USD', LP_ORDER_CANCELLED);
    $lateInvId = 'inv_lp_rec_late_003';
    $lateExtId = 'lp_4003_1_fedcba0987654321';

    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 4003,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $lateInvId,
        'external_order_id' => $lateExtId,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $lateInvId,
        'status' => 'expired',
        'manual_review' => 0,
        'paid_late_noted' => 0,
    ]);

    $lateInvoiceApi = [
        'invoice_id' => $lateInvId,
        'project_id' => $creds['project_id'],
        'status' => 'expired',
        'is_test' => false,
        'paid_late_at' => time(),
        'order' => [
            'external_id' => $lateExtId,
            'amount' => '49.99',
            'currency' => 'USD',
        ],
    ];

    $transportLate = paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(200, $lateInvoiceApi),
    ]);

    Reconciler::run();

    paymos_lp_assert_same(1, count($transportLate->requests()), 'Reconciler must check unnoted expired attempt.');
    paymos_lp_assert_same(LP_ORDER_CANCELLED, $lateOrder->get_status(), 'Reconciler must preserve cancelled status on paid_late_at.');
    paymos_lp_assert_same(0, $lateOrder->get_payment_complete_calls(), 'Reconciler must never complete a paid_late expired order.');

    $notedAttempt = AttemptStore::findByInvoiceId(1, $lateInvId);
    paymos_lp_assert(is_array($notedAttempt), 'Expired attempt must still exist.');
    paymos_lp_assert_same(1, $notedAttempt['paid_late_noted'], 'Reconciler must mark paid_late_noted=1.');
    paymos_lp_assert_same(1, $notedAttempt['manual_review'], 'Reconciler must mark manual_review=1 on paid_late_at.');
    paymos_lp_assert_same(1, count($lateOrder->get_notes()), 'Reconciler must append exactly 1 late-payment note.');

    // Second run must issue 0 API calls (already paid_late_noted=1) and preserve single note.
    $emptyTransport = paymos_lp_test_use_mock_transport([]);
    Reconciler::run();
    paymos_lp_assert_same(0, count($emptyTransport->requests()), 'Already-noted expired attempt must not be re-polled.');
    paymos_lp_assert_same(1, count($lateOrder->get_notes()), 'Second reconciler run must not duplicate late-payment note.');

    // Even direct Settlement::applyInvoiceState() replay must remain idempotent on paid_late_noted=1.
    Settlement::applyInvoiceState($notedAttempt, $lateInvoiceApi, null);
    paymos_lp_assert_same(LP_ORDER_CANCELLED, $lateOrder->get_status(), 'Direct replay must preserve cancelled status.');
    paymos_lp_assert_same(1, count($lateOrder->get_notes()), 'Direct replay must not append duplicate late-payment note.');

    // Cross-environment and strict is_test reconciler regressions.
    test_reconciler_blocks_sandbox_attempt_when_gateway_is_live();
    test_reconciler_holds_live_attempt_when_gateway_is_sandbox();
    test_reconciler_rejects_missing_or_non_boolean_is_test();
}

function test_reconciler_skips_manual_review_and_rotates_unpaid_terminal_queue(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');

    // Part 1 (R3): Pending attempt flagged manual_review=1 (e.g. after AmountGuard drift) MUST NOT be re-polled or spam notes.
    $reviewOrder = paymos_lp_test_create_order(4101, '99.00', 'USD', LP_ORDER_PENDING);
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 4101,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => 'inv_lp_rec_mr_001',
        'external_order_id' => 'lp_4101_1_1111222233334444',
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/inv_lp_rec_mr_001',
        'status' => 'awaiting_payment',
        'manual_review' => 1,
    ]);

    $zeroTransport = paymos_lp_test_use_mock_transport([]);
    $count = Reconciler::run();
    paymos_lp_assert_same(0, $count, 'R3: manual_review=1 pending attempt must not be processed.');
    paymos_lp_assert_same(0, count($zeroTransport->requests()), 'R3: manual_review=1 pending attempt must issue 0 API calls.');
    paymos_lp_assert_same(0, count($reviewOrder->get_notes()), 'R3: manual_review=1 pending attempt must not append duplicate notes.');

    // Part 2 (R3): >20 expired attempts must rotate via touchUpdatedAt() and >30-day-old attempts must be skipped.
    $oldTimestamp = gmdate('Y-m-d H:i:s', time() - (45 * 86400));
    paymos_lp_test_create_order(4199, '49.99', 'USD', LP_ORDER_CANCELLED);
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 4199,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => 'inv_lp_ancient_45d',
        'external_order_id' => 'lp_4199_1_ancient000000001',
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/inv_lp_ancient_45d',
        'status' => 'expired',
        'manual_review' => 0,
        'paid_late_noted' => 0,
        'created_at' => $oldTimestamp,
        'updated_at' => $oldTimestamp,
    ]);

    $recentCreated = gmdate('Y-m-d H:i:s', time() - (2 * 86400));
    $staleUpdated = gmdate('Y-m-d H:i:s', time() - 600);
    $run1Responses = [];
    $targetOrder = null;

    for ($i = 1; $i <= 23; $i++) {
        $oid = 4200 + $i;
        $invId = sprintf('inv_lp_exp_%03d', $i);
        $extId = sprintf('lp_%d_1_000000000000%04d', $oid, $i);
        $ord = paymos_lp_test_create_order($oid, '49.99', 'USD', LP_ORDER_CANCELLED);
        if ($i === 23) {
            $targetOrder = $ord;
        }
        AttemptStore::create([
            'blog_id' => 1,
            'order_id' => $oid,
            'generation' => 1,
            'environment' => 'live',
            'project_id' => $creds['project_id'],
            'invoice_id' => $invId,
            'external_order_id' => $extId,
            'amount' => '49.99',
            'currency' => 'USD',
            'checkout_url' => 'https://checkout.paymos.io/invoice/' . $invId,
            'status' => 'expired',
            'manual_review' => 0,
            'paid_late_noted' => 0,
            'created_at' => $recentCreated,
            'updated_at' => $staleUpdated,
        ]);
        if ($i <= 20) {
            $run1Responses[] = paymos_lp_test_json_response(200, [
                'invoice_id' => $invId,
                'project_id' => $creds['project_id'],
                'status' => 'expired',
                'is_test' => false,
                'order' => [
                    'external_id' => $extId,
                    'amount' => '49.99',
                    'currency' => 'USD',
                ],
            ]);
        }
    }

    // Run 1 polls the first 20 recent expired attempts (skipping the 45-day-old row) and touches their updated_at.
    $transportRun1 = paymos_lp_test_use_mock_transport($run1Responses);
    Reconciler::run(20);
    paymos_lp_assert_same(20, count($transportRun1->requests()), 'Run 1 must poll exactly 20 recent expired attempts.');
    foreach ($transportRun1->requests() as $req) {
        paymos_lp_assert(
            strpos($req['url'], 'inv_lp_ancient_45d') === false,
            'R3: >30-day-old expired attempt must be excluded from paid_late polling.'
        );
    }
    $firstPolled = AttemptStore::findByInvoiceId(1, 'inv_lp_exp_001');
    paymos_lp_assert(
        is_array($firstPolled) && strcmp((string) $firstPolled['updated_at'], $staleUpdated) > 0,
        'R3: Polled expired attempt without paid_late_at must have updated_at touched for round-robin rotation.'
    );

    // Run 2 (limit=3) MUST reach attempts 21..23 instead of starving on 1..20!
    $run2Responses = [];
    for ($i = 21; $i <= 23; $i++) {
        $oid = 4200 + $i;
        $invId = sprintf('inv_lp_exp_%03d', $i);
        $extId = sprintf('lp_%d_1_000000000000%04d', $oid, $i);
        $payload = [
            'invoice_id' => $invId,
            'project_id' => $creds['project_id'],
            'status' => 'expired',
            'is_test' => false,
            'order' => [
                'external_id' => $extId,
                'amount' => '49.99',
                'currency' => 'USD',
            ],
        ];
        if ($i === 23) {
            $payload['paid_late_at'] = time();
        }
        $run2Responses[] = paymos_lp_test_json_response(200, $payload);
    }

    $transportRun2 = paymos_lp_test_use_mock_transport($run2Responses);
    $processedRun2 = Reconciler::run(3);
    paymos_lp_assert_same(3, count($transportRun2->requests()), 'Run 2 must poll attempts 21..23.');
    paymos_lp_assert_same('https://api.paymos.io/v1/invoices/inv_lp_exp_021', $transportRun2->requests()[0]['url'], 'Run 2 must start at attempt 21.');
    paymos_lp_assert_same('https://api.paymos.io/v1/invoices/inv_lp_exp_023', $transportRun2->requests()[2]['url'], 'Run 2 must reach attempt 23.');
    paymos_lp_assert_same(1, $processedRun2, 'Attempt 23 with paid_late_at must be processed.');

    $attempt23 = AttemptStore::findByInvoiceId(1, 'inv_lp_exp_023');
    paymos_lp_assert_same(1, $attempt23['paid_late_noted'] ?? null, 'Attempt 23 must be marked paid_late_noted=1.');
    paymos_lp_assert_same(1, $attempt23['manual_review'] ?? null, 'Attempt 23 must be marked manual_review=1.');
    paymos_lp_assert($targetOrder !== null && count($targetOrder->get_notes()) === 1, 'Attempt 23 order must receive 1 late-payment note.');
}

function test_reconciler_blocks_sandbox_attempt_when_gateway_is_live(): void
{
    paymos_lp_test_reset();
    $sandboxCreds = paymos_lp_test_seed_credentials('sandbox');

    $order = paymos_lp_test_create_order(4301, '49.99', 'USD', LP_ORDER_PENDING);
    $invoiceId = 'inv_lp_rec_sbx_live_001';
    $externalId = 'lp_4301_1_1111aaaa2222bbbb';

    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 4301,
        'generation' => 1,
        'environment' => 'sandbox',
        'project_id' => $sandboxCreds['project_id'],
        'invoice_id' => $invoiceId,
        'external_order_id' => $externalId,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $invoiceId,
        'status' => 'awaiting_payment',
    ]);

    // Merchant switches gateway to live while sandbox credentials remain stored.
    paymos_lp_test_seed_credentials('live');
    paymos_lp_assert_same('live', \PaymosLearnPress\CredentialStore::activeEnvironment(), 'Active environment must be live.');

    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(200, [
            'invoice_id' => $invoiceId,
            'project_id' => $sandboxCreds['project_id'],
            'status' => 'paid',
            'is_test' => true,
            'order' => [
                'external_id' => $externalId,
                'amount' => '49.99',
                'currency' => 'USD',
            ],
        ]),
    ]);

    $processed = Reconciler::run();

    paymos_lp_assert_same(0, $processed, 'Cross-env sandbox attempt must not count as settled.');
    paymos_lp_assert_same(0, $order->get_payment_complete_calls(), 'Reconciler must NEVER call payment_complete() for sandbox attempt in live mode.');
    paymos_lp_assert_same(LP_ORDER_PENDING, $order->get_status(), 'Reconciler must keep pending order uncompleted.');

    $attempt = AttemptStore::findByInvoiceId(1, $invoiceId);
    paymos_lp_assert(is_array($attempt), 'Attempt must still exist.');
    paymos_lp_assert_same(1, $attempt['manual_review'], 'Reconciler must mark cross-env paid attempt manual_review=1.');
    paymos_lp_assert_same(1, count($order->get_notes()), 'Reconciler must append one mismatch order note.');
    $note = $order->get_notes()[0];
    paymos_lp_assert_contains($invoiceId, $note, 'Mismatch note must reference invoice_id.');
    paymos_lp_assert_contains('sandbox', $note, 'Mismatch note must mention sandbox.');
    paymos_lp_assert_contains('live', $note, 'Mismatch note must mention live.');

    // Subsequent cron run must not re-poll the manual_review attempt or duplicate the note.
    $zeroTransport = paymos_lp_test_use_mock_transport([]);
    Reconciler::run();
    paymos_lp_assert_same(0, count($zeroTransport->requests()), 'Flagged manual_review attempt must not be re-polled.');
    paymos_lp_assert_same(1, count($order->get_notes()), 'Second reconciler run must not duplicate mismatch note.');
}

function test_reconciler_holds_live_attempt_when_gateway_is_sandbox(): void
{
    paymos_lp_test_reset();
    $liveCreds = paymos_lp_test_seed_credentials('live');

    $order = paymos_lp_test_create_order(4302, '80.00', 'USD', LP_ORDER_PENDING);
    $invoiceId = 'inv_lp_rec_live_sbx_001';
    $externalId = 'lp_4302_1_3333cccc4444dddd';

    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 4302,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $liveCreds['project_id'],
        'invoice_id' => $invoiceId,
        'external_order_id' => $externalId,
        'amount' => '80.00',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $invoiceId,
        'status' => 'awaiting_payment',
    ]);

    paymos_lp_test_seed_credentials('sandbox');
    paymos_lp_assert_same('sandbox', \PaymosLearnPress\CredentialStore::activeEnvironment(), 'Active environment must be sandbox.');

    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(200, [
            'invoice_id' => $invoiceId,
            'project_id' => $liveCreds['project_id'],
            'status' => 'paid',
            'is_test' => false,
            'order' => [
                'external_id' => $externalId,
                'amount' => '80.00',
                'currency' => 'USD',
            ],
        ]),
    ]);

    $processed = Reconciler::run();

    paymos_lp_assert_same(0, $processed, 'Live-in-sandbox attempt must not auto-settle.');
    paymos_lp_assert_same(0, $order->get_payment_complete_calls(), 'Reconciler must not call payment_complete() while gateway is sandbox.');
    paymos_lp_assert_same(LP_ORDER_PENDING, $order->get_status(), 'Live order must stay pending.');
    $attempt = AttemptStore::findByInvoiceId(1, $invoiceId);
    paymos_lp_assert_same(1, $attempt['manual_review'] ?? null, 'Live-in-sandbox paid attempt must be flagged manual_review=1.');
    paymos_lp_assert_same(1, count($order->get_notes()), 'Live-in-sandbox paid attempt must add one order note.');
    paymos_lp_assert_contains('live', $order->get_notes()[0], 'Note must mention live attempt environment.');
    paymos_lp_assert_contains('sandbox', $order->get_notes()[0], 'Note must mention sandbox active environment.');
}

function test_reconciler_rejects_missing_or_non_boolean_is_test(): void
{
    foreach (['missing' => '__omit__', 'null' => null, 'string_false' => 'false', 'int_zero' => 0] as $label => $badIsTest) {
        paymos_lp_test_reset();
        $liveCreds = paymos_lp_test_seed_credentials('live');

        $order = paymos_lp_test_create_order(4303, '49.99', 'USD', LP_ORDER_PENDING);
        $invoiceId = 'inv_lp_rec_istest_' . $label;
        $externalId = 'lp_4303_1_' . $label;

        AttemptStore::create([
            'blog_id' => 1,
            'order_id' => 4303,
            'generation' => 1,
            'environment' => 'live',
            'project_id' => $liveCreds['project_id'],
            'invoice_id' => $invoiceId,
            'external_order_id' => $externalId,
            'amount' => '49.99',
            'currency' => 'USD',
            'checkout_url' => 'https://checkout.paymos.io/invoice/' . $invoiceId,
            'status' => 'awaiting_payment',
        ]);

        $payload = [
            'invoice_id' => $invoiceId,
            'project_id' => $liveCreds['project_id'],
            'status' => 'paid',
            'order' => [
                'external_id' => $externalId,
                'amount' => '49.99',
                'currency' => 'USD',
            ],
        ];
        if ($badIsTest !== '__omit__') {
            $payload['is_test'] = $badIsTest;
        }

        paymos_lp_test_use_mock_transport([paymos_lp_test_json_response(200, $payload)]);
        $processed = Reconciler::run();

        paymos_lp_assert_same(0, $processed, 'Reconciler must reject invalid is_test (' . $label . ').');
        paymos_lp_assert_same(0, $order->get_payment_complete_calls(), 'Reconciler must never complete on invalid is_test (' . $label . ').');
        paymos_lp_assert_same(LP_ORDER_PENDING, $order->get_status(), 'Order must stay pending on invalid is_test (' . $label . ').');
        $attempt = AttemptStore::findByInvoiceId(1, $invoiceId);
        paymos_lp_assert_same(1, $attempt['manual_review'] ?? null, 'Invalid API snapshot is_test (' . $label . ') must flag manual_review=1.');
    }
}
