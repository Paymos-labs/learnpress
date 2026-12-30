<?php

declare(strict_types=1);

use PaymosLearnPress\AttemptStore;
use PaymosLearnPress\CredentialStore;
use PaymosLearnPress\RefundController;
use PaymosLearnPress\RefundStore;
use PaymosLearnPressVendor\Paymos\Http\TransportInterface;

function test_full_and_overpayment_refund_projection(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');
    paymos_lp_test_set_can_manage(true);
    $nonce = wp_create_nonce('wp_rest');
    $senderAddress = 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE';

    // -----------------------------------------------------------------------
    // (a) Full refund on paid order #5001 -> intent saved BEFORE POST /v1/refunds,
    //     3-arg payload (no destination_address), VerifiedRefund::fromApi() -> 'refunded' + projected=1.
    // -----------------------------------------------------------------------
    $fullOrder = paymos_lp_test_create_order(5001, '49.99', 'USD', LP_ORDER_COMPLETED);
    $fullInvId = 'inv_lp_ref_full_001';
    $fullAttemptExtId = 'lp_5001_1_aaaabbbbccccdddd';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 5001,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $fullInvId,
        'external_order_id' => $fullAttemptExtId,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $fullInvId,
        'status' => 'paid',
    ]);

    $fullWithdrawalId = 'wdr_lp_full_001';
    $intentObservedBeforePost = false;
    $observedCreatePayload = null;

    $createTransportFull = new PaymosLpRoutingMockTransport(
        [
            'POST /v1/refunds' => [
                paymos_lp_test_json_response(200, [
                    'withdrawal_id' => $fullWithdrawalId,
                    'invoice_id' => $fullInvId,
                    'project_id' => $creds['project_id'],
                    'mode' => 'full',
                    'status' => 'created',
                    'amount' => '49.99',
                    'currency' => 'USDT',
                    'network' => 'TRC20',
                    'first_sender' => $senderAddress,
                    'is_test' => false,
                ]),
            ],
        ],
        static function (array $req) use (&$intentObservedBeforePost, &$observedCreatePayload, $fullInvId, $creds): void {
            if ($req['method'] === 'POST' && strpos($req['url'], '/v1/refunds') !== false) {
                $body = json_decode($req['body'], true);
                $observedCreatePayload = $body;
                paymos_lp_assert(is_array($body), 'POST /v1/refunds body must be JSON object.');
                $keys = array_keys($body);
                sort($keys);
                paymos_lp_assert_same(
                    ['external_order_id', 'invoice_id', 'mode'],
                    $keys,
                    'POST /v1/refunds must send ONLY invoice_id, mode, external_order_id (NO destination address).'
                );
                paymos_lp_assert_same($fullInvId, $body['invoice_id'], 'Refund create invoice_id must match.');
                paymos_lp_assert_same('full', $body['mode'], 'Refund create mode must be full.');

                $intentRow = RefundStore::findByExternalOrderId(1, (string) $body['external_order_id']);
                paymos_lp_assert(
                    is_array($intentRow),
                    'Refund intent row MUST be persisted in RefundStore BEFORE POST /v1/refunds is issued.'
                );
                paymos_lp_assert_same('intent', $intentRow['status'], 'Pre-POST refund row status must be intent.');
                paymos_lp_assert_same(5001, $intentRow['order_id'], 'Pre-POST refund row order_id must be 5001.');
                paymos_lp_assert_same($creds['project_id'], $intentRow['project_id'], 'Pre-POST refund row project_id must match.');
                paymos_lp_assert_same('live', $intentRow['environment'], 'Pre-POST refund row environment must be live.');
                $intentObservedBeforePost = true;
            }
        }
    );
    CredentialStore::setTransportFactory(static function (array $c) use ($createTransportFull): TransportInterface {
        return $createTransportFull;
    });

    $createReqFull = paymos_lp_test_rest_request(
        'POST',
        '/paymos-learnpress/v1/refunds/create',
        (string) json_encode(['order_id' => 5001, 'mode' => 'full']),
        ['X-WP-Nonce' => $nonce]
    );
    $createResFull = RefundController::create($createReqFull);
    paymos_lp_assert(
        in_array($createResFull->get_status(), [200, 201], true),
        'Authorized full refund create must return HTTP 200 or 201, got ' . $createResFull->get_status()
    );
    paymos_lp_assert_same(true, $intentObservedBeforePost, 'Intent-first persistence assertion must have executed.');

    $refundsFull = RefundStore::listForOrder(1, 5001);
    paymos_lp_assert_same(1, count($refundsFull), 'Order 5001 must have 1 refund row.');
    $fullRow = $refundsFull[0];
    paymos_lp_assert_same($fullWithdrawalId, $fullRow['withdrawal_id'], 'Refund row must persist withdrawal_id.');
    paymos_lp_assert_same($observedCreatePayload['external_order_id'], $fullRow['external_order_id'], 'Refund external_order_id must match POST.');
    paymos_lp_assert_same(0, $fullRow['projected'], 'Created (uncompleted) refund must not be projected yet.');
    paymos_lp_assert_same(LP_ORDER_COMPLETED, $fullOrder->get_status(), 'Order must stay completed until verified completed refund.');

    // Sync full refund: fresh GET /v1/refunds/{wid} + GET /v1/invoices/{iid} verified via VerifiedRefund::fromApi().
    $verifiedFullRefundPayload = [
        'withdrawal_id' => $fullWithdrawalId,
        'invoice_id' => $fullInvId,
        'project_id' => $creds['project_id'],
        'mode' => 'full',
        'external_order_id' => $fullRow['external_order_id'],
        'status' => 'completed',
        'amount' => '49.99',
        'currency' => 'USDT',
        'network' => 'TRC20',
        'first_sender' => $senderAddress,
        'destination_address' => $senderAddress,
        'is_test' => false,
    ];
    $verifiedFullInvoicePayload = [
        'invoice_id' => $fullInvId,
        'project_id' => $creds['project_id'],
        'status' => 'paid',
        'is_test' => false,
        'order' => [
            'external_id' => $fullAttemptExtId,
            'amount' => '49.99',
            'currency' => 'USD',
        ],
    ];

    $syncTransportFull = new PaymosLpRoutingMockTransport([
        'GET /v1/refunds/' . $fullWithdrawalId => [
            paymos_lp_test_json_response(200, $verifiedFullRefundPayload),
            paymos_lp_test_json_response(200, $verifiedFullRefundPayload),
        ],
        'GET /v1/invoices/' . $fullInvId => [
            paymos_lp_test_json_response(200, $verifiedFullInvoicePayload),
            paymos_lp_test_json_response(200, $verifiedFullInvoicePayload),
        ],
    ]);
    CredentialStore::setTransportFactory(static function (array $c) use ($syncTransportFull): TransportInterface {
        return $syncTransportFull;
    });

    $syncReqFull = paymos_lp_test_rest_request(
        'POST',
        '/paymos-learnpress/v1/refunds/sync',
        (string) json_encode(['refund_id' => $fullRow['id']]),
        ['X-WP-Nonce' => $nonce]
    );
    $syncResFull = RefundController::sync($syncReqFull);
    paymos_lp_assert_same(200, $syncResFull->get_status(), 'Full refund sync must return HTTP 200.');
    paymos_lp_assert_same(2, count($syncTransportFull->requests()), 'Verified refund sync must read both refund and invoice.');
    paymos_lp_assert_same(LP_ORDER_REFUNDED, $fullOrder->get_status(), 'Verified full refund must transition LearnPress order to refunded.');

    $projectedFullRow = RefundStore::findById($fullRow['id']);
    paymos_lp_assert_same('completed', $projectedFullRow['status'] ?? null, 'Synced full refund row status must be completed.');
    paymos_lp_assert_same(1, $projectedFullRow['projected'] ?? null, 'Synced full refund row must have projected=1.');

    $fullNotesAfterSync = $fullOrder->get_notes();
    paymos_lp_assert(count($fullNotesAfterSync) >= 1, 'Full refund projection must append an order note.');
    $fullNotesJoined = implode("\n", $fullNotesAfterSync);
    paymos_lp_assert_contains($fullWithdrawalId, $fullNotesJoined, 'Full refund note must include withdrawal_id.');
    paymos_lp_assert_contains('49.99', $fullNotesJoined, 'Full refund note must include refunded amount.');

    // Second sync must be idempotent and NOT duplicate the refund note.
    $syncResFull2 = RefundController::sync($syncReqFull);
    paymos_lp_assert_same(200, $syncResFull2->get_status(), 'Second full refund sync must return HTTP 200.');
    paymos_lp_assert_same(LP_ORDER_REFUNDED, $fullOrder->get_status(), 'Second sync must keep order refunded.');
    paymos_lp_assert_same(count($fullNotesAfterSync), count($fullOrder->get_notes()), 'Second full refund sync must NOT duplicate refund note.');

    // Duplicate full refund creation on already completed refund must be refused with 0 outbound calls.
    $zeroTransport = paymos_lp_test_use_mock_transport([]);
    $dupCreateRes = RefundController::create($createReqFull);
    paymos_lp_assert($dupCreateRes->get_status() >= 400 && $dupCreateRes->get_status() < 500, 'Duplicate full refund must be rejected with 4xx.');
    paymos_lp_assert_same(0, count($zeroTransport->requests()), 'Duplicate full refund rejection must issue 0 API calls.');

    // -----------------------------------------------------------------------
    // (b) Overpayment refund on paid_over order #5002 -> preserves completed status + note + projected=1.
    // -----------------------------------------------------------------------
    $overOrder = paymos_lp_test_create_order(5002, '49.99', 'USD', LP_ORDER_COMPLETED);
    $overInvId = 'inv_lp_ref_over_002';
    $overAttemptExtId = 'lp_5002_1_eeeeffff11112222';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 5002,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $overInvId,
        'external_order_id' => $overAttemptExtId,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $overInvId,
        'status' => 'paid_over',
    ]);

    $overWithdrawalId = 'wdr_lp_over_002';
    $overIntentObserved = false;

    $createTransportOver = new PaymosLpRoutingMockTransport(
        [
            'POST /v1/refunds' => [
                paymos_lp_test_json_response(200, [
                    'withdrawal_id' => $overWithdrawalId,
                    'invoice_id' => $overInvId,
                    'project_id' => $creds['project_id'],
                    'mode' => 'overpayment',
                    'status' => 'created',
                    'amount' => '5.01',
                    'currency' => 'USDT',
                    'network' => 'TRC20',
                    'first_sender' => $senderAddress,
                    'is_test' => false,
                ]),
            ],
        ],
        static function (array $req) use (&$overIntentObserved, $overInvId): void {
            if ($req['method'] === 'POST' && strpos($req['url'], '/v1/refunds') !== false) {
                $body = json_decode($req['body'], true);
                paymos_lp_assert(is_array($body), 'Overpayment POST /v1/refunds body must be JSON.');
                $keys = array_keys($body);
                sort($keys);
                paymos_lp_assert_same(['external_order_id', 'invoice_id', 'mode'], $keys, 'Overpayment POST must send only 3 fields.');
                paymos_lp_assert_same($overInvId, $body['invoice_id'], 'Overpayment invoice_id must match.');
                paymos_lp_assert_same('overpayment', $body['mode'], 'Overpayment mode must be overpayment.');
                $intent = RefundStore::findByExternalOrderId(1, (string) $body['external_order_id']);
                paymos_lp_assert(is_array($intent) && $intent['status'] === 'intent', 'Overpayment intent must exist before POST.');
                $overIntentObserved = true;
            }
        }
    );
    CredentialStore::setTransportFactory(static function (array $c) use ($createTransportOver): TransportInterface {
        return $createTransportOver;
    });

    $createReqOver = paymos_lp_test_rest_request(
        'POST',
        '/paymos-learnpress/v1/refunds/create',
        (string) json_encode(['order_id' => 5002, 'mode' => 'overpayment']),
        ['X-WP-Nonce' => $nonce]
    );
    $createResOver = RefundController::create($createReqOver);
    paymos_lp_assert(in_array($createResOver->get_status(), [200, 201], true), 'Overpayment refund create must return 200/201.');
    paymos_lp_assert_same(true, $overIntentObserved, 'Overpayment intent-first check must run.');

    $overRow = RefundStore::listForOrder(1, 5002)[0];
    $verifiedOverRefundPayload = [
        'withdrawal_id' => $overWithdrawalId,
        'invoice_id' => $overInvId,
        'project_id' => $creds['project_id'],
        'mode' => 'overpayment',
        'external_order_id' => $overRow['external_order_id'],
        'status' => 'completed',
        'amount' => '5.01',
        'currency' => 'USDT',
        'network' => 'TRC20',
        'first_sender' => $senderAddress,
        'destination_address' => $senderAddress,
        'is_test' => false,
    ];
    $verifiedOverInvoicePayload = [
        'invoice_id' => $overInvId,
        'project_id' => $creds['project_id'],
        'status' => 'paid_over',
        'is_test' => false,
        'order' => [
            'external_id' => $overAttemptExtId,
            'amount' => '49.99',
            'currency' => 'USD',
        ],
    ];

    $syncTransportOver = new PaymosLpRoutingMockTransport([
        'GET /v1/refunds/' . $overWithdrawalId => [
            paymos_lp_test_json_response(200, $verifiedOverRefundPayload),
            paymos_lp_test_json_response(200, $verifiedOverRefundPayload),
        ],
        'GET /v1/invoices/' . $overInvId => [
            paymos_lp_test_json_response(200, $verifiedOverInvoicePayload),
            paymos_lp_test_json_response(200, $verifiedOverInvoicePayload),
        ],
    ]);
    CredentialStore::setTransportFactory(static function (array $c) use ($syncTransportOver): TransportInterface {
        return $syncTransportOver;
    });

    $syncReqOver = paymos_lp_test_rest_request(
        'POST',
        '/paymos-learnpress/v1/refunds/sync',
        (string) json_encode(['refund_id' => $overRow['id']]),
        ['X-WP-Nonce' => $nonce]
    );
    $syncResOver = RefundController::sync($syncReqOver);
    paymos_lp_assert_same(200, $syncResOver->get_status(), 'Overpayment refund sync must return HTTP 200.');
    paymos_lp_assert_same(LP_ORDER_COMPLETED, $overOrder->get_status(), 'Overpayment refund MUST preserve order status as completed.');

    $projectedOverRow = RefundStore::findById($overRow['id']);
    paymos_lp_assert_same('completed', $projectedOverRow['status'] ?? null, 'Overpayment refund row status must be completed.');
    paymos_lp_assert_same(1, $projectedOverRow['projected'] ?? null, 'Overpayment refund row must have projected=1.');

    $overNotes = $overOrder->get_notes();
    paymos_lp_assert(count($overNotes) >= 1, 'Overpayment refund projection must append an order note.');
    paymos_lp_assert_contains('5.01', implode("\n", $overNotes), 'Overpayment refund note must include returned excess amount 5.01.');

    // Idempotent second sync on overpayment refund.
    $syncResOver2 = RefundController::sync($syncReqOver);
    paymos_lp_assert_same(200, $syncResOver2->get_status(), 'Second overpayment refund sync must return 200.');
    paymos_lp_assert_same(LP_ORDER_COMPLETED, $overOrder->get_status(), 'Order must remain completed.');
    paymos_lp_assert_same(count($overNotes), count($overOrder->get_notes()), 'Second overpayment sync must NOT duplicate note.');
}

