<?php

declare(strict_types=1);

use PaymosLearnPress\AttemptStore;
use PaymosLearnPress\EventStore;
use PaymosLearnPress\WebhookController;

/**
 * @param array<string, mixed> $dataOverrides
 */
function paymos_lp_test_build_webhook_payload(
    string $eventId,
    string $eventType,
    string $invoiceId,
    string $projectId,
    string $status,
    string $externalOrderId,
    string $amount,
    string $currency,
    bool $isTest = false,
    array $dataOverrides = []
): string {
    $data = array_merge([
        'invoice_id' => $invoiceId,
        'project_id' => $projectId,
        'status' => $status,
        'is_test' => $isTest,
        'order' => [
            'external_id' => $externalOrderId,
            'amount' => $amount,
            'currency' => $currency,
        ],
    ], $dataOverrides);

    $encoded = json_encode([
        'event_id' => $eventId,
        'event_type' => $eventType,
        'version' => 1,
        'occurred_at' => time(),
        'data' => $data,
    ], JSON_UNESCAPED_SLASHES);

    if (!is_string($encoded)) {
        throw new \RuntimeException('Failed to encode webhook payload.');
    }

    return $encoded;
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function paymos_lp_test_build_invoice_api_payload(
    string $invoiceId,
    string $projectId,
    string $status,
    string $externalOrderId,
    string $amount,
    string $currency,
    bool $isTest = false,
    array $overrides = []
): array {
    return array_merge([
        'invoice_id' => $invoiceId,
        'project_id' => $projectId,
        'status' => $status,
        'is_test' => $isTest,
        'order' => [
            'external_id' => $externalOrderId,
            'amount' => $amount,
            'currency' => $currency,
        ],
    ], $overrides);
}

function test_valid_paid_webhook_settles_and_deduplicates(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');

    $order = paymos_lp_test_create_order(3001, '49.99', 'USD', LP_ORDER_PENDING);
    $invoiceId = 'inv_lp_wh_paid_001';
    $externalId = 'lp_3001_1_aabbccdd11223344';

    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3001,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $invoiceId,
        'external_order_id' => $externalId,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $invoiceId,
        'status' => 'awaiting_payment',
    ]);

    $eventId = 'evt_lp_paid_001';
    $rawBody = paymos_lp_test_build_webhook_payload(
        $eventId,
        'invoice.paid',
        $invoiceId,
        $creds['project_id'],
        'paid',
        $externalId,
        '49.99',
        'USD',
        false
    );

    // Sign using dual-v1 rotation header (old secret first, active secret second).
    $signatureHeader = paymos_lp_test_sign_webhook(
        $rawBody,
        $creds['webhook_secret'],
        time(),
        'whsec_previous_rotated_secret_000'
    );
    paymos_lp_assert(substr_count($signatureHeader, ',v1=') === 2, 'Test signature must contain dual v1= rotation values.');

    $transport = paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(
            200,
            paymos_lp_test_build_invoice_api_payload(
                $invoiceId,
                $creds['project_id'],
                'paid',
                $externalId,
                '49.99',
                'USD',
                false
            )
        ),
    ]);

    $request = paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $rawBody, [
        'X-Webhook-Signature' => $signatureHeader,
        'X-Webhook-Id' => $eventId,
    ]);

    $response = WebhookController::handle($request);
    paymos_lp_assert_same(200, $response->get_status(), 'Valid paid webhook must return HTTP 200.');
    $data = $response->get_data();
    paymos_lp_assert_same('ok', is_array($data) ? ($data['status'] ?? null) : null, 'Valid paid webhook response must have status=ok.');

    paymos_lp_assert_same(LP_ORDER_COMPLETED, $order->get_status(), 'Paid webhook must complete the LearnPress order.');
    paymos_lp_assert_same(1, $order->get_payment_complete_calls(), 'payment_complete() must be called once.');
    paymos_lp_assert_same($invoiceId, $order->get_meta('_transaction_id'), '_transaction_id must be saved as invoice_id.');
    paymos_lp_assert_same(true, EventStore::has(1, $eventId), 'Processed event_id must be recorded in EventStore.');

    $updatedAttempt = AttemptStore::findByInvoiceId(1, $invoiceId);
    paymos_lp_assert(is_array($updatedAttempt), 'Attempt must still exist.');
    paymos_lp_assert_same('paid', $updatedAttempt['status'], 'Attempt status must be updated to paid.');

    $notesAfterFirst = $order->get_notes();
    paymos_lp_assert(count($notesAfterFirst) >= 1, 'Settlement must append an order note.');
    paymos_lp_assert_same(1, count($transport->requests()), 'Reverse API verification must perform 1 GET /v1/invoices/{id}.');
    paymos_lp_assert_same('GET', $transport->requests()[0]['method'], 'Reverse verification must be GET.');

    // Replay the exact same webhook event_id -> 200 duplicate, 0 extra API calls, 0 duplicate notes.
    $replayResponse = WebhookController::handle($request);
    paymos_lp_assert_same(200, $replayResponse->get_status(), 'Replayed webhook must return HTTP 200.');
    $replayData = $replayResponse->get_data();
    paymos_lp_assert_same('duplicate', is_array($replayData) ? ($replayData['status'] ?? null) : null, 'Replayed webhook must return status=duplicate.');
    paymos_lp_assert_same(1, count($transport->requests()), 'Replayed webhook must issue 0 additional Paymos API calls.');
    paymos_lp_assert_same(1, $order->get_payment_complete_calls(), 'Replayed webhook must not call payment_complete() again.');
    paymos_lp_assert_same(count($notesAfterFirst), count($order->get_notes()), 'Replayed webhook must not append duplicate notes.');

    // Also verify invoice.paid_over settles cleanly.
    $overOrder = paymos_lp_test_create_order(3002, '49.99', 'USD', LP_ORDER_PENDING);
    $overInvId = 'inv_lp_wh_paid_over_002';
    $overExtId = 'lp_3002_1_11223344aabbccdd';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3002,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $overInvId,
        'external_order_id' => $overExtId,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $overInvId,
        'status' => 'confirming',
    ]);
    $overBody = paymos_lp_test_build_webhook_payload(
        'evt_lp_paid_over_002',
        'invoice.paid_over',
        $overInvId,
        $creds['project_id'],
        'paid_over',
        $overExtId,
        '49.99',
        'USD',
        false
    );
    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(
            200,
            paymos_lp_test_build_invoice_api_payload(
                $overInvId,
                $creds['project_id'],
                'paid_over',
                $overExtId,
                '49.99',
                'USD',
                false
            )
        ),
    ]);
    $overReq = paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $overBody, [
        'X-Webhook-Signature' => paymos_lp_test_sign_webhook($overBody, $creds['webhook_secret']),
        'X-Webhook-Id' => 'evt_lp_paid_over_002',
    ]);
    $overRes = WebhookController::handle($overReq);
    paymos_lp_assert_same(200, $overRes->get_status(), 'invoice.paid_over must return HTTP 200.');
    paymos_lp_assert_same(LP_ORDER_COMPLETED, $overOrder->get_status(), 'invoice.paid_over must complete the order.');
    $overAttempt = AttemptStore::findByInvoiceId(1, $overInvId);
    paymos_lp_assert_same('paid_over', $overAttempt['status'] ?? null, 'Attempt status must record paid_over.');
}

function test_invalid_signature_amount_mismatch_and_paid_late(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');

    $order = paymos_lp_test_create_order(3101, '49.99', 'USD', LP_ORDER_PENDING);
    $invoiceId = 'inv_lp_wh_sec_001';
    $externalId = 'lp_3101_1_deadbeef00112233';

    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3101,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $invoiceId,
        'external_order_id' => $externalId,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $invoiceId,
        'status' => 'awaiting_payment',
    ]);

    $rawBody = paymos_lp_test_build_webhook_payload(
        'evt_lp_bad_sig_001',
        'invoice.paid',
        $invoiceId,
        $creds['project_id'],
        'paid',
        $externalId,
        '49.99',
        'USD',
        false
    );

    // (a) Missing, invalid, oversized signature -> HTTP 401; body > 65536 -> 413; mismatched X-Webhook-Id -> 400; lock busy -> 409.
    $zeroTransport = paymos_lp_test_use_mock_transport([]);

    $missingSigRes = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $rawBody, ['X-Webhook-Id' => 'evt_lp_bad_sig_001'])
    );
    paymos_lp_assert_same(401, $missingSigRes->get_status(), 'Missing X-Webhook-Signature must return HTTP 401.');

    $wrongSigRes = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $rawBody, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($rawBody, 'whsec_wrong_secret_999'),
            'X-Webhook-Id' => 'evt_lp_bad_sig_001',
        ])
    );
    paymos_lp_assert_same(401, $wrongSigRes->get_status(), 'Invalid X-Webhook-Signature must return HTTP 401.');

    $oversizedSigRes = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $rawBody, [
            'X-Webhook-Signature' => str_repeat('a', 769),
            'X-Webhook-Id' => 'evt_lp_bad_sig_001',
        ])
    );
    paymos_lp_assert_same(401, $oversizedSigRes->get_status(), 'X-Webhook-Signature > 768 bytes must return HTTP 401.');

    $oversizedBody = str_repeat('x', 65537);
    $oversizedBodyRes = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $oversizedBody, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($oversizedBody, $creds['webhook_secret']),
        ])
    );
    paymos_lp_assert_same(413, $oversizedBodyRes->get_status(), 'Payload > 65536 bytes must return HTTP 413.');

    $mismatchHeaderIdRes = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $rawBody, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($rawBody, $creds['webhook_secret']),
            'X-Webhook-Id' => 'evt_different_id_999',
        ])
    );
    paymos_lp_assert_same(400, $mismatchHeaderIdRes->get_status(), 'Mismatched X-Webhook-Id header must return HTTP 400.');

    paymos_lp_assert_same(LP_ORDER_PENDING, $order->get_status(), 'Invalid requests must not mutate order status.');
    paymos_lp_assert_same(0, $order->get_payment_complete_calls(), 'Invalid requests must never call payment_complete().');
    paymos_lp_assert_same(0, count($zeroTransport->requests()), 'Invalid requests must issue 0 outbound API calls.');

    // Lock contention -> HTTP 409 busy.
    $heldLock = AttemptStore::lock(3101);
    paymos_lp_assert_same(true, $heldLock->acquire(), 'Test must acquire per-order lock.');
    try {
        $busyRes = WebhookController::handle(
            paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $rawBody, [
                'X-Webhook-Signature' => paymos_lp_test_sign_webhook($rawBody, $creds['webhook_secret']),
                'X-Webhook-Id' => 'evt_lp_bad_sig_001',
            ])
        );
        paymos_lp_assert_same(409, $busyRes->get_status(), 'Contended per-order lock must return HTTP 409.');
    } finally {
        $heldLock->release();
    }

    // Reverse API project_id/is_test mismatch -> HTTP 200 manual_review + dedup committed (no 16h retry storm).
    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(
            200,
            paymos_lp_test_build_invoice_api_payload(
                $invoiceId,
                'prj_different_merchant_999',
                'paid',
                $externalId,
                '49.99',
                'USD',
                false
            )
        ),
    ]);
    $projMismatchReq = paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $rawBody, [
        'X-Webhook-Signature' => paymos_lp_test_sign_webhook($rawBody, $creds['webhook_secret']),
        'X-Webhook-Id' => 'evt_lp_bad_sig_001',
    ]);
    $projMismatchRes = WebhookController::handle($projMismatchReq);
    paymos_lp_assert_same(200, $projMismatchRes->get_status(), 'Reverse API project_id mismatch must return HTTP 200 manual_review.');
    $projMismatchData = $projMismatchRes->get_data();
    paymos_lp_assert_same('manual_review', is_array($projMismatchData) ? ($projMismatchData['status'] ?? null) : null, 'Reverse API mismatch must report status=manual_review.');
    paymos_lp_assert_same(LP_ORDER_PENDING, $order->get_status(), 'Reverse API mismatch must not mutate order.');
    paymos_lp_assert_same(true, EventStore::has(1, 'evt_lp_bad_sig_001'), 'Permanent reverse mismatch must commit event_id dedup.');
    $mismatchAttempt = AttemptStore::findByInvoiceId(1, $invoiceId);
    paymos_lp_assert_same(1, $mismatchAttempt['manual_review'] ?? null, 'Permanent reverse mismatch must set manual_review=1.');
    $projMismatchReplay = WebhookController::handle($projMismatchReq);
    paymos_lp_assert_same(200, $projMismatchReplay->get_status(), 'Replayed mismatch event must return HTTP 200.');
    paymos_lp_assert_same('duplicate', $projMismatchReplay->get_data()['status'] ?? null, 'Replayed mismatch event must deduplicate.');

    // (b) Live order total mutated to 99.00 while invoice + attempt snapshot are 49.99:
    // InvoiceReverseVerifier passes immutable snapshot; AmountGuard catches live drift -> manual_review=1, order stays pending!
    $order->set_total('99.00');
    $driftEventId = 'evt_lp_drift_001';
    $driftBody = paymos_lp_test_build_webhook_payload(
        $driftEventId,
        'invoice.paid',
        $invoiceId,
        $creds['project_id'],
        'paid',
        $externalId,
        '49.99',
        'USD',
        false
    );
    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(
            200,
            paymos_lp_test_build_invoice_api_payload(
                $invoiceId,
                $creds['project_id'],
                'paid',
                $externalId,
                '49.99',
                'USD',
                false
            )
        ),
    ]);

    $driftRes = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $driftBody, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($driftBody, $creds['webhook_secret']),
            'X-Webhook-Id' => $driftEventId,
        ])
    );
    paymos_lp_assert_same(200, $driftRes->get_status(), 'Live amount drift must be handled safely without retry storms (HTTP 200).');
    paymos_lp_assert_same(LP_ORDER_PENDING, $order->get_status(), 'AmountGuard drift must NEVER complete the LearnPress order.');
    paymos_lp_assert_same(0, $order->get_payment_complete_calls(), 'AmountGuard drift must NEVER invoke payment_complete().');

    $driftAttempt = AttemptStore::findByInvoiceId(1, $invoiceId);
    paymos_lp_assert(is_array($driftAttempt), 'Attempt must exist after drift check.');
    paymos_lp_assert_same(1, $driftAttempt['manual_review'], 'AmountGuard drift must set manual_review=1.');
    $driftNotes = implode("\n", $order->get_notes());
    paymos_lp_assert_contains('Manual review required', $driftNotes, 'AmountGuard drift must append AmountGuard::mismatchSummary().');
    paymos_lp_assert_contains('49.99', $driftNotes, 'Mismatch note must reference invoice snapshot amount 49.99.');
    paymos_lp_assert_contains('99', $driftNotes, 'Mismatch note must reference mutated live order amount 99.');

    // (c) invoice.paid_late (Paymos invoice.status = 'expired', LearnPress order already 'cancelled') delivered twice:
    // order stays 'cancelled', manual_review=1, paid_late_noted=1, late-payment note appended ONCE only!
    $lateOrder = paymos_lp_test_create_order(3102, '49.99', 'USD', LP_ORDER_CANCELLED);
    $lateInvId = 'inv_lp_wh_late_002';
    $lateExtId = 'lp_3102_1_cafebabe44556677';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3102,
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

    $paidLateAt = time();
    $lateBody1 = paymos_lp_test_build_webhook_payload(
        'evt_lp_late_001',
        'invoice.paid_late',
        $lateInvId,
        $creds['project_id'],
        'expired',
        $lateExtId,
        '49.99',
        'USD',
        false,
        ['paid_late_at' => $paidLateAt]
    );
    $lateBody2 = paymos_lp_test_build_webhook_payload(
        'evt_lp_late_002',
        'invoice.paid_late',
        $lateInvId,
        $creds['project_id'],
        'expired',
        $lateExtId,
        '49.99',
        'USD',
        false,
        ['paid_late_at' => $paidLateAt]
    );

    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(
            200,
            paymos_lp_test_build_invoice_api_payload(
                $lateInvId,
                $creds['project_id'],
                'expired',
                $lateExtId,
                '49.99',
                'USD',
                false,
                ['paid_late_at' => $paidLateAt]
            )
        ),
        paymos_lp_test_json_response(
            200,
            paymos_lp_test_build_invoice_api_payload(
                $lateInvId,
                $creds['project_id'],
                'expired',
                $lateExtId,
                '49.99',
                'USD',
                false,
                ['paid_late_at' => $paidLateAt]
            )
        ),
    ]);

    $lateRes1 = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $lateBody1, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($lateBody1, $creds['webhook_secret']),
            'X-Webhook-Id' => 'evt_lp_late_001',
        ])
    );
    paymos_lp_assert_same(200, $lateRes1->get_status(), 'First invoice.paid_late must return HTTP 200.');
    paymos_lp_assert_same(LP_ORDER_CANCELLED, $lateOrder->get_status(), 'invoice.paid_late must preserve cancelled terminal status.');
    paymos_lp_assert_same(0, $lateOrder->get_payment_complete_calls(), 'invoice.paid_late must never complete the order.');

    $lateAttempt1 = AttemptStore::findByInvoiceId(1, $lateInvId);
    paymos_lp_assert_same(1, $lateAttempt1['manual_review'] ?? null, 'invoice.paid_late must set manual_review=1.');
    paymos_lp_assert_same(1, $lateAttempt1['paid_late_noted'] ?? null, 'invoice.paid_late must set paid_late_noted=1.');
    paymos_lp_assert_same(1, count($lateOrder->get_notes()), 'First invoice.paid_late must append exactly 1 late-payment note.');

    // Second delivery with distinct event_id exercises paid_late_noted idempotency beyond EventStore dedup.
    $lateRes2 = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $lateBody2, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($lateBody2, $creds['webhook_secret']),
            'X-Webhook-Id' => 'evt_lp_late_002',
        ])
    );
    paymos_lp_assert_same(200, $lateRes2->get_status(), 'Second invoice.paid_late must return HTTP 200.');
    paymos_lp_assert_same(LP_ORDER_CANCELLED, $lateOrder->get_status(), 'Second invoice.paid_late must keep cancelled status.');
    paymos_lp_assert_same(1, count($lateOrder->get_notes()), 'Second invoice.paid_late must NOT duplicate the late-payment note.');

    // Execute cross-environment settlement isolation, strict is_test, and R10-A4-08 regressions.
    test_sandbox_paid_webhook_blocked_when_gateway_is_live();
    test_live_paid_webhook_held_when_gateway_is_sandbox();
    test_webhook_rejects_missing_null_or_non_boolean_is_test();
    test_r10_a4_08_non_transient_4xx_returns_200_while_transient_returns_503();
}