function test_unauthorized_refund_blocked(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');

    $order = paymos_lp_test_create_order(5101, '49.99', 'USD', LP_ORDER_COMPLETED);
    $invId = 'inv_lp_ref_authz_001';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 5101,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $invId,
        'external_order_id' => 'lp_5101_1_1234abcd5678ef90',
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $invId,
        'status' => 'paid',
    ]);
    $refundId = RefundStore::create([
        'blog_id' => 1,
        'order_id' => 5101,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $invId,
        'mode' => 'full',
        'external_order_id' => 'lpref_5101_full_authztest001',
        'withdrawal_id' => 'wdr_lp_authz_001',
        'status' => 'created',
    ]);

    $transport = paymos_lp_test_use_mock_transport([]);
    $validNonce = wp_create_nonce('wp_rest');
    $createBody = (string) json_encode(['order_id' => 5101, 'mode' => 'full']);
    $syncBody = (string) json_encode(['refund_id' => $refundId]);

    // 1. Missing manage_options capability (even with a valid wp_rest nonce) -> HTTP 403, 0 HTTP calls.
    paymos_lp_test_set_can_manage(false);
    $resCreateNoCap = RefundController::create(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/refunds/create', $createBody, ['X-WP-Nonce' => $validNonce])
    );
    paymos_lp_assert_same(403, $resCreateNoCap->get_status(), 'RefundController::create() without manage_options must return 403.');

    $resSyncNoCap = RefundController::sync(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/refunds/sync', $syncBody, ['X-WP-Nonce' => $validNonce])
    );
    paymos_lp_assert_same(403, $resSyncNoCap->get_status(), 'RefundController::sync() without manage_options must return 403.');

    // 2. With manage_options capability, but missing X-WP-Nonce -> HTTP 403, 0 HTTP calls.
    paymos_lp_test_set_can_manage(true);
    $resCreateNoNonce = RefundController::create(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/refunds/create', $createBody, [])
    );
    paymos_lp_assert_same(403, $resCreateNoNonce->get_status(), 'RefundController::create() with missing wp_rest nonce must return 403.');

    $resSyncNoNonce = RefundController::sync(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/refunds/sync', $syncBody, [])
    );
    paymos_lp_assert_same(403, $resSyncNoNonce->get_status(), 'RefundController::sync() with missing wp_rest nonce must return 403.');

    // 3. With manage_options capability, but invalid X-WP-Nonce -> HTTP 403, 0 HTTP calls.
    $resCreateBadNonce = RefundController::create(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/refunds/create', $createBody, ['X-WP-Nonce' => 'invalid_nonce_value'])
    );
    paymos_lp_assert_same(403, $resCreateBadNonce->get_status(), 'RefundController::create() with invalid wp_rest nonce must return 403.');

    $resSyncBadNonce = RefundController::sync(
        paymos_lp_test_rest_request('POST', '/paymos-learnpress/v1/refunds/sync', $syncBody, ['X-WP-Nonce' => 'invalid_nonce_value'])
    );
    paymos_lp_assert_same(403, $resSyncBadNonce->get_status(), 'RefundController::sync() with invalid wp_rest nonce must return 403.');

    paymos_lp_assert_same(0, count($transport->requests()), 'Unauthorized refund calls must issue 0 outbound Paymos API calls.');
    paymos_lp_assert_same(LP_ORDER_COMPLETED, $order->get_status(), 'Unauthorized refund calls must not mutate order status.');
    paymos_lp_assert_same(1, count(RefundStore::listForOrder(1, 5101)), 'Unauthorized refund calls must not insert refund rows.');
}