function test_nonpaid_and_regression_transitions(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');

    $sendEvent = static function (
        string $eventId,
        string $eventType,
        string $invoiceId,
        string $externalId,
        string $status
    ) use ($creds): WP_REST_Response {
        $rawBody = paymos_lp_test_build_webhook_payload(
            $eventId,
            $eventType,
            $invoiceId,
            $creds['project_id'],
            $status,
            $externalId,
            '49.99',
            'USD',
            false
        );
        paymos_lp_test_use_mock_transport([
            paymos_lp_test_json_response(
                200,
                paymos_lp_test_build_invoice_api_payload(
                    $invoiceId,
                    $creds['project_id'],
                    $status,
                    $externalId,
                    '49.99',
                    'USD',
                    false
                )
            ),
        ]);

        return WebhookController::handle(
            paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $rawBody, [
                'X-Webhook-Signature' => paymos_lp_test_sign_webhook($rawBody, $creds['webhook_secret']),
                'X-Webhook-Id' => $eventId,
            ])
        );
    };

    // Order #3201: confirming -> processing, awaiting_payment -> pending, confirming -> processing,
    // underpaid_waiting -> pending, expired -> cancelled, stale confirming -> ignored!
    $order1 = paymos_lp_test_create_order(3201, '49.99', 'USD', LP_ORDER_PENDING);
    $inv1 = 'inv_lp_tr_001';
    $ext1 = 'lp_3201_1_1111222233334444';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3201,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $inv1,
        'external_order_id' => $ext1,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $inv1,
        'status' => 'awaiting_client',
    ]);

    $res = $sendEvent('evt_tr_1', 'invoice.confirming', $inv1, $ext1, 'confirming');
    paymos_lp_assert_same(200, $res->get_status(), 'invoice.confirming must return 200.');
    paymos_lp_assert_same(LP_ORDER_PROCESSING, $order1->get_status(), 'invoice.confirming must move pending order to processing.');

    $res = $sendEvent('evt_tr_2', 'invoice.awaiting_payment', $inv1, $ext1, 'awaiting_payment');
    paymos_lp_assert_same(200, $res->get_status(), 'invoice.awaiting_payment must return 200.');
    paymos_lp_assert_same(LP_ORDER_PENDING, $order1->get_status(), 'invoice.awaiting_payment regression must move processing order back to pending.');

    $res = $sendEvent('evt_tr_3', 'invoice.confirming', $inv1, $ext1, 'confirming');
    paymos_lp_assert_same(200, $res->get_status(), 'Second invoice.confirming must return 200.');
    paymos_lp_assert_same(LP_ORDER_PROCESSING, $order1->get_status(), 'Order must move back to processing on confirming.');

    $res = $sendEvent('evt_tr_4', 'invoice.underpaid_waiting', $inv1, $ext1, 'underpaid_waiting');
    paymos_lp_assert_same(200, $res->get_status(), 'invoice.underpaid_waiting must return 200.');
    paymos_lp_assert_same(LP_ORDER_PENDING, $order1->get_status(), 'invoice.underpaid_waiting must map to pending (StatusMapper::ACTION_AWAITING_PAYMENT).');

    $res = $sendEvent('evt_tr_5', 'invoice.expired', $inv1, $ext1, 'expired');
    paymos_lp_assert_same(200, $res->get_status(), 'invoice.expired must return 200.');
    paymos_lp_assert_same(LP_ORDER_CANCELLED, $order1->get_status(), 'invoice.expired must cancel the unpaid order.');
    paymos_lp_assert_same('expired', AttemptStore::findByInvoiceId(1, $inv1)['status'] ?? null, 'Attempt status must record expired.');

    // Out-of-order stale confirming redelivered after terminal expired must be ignored without reopening order.
    $notesBeforeStale = count($order1->get_notes());
    $res = $sendEvent('evt_tr_6_stale', 'invoice.confirming', $inv1, $ext1, 'confirming');
    paymos_lp_assert_same(200, $res->get_status(), 'Stale post-terminal confirming must be safely acknowledged with 200.');
    paymos_lp_assert_same(LP_ORDER_CANCELLED, $order1->get_status(), 'Stale confirming after terminal expired must NOT reopen cancelled order.');
    paymos_lp_assert_same('expired', AttemptStore::findByInvoiceId(1, $inv1)['status'] ?? null, 'Terminal expired attempt status must not regress to confirming.');
    paymos_lp_assert_same($notesBeforeStale, count($order1->get_notes()), 'Ignored stale post-terminal event must not append status-change notes.');

    // Order #3202: invoice.cancelled -> cancelled.
    $order2 = paymos_lp_test_create_order(3202, '49.99', 'USD', LP_ORDER_PENDING);
    $inv2 = 'inv_lp_tr_002';
    $ext2 = 'lp_3202_1_5555666677778888';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3202,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $inv2,
        'external_order_id' => $ext2,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $inv2,
        'status' => 'awaiting_client',
    ]);

    $res = $sendEvent('evt_tr_7', 'invoice.cancelled', $inv2, $ext2, 'cancelled');
    paymos_lp_assert_same(200, $res->get_status(), 'invoice.cancelled must return 200.');
    paymos_lp_assert_same(LP_ORDER_CANCELLED, $order2->get_status(), 'invoice.cancelled must transition order to cancelled.');

    // Order #3203: invoice.underpaid -> failed.
    $order3 = paymos_lp_test_create_order(3203, '49.99', 'USD', LP_ORDER_PROCESSING);
    $inv3 = 'inv_lp_tr_003';
    $ext3 = 'lp_3203_1_9999aaaabbbbcccc';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3203,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $inv3,
        'external_order_id' => $ext3,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $inv3,
        'status' => 'confirming',
    ]);

    $res = $sendEvent('evt_tr_8', 'invoice.underpaid', $inv3, $ext3, 'underpaid');
    paymos_lp_assert_same(200, $res->get_status(), 'invoice.underpaid must return 200.');
    paymos_lp_assert_same(LP_ORDER_FAILED, $order3->get_status(), 'invoice.underpaid must transition order to failed.');
}

function test_superseded_attempt_webhooks_do_not_cancel_active_order(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');
    $gateway = new \PaymosLearnPress\Gateway();

    // Order #3301: create Gen-1 inv_1 (49.99), then replace with Gen-2 inv_2 (59.99).
    $order = paymos_lp_test_create_order(3301, '49.99', 'USD', LP_ORDER_PENDING);
    $inv1 = 'inv_lp_sup_001';
    $inv2 = 'inv_lp_sup_002';

    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(200, [
            'invoice_id' => $inv1,
            'project_id' => $creds['project_id'],
            'status' => 'awaiting_client',
            'is_test' => false,
            'payment_url' => 'https://checkout.paymos.io/invoice/' . $inv1,
        ]),
    ]);
    $res1 = $gateway->process_payment(3301);
    paymos_lp_assert_same('success', $res1['result'] ?? null, 'Gen-1 checkout must succeed.');
    $attempt1 = AttemptStore::findByInvoiceId(1, $inv1);
    paymos_lp_assert(is_array($attempt1), 'Gen-1 attempt must exist.');

    $order->set_total('59.99');
    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(200, [
            'invoice_id' => $inv1,
            'status' => 'cancelled',
        ]),
        paymos_lp_test_json_response(200, [
            'invoice_id' => $inv2,
            'project_id' => $creds['project_id'],
            'status' => 'awaiting_client',
            'is_test' => false,
            'payment_url' => 'https://checkout.paymos.io/invoice/' . $inv2,
        ]),
    ]);
    $res2 = $gateway->process_payment(3301);
    paymos_lp_assert_same('success', $res2['result'] ?? null, 'Gen-2 replacement checkout must succeed.');
    $attempt2 = AttemptStore::findByInvoiceId(1, $inv2);
    paymos_lp_assert(is_array($attempt2), 'Gen-2 attempt must exist.');

    // Paymos delivers invoice.cancelled webhook for superseded Gen-1 inv_1.
    $cancelBody = paymos_lp_test_build_webhook_payload(
        'evt_sup_cancel_1',
        'invoice.cancelled',
        $inv1,
        $creds['project_id'],
        'cancelled',
        (string) $attempt1['external_order_id'],
        '49.99',
        'USD',
        false
    );
    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(
            200,
            paymos_lp_test_build_invoice_api_payload(
                $inv1,
                $creds['project_id'],
                'cancelled',
                (string) $attempt1['external_order_id'],
                '49.99',
                'USD',
                false
            )
        ),
    ]);
    $cancelRes = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $cancelBody, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($cancelBody, $creds['webhook_secret']),
            'X-Webhook-Id' => 'evt_sup_cancel_1',
        ])
    );
    paymos_lp_assert_same(200, $cancelRes->get_status(), 'Superseded invoice.cancelled webhook must be acknowledged with 200.');
    paymos_lp_assert_same(
        LP_ORDER_PENDING,
        $order->get_status(),
        'R1: invoice.cancelled from superseded Gen-1 attempt MUST NOT cancel the active Gen-2 pending order.'
    );

    // Customer now pays active Gen-2 inv_2 -> must settle cleanly to completed!
    $paidBody = paymos_lp_test_build_webhook_payload(
        'evt_sup_paid_2',
        'invoice.paid',
        $inv2,
        $creds['project_id'],
        'paid',
        (string) $attempt2['external_order_id'],
        '59.99',
        'USD',
        false
    );
    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(
            200,
            paymos_lp_test_build_invoice_api_payload(
                $inv2,
                $creds['project_id'],
                'paid',
                (string) $attempt2['external_order_id'],
                '59.99',
                'USD',
                false
            )
        ),
    ]);
    $paidRes = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $paidBody, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($paidBody, $creds['webhook_secret']),
            'X-Webhook-Id' => 'evt_sup_paid_2',
        ])
    );
    paymos_lp_assert_same(200, $paidRes->get_status(), 'Active Gen-2 invoice.paid must return 200.');
    paymos_lp_assert_same(LP_ORDER_COMPLETED, $order->get_status(), 'Active Gen-2 invoice.paid must complete the order.');
    paymos_lp_assert_same(1, $order->get_payment_complete_calls(), 'payment_complete() must be called once for Gen-2.');
    paymos_lp_assert_same($inv2, $order->get_meta('_transaction_id'), '_transaction_id must be Gen-2 invoice_id.');

    // Order #3302: unexpected invoice.paid on a superseded Gen-1 attempt routes to manual_review without completing.
    $order2 = paymos_lp_test_create_order(3302, '49.99', 'USD', LP_ORDER_PENDING);
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3302,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => 'inv_lp_sup_old',
        'external_order_id' => 'lp_3302_1_1111111122222222',
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/inv_lp_sup_old',
        'status' => 'cancelled',
    ]);
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3302,
        'generation' => 2,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => 'inv_lp_sup_new',
        'external_order_id' => 'lp_3302_2_3333333344444444',
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/inv_lp_sup_new',
        'status' => 'awaiting_client',
    ]);

    $supPaidBody = paymos_lp_test_build_webhook_payload(
        'evt_sup_unexpected_paid_1',
        'invoice.paid',
        'inv_lp_sup_old',
        $creds['project_id'],
        'paid',
        'lp_3302_1_1111111122222222',
        '49.99',
        'USD',
        false
    );
    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(
            200,
            paymos_lp_test_build_invoice_api_payload(
                'inv_lp_sup_old',
                $creds['project_id'],
                'paid',
                'lp_3302_1_1111111122222222',
                '49.99',
                'USD',
                false
            )
        ),
    ]);
    $supPaidRes = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $supPaidBody, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($supPaidBody, $creds['webhook_secret']),
            'X-Webhook-Id' => 'evt_sup_unexpected_paid_1',
        ])
    );
    paymos_lp_assert_same(200, $supPaidRes->get_status(), 'Unexpected paid on superseded attempt must acknowledge with 200.');
    paymos_lp_assert_same(LP_ORDER_PENDING, $order2->get_status(), 'Superseded paid must NOT auto-complete the order.');
    paymos_lp_assert_same(0, $order2->get_payment_complete_calls(), 'Superseded paid must NOT call payment_complete().');
    $oldAttempt = AttemptStore::findByInvoiceId(1, 'inv_lp_sup_old');
    paymos_lp_assert_same(1, $oldAttempt['manual_review'] ?? null, 'Superseded paid must set manual_review=1.');
    paymos_lp_assert_same(1, count($order2->get_notes()), 'Superseded paid must append a manual-review note.');
}