function test_refund_deterministic_4xx_marks_failed_and_allows_retry(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');
    paymos_lp_test_set_can_manage(true);
    $nonce = wp_create_nonce('wp_rest');

    // (a) Deterministic 422 from POST /v1/refunds marks the intent row 'failed' so a subsequent retry succeeds.
    paymos_lp_test_create_order(5201, '49.99', 'USD', LP_ORDER_COMPLETED);
    $inv1 = 'inv_lp_ref_4xx_001';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 5201,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $inv1,
        'external_order_id' => 'lp_5201_1_1111222233334444',
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $inv1,
        'status' => 'paid',
    ]);

    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(422, [
            'error' => 'invalid_refund_request',
            'message' => 'Invoice is not eligible yet.',
        ]),
    ]);
    $req5201 = paymos_lp_test_rest_request(
        'POST',
        '/paymos-learnpress/v1/refunds/create',
        (string) json_encode(['order_id' => 5201, 'mode' => 'full']),
        ['X-WP-Nonce' => $nonce]
    );
    $failRes = RefundController::create($req5201);
    paymos_lp_assert_same(502, $failRes->get_status(), 'Deterministic 422 API failure must return 502.');
    $rowsAfter422 = RefundStore::listForOrder(1, 5201);
    paymos_lp_assert_same(1, count($rowsAfter422), 'Failed 422 attempt must remain recorded for audit.');
    paymos_lp_assert_same('failed', $rowsAfter422[0]['status'], 'R4: Deterministic 422 must transition intent row to failed.');
    paymos_lp_assert_same(false, RefundStore::hasActiveOrCompleted(1, 5201, 'full'), 'R4: Failed 422 row must not block retry.');

    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(200, [
            'withdrawal_id' => 'wdr_lp_retry_001',
            'invoice_id' => $inv1,
            'project_id' => $creds['project_id'],
            'mode' => 'full',
            'status' => 'created',
            'amount' => '49.99',
            'currency' => 'USDT',
            'network' => 'TRC20',
            'is_test' => false,
        ]),
    ]);
    $retryRes = RefundController::create($req5201);
    paymos_lp_assert_same(200, $retryRes->get_status(), 'R4: Retry after deterministic 422 must succeed.');
    $rowsAfterRetry = RefundStore::listForOrder(1, 5201);
    paymos_lp_assert_same(2, count($rowsAfterRetry), 'Retry must create a fresh refund row.');
    paymos_lp_assert_same('wdr_lp_retry_001', $rowsAfterRetry[0]['withdrawal_id'], 'Latest refund row must persist withdrawal_id.');

    // (b) Transient 500 from POST /v1/refunds MUST preserve status='intent' for sync() recovery.
    paymos_lp_test_create_order(5202, '49.99', 'USD', LP_ORDER_COMPLETED);
    $inv2 = 'inv_lp_ref_5xx_002';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 5202,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $inv2,
        'external_order_id' => 'lp_5202_1_5555666677778888',
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $inv2,
        'status' => 'paid',
    ]);

    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(500, [
            'error' => 'internal_error',
            'message' => 'Upstream gateway timeout.',
        ]),
    ]);
    $req5202 = paymos_lp_test_rest_request(
        'POST',
        '/paymos-learnpress/v1/refunds/create',
        (string) json_encode(['order_id' => 5202, 'mode' => 'full']),
        ['X-WP-Nonce' => $nonce]
    );
    $err500Res = RefundController::create($req5202);
    paymos_lp_assert_same(502, $err500Res->get_status(), 'Transient 500 API failure must return 502.');
    $rowsAfter500 = RefundStore::listForOrder(1, 5202);
    paymos_lp_assert_same(1, count($rowsAfter500), '500 failure must keep intent row.');
    paymos_lp_assert_same('intent', $rowsAfter500[0]['status'], 'Transient 500 must keep status=intent for sync recovery.');
    paymos_lp_assert_same(true, RefundStore::hasActiveOrCompleted(1, 5202, 'full'), 'Active intent row must block duplicate create until synced.');
}