function test_sandbox_paid_webhook_blocked_when_gateway_is_live(): void
{
    paymos_lp_test_reset();
    $sandboxCreds = paymos_lp_test_seed_credentials('sandbox');

    $order = paymos_lp_test_create_order(3401, '49.99', 'USD', LP_ORDER_PENDING);
    $invoiceId = 'inv_lp_cross_sbx_001';
    $externalId = 'lp_3401_1_a1b2c3d4e5f60718';

    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3401,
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

    // Merchant switches gateway to live while retaining sandbox credentials.
    paymos_lp_test_seed_credentials('live');
    paymos_lp_assert_same('live', \PaymosLearnPress\CredentialStore::activeEnvironment(), 'Gateway must be switched to live.');

    $body1 = paymos_lp_test_build_webhook_payload(
        'evt_lp_sbx_in_live_001',
        'invoice.paid',
        $invoiceId,
        $sandboxCreds['project_id'],
        'paid',
        $externalId,
        '49.99',
        'USD',
        true
    );
    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(
            200,
            paymos_lp_test_build_invoice_api_payload(
                $invoiceId,
                $sandboxCreds['project_id'],
                'paid',
                $externalId,
                '49.99',
                'USD',
                true
            )
        ),
    ]);

    $res1 = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $body1, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($body1, $sandboxCreds['webhook_secret']),
            'X-Webhook-Id' => 'evt_lp_sbx_in_live_001',
        ])
    );

    paymos_lp_assert_same(200, $res1->get_status(), 'Sandbox-in-live mismatch must return non-5xx HTTP 200.');
    $data1 = $res1->get_data();
    paymos_lp_assert_same('environment_mismatch', is_array($data1) ? ($data1['status'] ?? null) : null, 'Sandbox-in-live mismatch must report status=environment_mismatch.');
    paymos_lp_assert_same(0, $order->get_payment_complete_calls(), 'Sandbox webhook in live mode must NEVER call payment_complete().');
    paymos_lp_assert_same(LP_ORDER_PENDING, $order->get_status(), 'Sandbox webhook in live mode must keep order pending.');

    $attempt = AttemptStore::findByInvoiceId(1, $invoiceId);
    paymos_lp_assert(is_array($attempt), 'Attempt must still exist.');
    paymos_lp_assert_same(1, $attempt['manual_review'], 'Sandbox-in-live paid mismatch must set manual_review=1.');
    paymos_lp_assert_same(1, count($order->get_notes()), 'Sandbox-in-live paid mismatch must append one order note.');
    $note = $order->get_notes()[0];
    paymos_lp_assert_contains($invoiceId, $note, 'Mismatch note must reference invoice_id.');
    paymos_lp_assert_contains('sandbox', $note, 'Mismatch note must mention sandbox environment.');
    paymos_lp_assert_contains('live', $note, 'Mismatch note must mention live active environment.');

    // Second distinct event for the same sandbox invoice (paid_over) must NOT duplicate the note or complete the order.
    $body2 = paymos_lp_test_build_webhook_payload(
        'evt_lp_sbx_in_live_002',
        'invoice.paid_over',
        $invoiceId,
        $sandboxCreds['project_id'],
        'paid_over',
        $externalId,
        '49.99',
        'USD',
        true
    );
    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(
            200,
            paymos_lp_test_build_invoice_api_payload(
                $invoiceId,
                $sandboxCreds['project_id'],
                'paid_over',
                $externalId,
                '49.99',
                'USD',
                true
            )
        ),
    ]);
    $res2 = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $body2, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($body2, $sandboxCreds['webhook_secret']),
            'X-Webhook-Id' => 'evt_lp_sbx_in_live_002',
        ])
    );
    paymos_lp_assert_same(200, $res2->get_status(), 'Repeated cross-env paid_over must return HTTP 200.');
    paymos_lp_assert_same(0, $order->get_payment_complete_calls(), 'Repeated cross-env paid_over must never call payment_complete().');
    paymos_lp_assert_same(LP_ORDER_PENDING, $order->get_status(), 'Order must stay pending.');
    paymos_lp_assert_same(1, count($order->get_notes()), 'Mismatch note must remain idempotent across deliveries.');

    // Non-paid sandbox events (confirming / expired / underpaid) while gateway is live must NOT mutate order status.
    $nonPaidOrder = paymos_lp_test_create_order(3402, '49.99', 'USD', LP_ORDER_PENDING);
    $nonPaidInv = 'inv_lp_cross_sbx_002';
    $nonPaidExt = 'lp_3402_1_b2c3d4e5f6071829';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3402,
        'generation' => 1,
        'environment' => 'sandbox',
        'project_id' => $sandboxCreds['project_id'],
        'invoice_id' => $nonPaidInv,
        'external_order_id' => $nonPaidExt,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $nonPaidInv,
        'status' => 'awaiting_payment',
    ]);
    foreach ([
        ['evt_lp_sbx_np_1', 'invoice.confirming', 'confirming'],
        ['evt_lp_sbx_np_2', 'invoice.expired', 'expired'],
        ['evt_lp_sbx_np_3', 'invoice.underpaid', 'underpaid'],
    ] as [$evId, $evType, $evStatus]) {
        $npBody = paymos_lp_test_build_webhook_payload(
            $evId,
            $evType,
            $nonPaidInv,
            $sandboxCreds['project_id'],
            $evStatus,
            $nonPaidExt,
            '49.99',
            'USD',
            true
        );
        paymos_lp_test_use_mock_transport([
            paymos_lp_test_json_response(
                200,
                paymos_lp_test_build_invoice_api_payload(
                    $nonPaidInv,
                    $sandboxCreds['project_id'],
                    $evStatus,
                    $nonPaidExt,
                    '49.99',
                    'USD',
                    true
                )
            ),
        ]);
        $npRes = WebhookController::handle(
            paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $npBody, [
                'X-Webhook-Signature' => paymos_lp_test_sign_webhook($npBody, $sandboxCreds['webhook_secret']),
                'X-Webhook-Id' => $evId,
            ])
        );
        paymos_lp_assert_same(200, $npRes->get_status(), 'Cross-env non-paid event must return HTTP 200.');
        paymos_lp_assert_same(LP_ORDER_PENDING, $nonPaidOrder->get_status(), 'Cross-env ' . $evType . ' must not mutate order status.');
        paymos_lp_assert_same(0, count($nonPaidOrder->get_status_transitions()), 'Cross-env ' . $evType . ' must trigger zero status transitions.');
    }
}

function test_live_paid_webhook_held_when_gateway_is_sandbox(): void
{
    paymos_lp_test_reset();
    $liveCreds = paymos_lp_test_seed_credentials('live');

    $order = paymos_lp_test_create_order(3403, '75.00', 'USD', LP_ORDER_PENDING);
    $invoiceId = 'inv_lp_cross_live_001';
    $externalId = 'lp_3403_1_c3d4e5f60718293a';

    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3403,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $liveCreds['project_id'],
        'invoice_id' => $invoiceId,
        'external_order_id' => $externalId,
        'amount' => '75.00',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $invoiceId,
        'status' => 'awaiting_payment',
    ]);

    // Merchant switches active environment to sandbox temporarily.
    paymos_lp_test_seed_credentials('sandbox');
    paymos_lp_assert_same('sandbox', \PaymosLearnPress\CredentialStore::activeEnvironment(), 'Gateway must be switched to sandbox.');

    $body = paymos_lp_test_build_webhook_payload(
        'evt_lp_live_in_sbx_001',
        'invoice.paid',
        $invoiceId,
        $liveCreds['project_id'],
        'paid',
        $externalId,
        '75.00',
        'USD',
        false
    );
    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(
            200,
            paymos_lp_test_build_invoice_api_payload(
                $invoiceId,
                $liveCreds['project_id'],
                'paid',
                $externalId,
                '75.00',
                'USD',
                false
            )
        ),
    ]);

    $res = WebhookController::handle(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $body, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($body, $liveCreds['webhook_secret']),
            'X-Webhook-Id' => 'evt_lp_live_in_sbx_001',
        ])
    );

    paymos_lp_assert_same(200, $res->get_status(), 'Live-in-sandbox paid mismatch must return HTTP 200.');
    $data = $res->get_data();
    paymos_lp_assert_same('environment_mismatch', is_array($data) ? ($data['status'] ?? null) : null, 'Live-in-sandbox mismatch must report status=environment_mismatch.');
    paymos_lp_assert_same(0, $order->get_payment_complete_calls(), 'Live webhook while gateway is sandbox must not auto-complete.');
    paymos_lp_assert_same(LP_ORDER_PENDING, $order->get_status(), 'Live order must stay pending for manual review while gateway is sandbox.');

    $attempt = AttemptStore::findByInvoiceId(1, $invoiceId);
    paymos_lp_assert_same(1, $attempt['manual_review'] ?? null, 'Live-in-sandbox paid webhook must set manual_review=1.');
    paymos_lp_assert_same(1, count($order->get_notes()), 'Live-in-sandbox paid webhook must append one order note.');
    $note = $order->get_notes()[0];
    paymos_lp_assert_contains($invoiceId, $note, 'Mismatch note must reference invoice_id.');
    paymos_lp_assert_contains('live', $note, 'Mismatch note must mention live attempt environment.');
    paymos_lp_assert_contains('sandbox', $note, 'Mismatch note must mention sandbox active environment.');
}