function test_superseded_manual_review_attempts_excluded_and_non_completed_orders_guarded_on_refund(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');
    paymos_lp_test_set_can_manage(true);
    $nonce = wp_create_nonce('wp_rest');
    $senderAddress = 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE';

    // 1. Order #5301 has ONLY a superseded/quarantined paid attempt (manual_review=1).
    //    AttemptStore::latestPaidForOrder() and listSettledForAdmin() MUST exclude it,
    //    and RefundController::create() MUST reject with 409 and 0 API calls.
    $quarantinedOrder = paymos_lp_test_create_order(5301, '49.99', 'USD', LP_ORDER_COMPLETED);
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 5301,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => 'inv_lp_superseded_mr_001',
        'external_order_id' => 'lp_5301_1_aaaabbbb11112222',
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/inv_lp_superseded_mr_001',
        'status' => 'paid',
        'manual_review' => 1,
    ]);

    paymos_lp_assert_same(null, AttemptStore::latestPaidForOrder(1, 5301), 'R5-A7-11: latestPaidForOrder() must filter out manual_review=1 attempts.');
    paymos_lp_assert_same([], AttemptStore::listSettledForAdmin(1, 50), 'R5-A7-11: listSettledForAdmin() must exclude manual_review=1 attempts.');

    $zeroTransport = paymos_lp_test_use_mock_transport([]);
    $mrRes = RefundController::create(
        paymos_lp_test_rest_request(
            'POST',
            '/paymos-learnpress/v1/refunds/create',
            (string) json_encode(['order_id' => 5301, 'mode' => 'full']),
            ['X-WP-Nonce' => $nonce]
        )
    );
    paymos_lp_assert_same(409, $mrRes->get_status(), 'R5-A7-11: RefundController::create() must reject superseded manual_review=1 attempt.');
    paymos_lp_assert_same(0, count($zeroTransport->requests()), 'Blocked manual_review=1 refund must issue 0 API calls.');
    paymos_lp_assert_same(LP_ORDER_COMPLETED, $quarantinedOrder->get_status(), 'Blocked refund must not alter order status.');

    // 2. Order #5302 has a clean paid attempt (manual_review=0), but order status is PENDING (not completed).
    //    RefundController::create() MUST reject non-completed orders with 409 and 0 API calls.
    $pendingOrder = paymos_lp_test_create_order(5302, '49.99', 'USD', LP_ORDER_PENDING);
    $inv5302 = 'inv_lp_pending_ref_002';
    $ext5302 = 'lp_5302_1_ccccdddd33334444';
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 5302,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $inv5302,
        'external_order_id' => $ext5302,
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/' . $inv5302,
        'status' => 'paid',
        'manual_review' => 0,
    ]);
    $settledList = AttemptStore::listSettledForAdmin(1, 50);
    paymos_lp_assert_same(1, count($settledList), 'listSettledForAdmin() must include clean manual_review=0 settled attempts.');
    paymos_lp_assert_same($inv5302, $settledList[0]['invoice_id'], 'Clean settled attempt must appear in admin list.');

    $pendingCreateRes = RefundController::create(
        paymos_lp_test_rest_request(
            'POST',
            '/paymos-learnpress/v1/refunds/create',
            (string) json_encode(['order_id' => 5302, 'mode' => 'full']),
            ['X-WP-Nonce' => $nonce]
        )
    );
    paymos_lp_assert_same(409, $pendingCreateRes->get_status(), 'R5-A7-11: RefundController::create() must reject non-completed LearnPress orders.');
    paymos_lp_assert_same(0, count($zeroTransport->requests()), 'Non-completed order refund create must issue 0 API calls.');
    paymos_lp_assert_same(LP_ORDER_PENDING, $pendingOrder->get_status(), 'Non-completed order must remain pending.');

    // 3. projectRefund() guard via sync(): if a refund row already exists for an order that is now
    //    non-completed (e.g. cancelled), syncing a verified completed full refund MUST NOT transition
    //    the order to 'refunded'; instead it preserves status, records an audit note, and sets projected=1.
    $cancelledOrder = paymos_lp_test_create_order(5303, '49.99', 'USD', LP_ORDER_CANCELLED);
    $inv5303 = 'inv_lp_cancelled_proj_003';
    $ext5303 = 'lp_5303_1_eeeeffff55556666';
    $wdr5303 = 'wdr_lp_cancelled_proj_003';
    $refExt5303 = 'lpref_5303_full_projguard001';
    $refundId5303 = RefundStore::create([
        'blog_id' => 1,
        'order_id' => 5303,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => $inv5303,
        'mode' => 'full',
        'external_order_id' => $refExt5303,
        'withdrawal_id' => $wdr5303,
        'status' => 'created',
        'projected' => 0,
    ]);

    $syncTransport = new PaymosLpRoutingMockTransport([
        'GET /v1/refunds/' . $wdr5303 => [
            paymos_lp_test_json_response(200, [
                'withdrawal_id' => $wdr5303,
                'invoice_id' => $inv5303,
                'project_id' => $creds['project_id'],
                'mode' => 'full',
                'external_order_id' => $refExt5303,
                'status' => 'completed',
                'amount' => '49.99',
                'currency' => 'USDT',
                'network' => 'TRC20',
                'first_sender' => $senderAddress,
                'destination_address' => $senderAddress,
                'is_test' => false,
            ]),
        ],
        'GET /v1/invoices/' . $inv5303 => [
            paymos_lp_test_json_response(200, [
                'invoice_id' => $inv5303,
                'project_id' => $creds['project_id'],
                'status' => 'paid',
                'is_test' => false,
                'order' => [
                    'external_id' => $ext5303,
                    'amount' => '49.99',
                    'currency' => 'USD',
                ],
            ]),
        ],
    ]);
    CredentialStore::setTransportFactory(static function (array $c) use ($syncTransport): TransportInterface {
        return $syncTransport;
    });

    $syncRes = RefundController::sync(
        paymos_lp_test_rest_request(
            'POST',
            '/paymos-learnpress/v1/refunds/sync',
            (string) json_encode(['refund_id' => $refundId5303]),
            ['X-WP-Nonce' => $nonce]
        )
    );
    paymos_lp_assert_same(200, $syncRes->get_status(), 'R5-A7-11: sync() on non-completed order must succeed with audit note.');
    paymos_lp_assert_same(LP_ORDER_CANCELLED, $cancelledOrder->get_status(), 'R5-A7-11: projectRefund() must NOT transition non-completed order to refunded.');
    $row5303 = RefundStore::findById($refundId5303);
    paymos_lp_assert_same(1, $row5303['projected'] ?? null, 'R5-A7-11: audited non-completed refund must be marked projected=1.');
    paymos_lp_assert(count($cancelledOrder->get_notes()) >= 1, 'R5-A7-11: projectRefund() must add an audit note for non-completed order.');
    paymos_lp_assert_contains($wdr5303, implode("\n", $cancelledOrder->get_notes()), 'Audit note must mention withdrawal_id.');
}