function test_webhook_rejects_missing_null_or_non_boolean_is_test(): void
{
    paymos_lp_test_reset();
    $liveCreds = paymos_lp_test_seed_credentials('live');

    $order = paymos_lp_test_create_order(3404, '49.99', 'USD', LP_ORDER_PENDING);
    $invoiceId = 'inv_lp_strict_istest_001';
    $externalId = 'lp_3404_1_d4e5f60718293a4b';

    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 3404,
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

    $cases = [
        'missing' => '__omit__',
        'null' => null,
        'string_false' => 'false',
        'int_zero' => 0,
        'wrong_bool' => true,
    ];

    foreach ($cases as $label => $isTestValue) {
        $data = [
            'invoice_id' => $invoiceId,
            'project_id' => $liveCreds['project_id'],
            'status' => 'paid',
            'order' => [
                'external_id' => $externalId,
                'amount' => '49.99',
                'currency' => 'USD',
            ],
        ];
        if ($isTestValue !== '__omit__') {
            $data['is_test'] = $isTestValue;
        }
        $evId = 'evt_lp_istest_' . $label;
        $rawBody = json_encode([
            'event_id' => $evId,
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => time(),
            'data' => $data,
        ], JSON_UNESCAPED_SLASHES);
        paymos_lp_assert(is_string($rawBody), 'Payload must encode to JSON.');

        $zeroTransport = paymos_lp_test_use_mock_transport([]);
        $res = WebhookController::handle(
            paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $rawBody, [
                'X-Webhook-Signature' => paymos_lp_test_sign_webhook($rawBody, $liveCreds['webhook_secret']),
                'X-Webhook-Id' => $evId,
            ])
        );
        paymos_lp_assert_same(400, $res->get_status(), 'Invalid is_test (' . $label . ') must return HTTP 400.');
        paymos_lp_assert_same(0, count($zeroTransport->requests()), 'Invalid is_test (' . $label . ') must make 0 outbound API calls.');
        paymos_lp_assert_same(0, $order->get_payment_complete_calls(), 'Invalid is_test (' . $label . ') must never complete order.');
        paymos_lp_assert_same(LP_ORDER_PENDING, $order->get_status(), 'Invalid is_test (' . $label . ') must keep order pending.');
        paymos_lp_assert_same(false, EventStore::has(1, $evId), 'Invalid is_test (' . $label . ') must not record event_id.');
    }
}

function test_r10_a4_08_non_transient_4xx_returns_200_while_transient_returns_503(): void
{
    // 1. Non-transient 4xx ApiException (400, 401, 403, 404, 410, 422) -> HTTP 200 manual_review + dedup commit.
    foreach ([400, 401, 403, 404, 410, 422] as $idx => $code) {
        paymos_lp_test_reset();
        $creds = paymos_lp_test_seed_credentials('live');
        $orderId = 3500 + $idx;
        $order = paymos_lp_test_create_order($orderId, '49.99', 'USD', LP_ORDER_PENDING);
        $invoiceId = 'inv_lp_4xx_' . $code;
        $externalId = 'lp_' . $orderId . '_1_aabbccdd11223344';
        AttemptStore::create([
            'blog_id' => 1,
            'order_id' => $orderId,
            'generation' => 1,
            'environment' => 'live',
            'project_id' => $creds['project_id'],
            'invoice_id' => $invoiceId,
            'external_order_id' => $externalId,
            'amount' => '49.99',
            'currency' => 'USD',
            'checkout_url' => 'https://checkout.paymos.io/invoice/' . $invoiceId,
            'status' => 'awaiting_payment',
        ]);

        $evId = 'evt_lp_4xx_' . $code;
        $body = paymos_lp_test_build_webhook_payload(
            $evId,
            'invoice.paid',
            $invoiceId,
            $creds['project_id'],
            'paid',
            $externalId,
            '49.99',
            'USD',
            false
        );
        paymos_lp_test_use_mock_transport([
            paymos_lp_test_json_response($code, [
                'type' => 'https://paymos.io/docs/errors/codes#not_found',
                'title' => 'Client Error',
                'status' => $code,
                'detail' => 'Permanent client error ' . $code,
                'code' => 'not_found',
            ]),
        ]);

        $req = paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $body, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($body, $creds['webhook_secret']),
            'X-Webhook-Id' => $evId,
        ]);
        $res = WebhookController::handle($req);
        paymos_lp_assert_same(200, $res->get_status(), "Non-transient HTTP {$code} must return HTTP 200.");
        paymos_lp_assert_same('manual_review', $res->get_data()['status'] ?? null, "Non-transient HTTP {$code} must report manual_review.");
        paymos_lp_assert_same(true, EventStore::has(1, $evId), "Non-transient HTTP {$code} must commit dedup.");
        paymos_lp_assert_same(1, AttemptStore::findByInvoiceId(1, $invoiceId)['manual_review'] ?? null, "Non-transient HTTP {$code} must set manual_review=1.");
        paymos_lp_assert_same(LP_ORDER_PENDING, $order->get_status(), "Non-transient HTTP {$code} must not complete order.");
        paymos_lp_assert(count($order->get_notes()) >= 1, "Non-transient HTTP {$code} must append manual-review note.");

        $replay = WebhookController::handle($req);
        paymos_lp_assert_same(200, $replay->get_status(), "Replay after non-transient HTTP {$code} must return HTTP 200.");
        paymos_lp_assert_same('duplicate', $replay->get_data()['status'] ?? null, "Replay after non-transient HTTP {$code} must be deduplicated.");
    }

    // 2. Transient 408 / 429 / 503 preserve HTTP 503 without committing dedup, and subsequent retry completes cleanly.
    foreach ([408, 429, 503] as $idx => $transientCode) {
        paymos_lp_test_reset();
        $creds = paymos_lp_test_seed_credentials('live');
        $orderId = 3600 + $idx;
        $order = paymos_lp_test_create_order($orderId, '49.99', 'USD', LP_ORDER_PENDING);
        $invoiceId = 'inv_lp_tr_' . $transientCode;
        $externalId = 'lp_' . $orderId . '_1_ccddeeff55667788';
        AttemptStore::create([
            'blog_id' => 1,
            'order_id' => $orderId,
            'generation' => 1,
            'environment' => 'live',
            'project_id' => $creds['project_id'],
            'invoice_id' => $invoiceId,
            'external_order_id' => $externalId,
            'amount' => '49.99',
            'currency' => 'USD',
            'checkout_url' => 'https://checkout.paymos.io/invoice/' . $invoiceId,
            'status' => 'awaiting_payment',
        ]);

        $evId = 'evt_lp_transient_' . $transientCode;
        $body = paymos_lp_test_build_webhook_payload(
            $evId,
            'invoice.paid',
            $invoiceId,
            $creds['project_id'],
            'paid',
            $externalId,
            '49.99',
            'USD',
            false
        );
        $transientResponses = [];
        for ($i = 0; $i < 4; $i++) {
            $transientResponses[] = new \PaymosLearnPressVendor\Paymos\Http\HttpResponse(
                $transientCode,
                (string) json_encode([
                    'type' => 'about:blank',
                    'title' => 'Transient',
                    'status' => $transientCode,
                    'detail' => 'Retry later',
                    'code' => 'unavailable',
                ]),
                ['retry-after' => '0']
            );
        }
        paymos_lp_test_use_mock_transport($transientResponses);

        $req = paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/webhook', $body, [
            'X-Webhook-Signature' => paymos_lp_test_sign_webhook($body, $creds['webhook_secret']),
            'X-Webhook-Id' => $evId,
        ]);
        $res = WebhookController::handle($req);
        paymos_lp_assert_same(503, $res->get_status(), "Transient HTTP {$transientCode} must preserve HTTP 503.");
        paymos_lp_assert_same(false, EventStore::has(1, $evId), "Transient HTTP {$transientCode} must NOT commit dedup.");
        paymos_lp_assert_same(0, AttemptStore::findByInvoiceId(1, $invoiceId)['manual_review'] ?? null, "Transient HTTP {$transientCode} must NOT set manual_review.");

        // Retry with HTTP 200 completes cleanly.
        paymos_lp_test_use_mock_transport([
            paymos_lp_test_json_response(
                200,
                paymos_lp_test_build_invoice_api_payload(
                    $invoiceId,
                    $creds['project_id'],
                    'paid',
                    $externalId,
                    '49.99',
                    'USD',
                    false
                )
            ),
        ]);
        $okRes = WebhookController::handle($req);
        paymos_lp_assert_same(200, $okRes->get_status(), "Retry after HTTP {$transientCode} must succeed.");
        paymos_lp_assert_same(LP_ORDER_COMPLETED, $order->get_status(), "Retry after HTTP {$transientCode} must complete order.");
    }
}
