<?php

declare(strict_types=1);

use PaymosLearnPress\AttemptStore;
use PaymosLearnPress\Gateway;

function test_fresh_checkout_creates_invoice_and_redirects(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');

    // Verify LearnPress payment-methods filter registers PaymosLearnPress\Gateway under key 'paymos'.
    $methods = apply_filters('learn-press/payment-methods', []);
    paymos_lp_assert(is_array($methods) && isset($methods['paymos']), 'learn-press/payment-methods must register paymos.');
    paymos_lp_assert_same(Gateway::class, $methods['paymos'], 'Registered paymos gateway class must be PaymosLearnPress\\Gateway.');

    $gateway = new $methods['paymos']();
    paymos_lp_assert_same('paymos', $gateway->get_id(), 'Gateway ID must be paymos.');
    paymos_lp_assert_same(true, $gateway->is_enabled(), 'Gateway must be enabled with valid live credentials.');

    // Fresh pending order of 49.99 USD.
    $order = paymos_lp_test_create_order(1001, '49.99', 'USD', LP_ORDER_PENDING);
    $invoiceId = 'inv_lp_fresh_001';
    $checkoutUrl = 'https://checkout.paymos.io/invoice/' . $invoiceId;

    $transport = paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(200, [
            'invoice_id' => $invoiceId,
            'project_id' => $creds['project_id'],
            'status' => 'awaiting_client',
            'is_test' => false,
            'payment_url' => $checkoutUrl,
        ]),
    ]);

    $result = $gateway->process_payment(1001);
    paymos_lp_assert_same('success', $result['result'] ?? null, 'Fresh checkout must return result=success.');
    paymos_lp_assert_same($checkoutUrl, $result['redirect'] ?? null, 'Fresh checkout must redirect to trusted Paymos checkout URL.');

    $requests = $transport->requests();
    paymos_lp_assert_same(1, count($requests), 'Fresh checkout must issue exactly 1 outbound HTTP request.');
    paymos_lp_assert_same('POST', $requests[0]['method'], 'Invoice creation must use POST.');
    paymos_lp_assert_same('https://api.paymos.io/v1/invoices', $requests[0]['url'], 'Invoice creation must target /v1/invoices.');

    $sentBody = json_decode($requests[0]['body'], true);
    paymos_lp_assert(is_array($sentBody), 'POST /v1/invoices body must be valid JSON.');
    paymos_lp_assert_same($creds['project_id'], $sentBody['project_id'] ?? null, 'Request must include active project_id.');
    paymos_lp_assert_same('49.99', $sentBody['amount'] ?? null, 'Request amount must be canonical decimal string 49.99.');
    paymos_lp_assert_same('USD', $sentBody['currency'] ?? null, 'Request currency must be USD.');
    paymos_lp_assert(
        isset($sentBody['external_order_id']) && is_string($sentBody['external_order_id']) && strlen($sentBody['external_order_id']) >= 12,
        'Request must include a cryptographically random external_order_id.'
    );
    paymos_lp_assert(!array_key_exists('success_url', $sentBody), 'CreateInvoice payload must not send success_url.');
    paymos_lp_assert(!array_key_exists('fail_url', $sentBody), 'CreateInvoice payload must not send fail_url.');

    $attempt = AttemptStore::latestForOrder(1, 1001);
    paymos_lp_assert(is_array($attempt), 'Checkout must persist an immutable attempt binding.');
    paymos_lp_assert_same(1, $attempt['generation'], 'First checkout attempt must have generation === 1.');
    paymos_lp_assert_same($invoiceId, $attempt['invoice_id'], 'Persisted invoice_id must match API response.');
    paymos_lp_assert_same($sentBody['external_order_id'], $attempt['external_order_id'], 'Persisted external_order_id must match request.');
    paymos_lp_assert_same('49.99', $attempt['amount'], 'Persisted amount snapshot must be 49.99.');
    paymos_lp_assert_same('USD', $attempt['currency'], 'Persisted currency snapshot must be USD.');
    paymos_lp_assert_same($checkoutUrl, $attempt['checkout_url'], 'Persisted checkout_url must match trusted URL.');

    // Return URL / redirect creation must NEVER complete the LearnPress order.
    paymos_lp_assert_same(LP_ORDER_PENDING, $order->get_status(), 'Order must remain pending after checkout redirect.');
    paymos_lp_assert_same(0, $order->get_payment_complete_calls(), 'payment_complete() must not be called during checkout.');

    // Untrusted checkout URL origin must be rejected and not persisted.
    paymos_lp_test_create_order(1002, '49.99', 'USD', LP_ORDER_PENDING);
    paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(200, [
            'invoice_id' => 'inv_lp_evil_002',
            'project_id' => $creds['project_id'],
            'status' => 'awaiting_client',
            'is_test' => false,
            'payment_url' => 'https://evil.example.invalid/invoice/inv_lp_evil_002',
        ]),
    ]);
    $evilResult = $gateway->process_payment(1002);
    paymos_lp_assert_same('fail', $evilResult['result'] ?? null, 'Untrusted checkout URL origin must fail checkout.');
    paymos_lp_assert_same(null, AttemptStore::latestForOrder(1, 1002), 'Untrusted checkout URL must not persist an attempt.');

    // Already completed and refunded orders must be refused with 0 outbound HTTP calls.
    $completedOrder = paymos_lp_test_create_order(1003, '49.99', 'USD', LP_ORDER_COMPLETED);
    $refundedOrder = paymos_lp_test_create_order(1004, '49.99', 'USD', LP_ORDER_REFUNDED);
    $emptyTransport = paymos_lp_test_use_mock_transport([]);

    $completedRes = $gateway->process_payment(1003);
    paymos_lp_assert_same('fail', $completedRes['result'] ?? null, 'Completed order checkout must be refused.');
    paymos_lp_assert_same(LP_ORDER_COMPLETED, $completedOrder->get_status(), 'Completed order status must not change.');

    $refundedRes = $gateway->process_payment(1004);
    paymos_lp_assert_same('fail', $refundedRes['result'] ?? null, 'Refunded order checkout must be refused.');
    paymos_lp_assert_same(LP_ORDER_REFUNDED, $refundedOrder->get_status(), 'Refunded order status must not change.');

    paymos_lp_assert_same(0, count($emptyTransport->requests()), 'Completed/refunded order refusal must issue 0 API calls.');
}

function test_reuses_active_invoice_and_replaces_when_order_changes(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');
    $gateway = new Gateway();

    $order = paymos_lp_test_create_order(2001, '49.99', 'USD', LP_ORDER_PENDING);

    // (a) Initial checkout creates generation 1; unchanged retry reuses URL with 0 extra HTTP requests.
    $inv1 = 'inv_lp_reuse_001';
    $url1 = 'https://checkout.paymos.io/invoice/' . $inv1;

    $transport1 = paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(200, [
            'invoice_id' => $inv1,
            'project_id' => $creds['project_id'],
            'status' => 'awaiting_client',
            'is_test' => false,
            'payment_url' => $url1,
        ]),
    ]);

    $firstRes = $gateway->process_payment(2001);
    paymos_lp_assert_same('success', $firstRes['result'] ?? null, 'Initial checkout must succeed.');
    paymos_lp_assert_same($url1, $firstRes['redirect'] ?? null, 'Initial checkout URL must match inv1.');
    paymos_lp_assert_same(1, count($transport1->requests()), 'Initial checkout must make 1 HTTP request.');

    $retryRes = $gateway->process_payment(2001);
    paymos_lp_assert_same('success', $retryRes['result'] ?? null, 'Unchanged retry must succeed.');
    paymos_lp_assert_same($url1, $retryRes['redirect'] ?? null, 'Unchanged retry must reuse active checkout URL.');
    paymos_lp_assert_same(1, count($transport1->requests()), 'Unchanged retry must issue 0 extra HTTP requests.');

    $gen1 = AttemptStore::latestForOrder(1, 2001);
    paymos_lp_assert(is_array($gen1), 'Generation 1 attempt must exist.');
    paymos_lp_assert_same(1, $gen1['generation'], 'Initial attempt generation must be 1.');

    // (b) Order total changed to 59.99 -> closes old invoice via POST /cancel -> creates generation 2.
    $order->set_total('59.99');
    $inv2 = 'inv_lp_reuse_002';
    $url2 = 'https://checkout.paymos.io/invoice/' . $inv2;

    $transport2 = paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(200, [
            'invoice_id' => $inv1,
            'status' => 'cancelled',
        ]),
        paymos_lp_test_json_response(200, [
            'invoice_id' => $inv2,
            'project_id' => $creds['project_id'],
            'status' => 'awaiting_client',
            'is_test' => false,
            'payment_url' => $url2,
        ]),
    ]);

    $replaceRes = $gateway->process_payment(2001);
    paymos_lp_assert_same('success', $replaceRes['result'] ?? null, 'Replacement checkout must succeed after old invoice cancels.');
    paymos_lp_assert_same($url2, $replaceRes['redirect'] ?? null, 'Replacement checkout must return new checkout URL.');

    $reqs2 = $transport2->requests();
    paymos_lp_assert_same(2, count($reqs2), 'Replacement must issue cancel then create (2 requests).');
    paymos_lp_assert_same('POST', $reqs2[0]['method'], 'First replacement call must be POST cancel.');
    paymos_lp_assert_same('https://api.paymos.io/v1/invoices/' . $inv1 . '/cancel', $reqs2[0]['url'], 'Cancel call must target prior invoice.');
    paymos_lp_assert_same('POST', $reqs2[1]['method'], 'Second replacement call must be POST create.');
    paymos_lp_assert_same('https://api.paymos.io/v1/invoices', $reqs2[1]['url'], 'Second replacement call must target /v1/invoices.');

    $create2Body = json_decode($reqs2[1]['body'], true);
    paymos_lp_assert_same('59.99', $create2Body['amount'] ?? null, 'Replacement invoice must carry updated total 59.99.');
    paymos_lp_assert(
        isset($create2Body['external_order_id']) && $create2Body['external_order_id'] !== $gen1['external_order_id'],
        'Replacement invoice must generate a fresh external_order_id.'
    );

    $gen2 = AttemptStore::latestForOrder(1, 2001);
    paymos_lp_assert(is_array($gen2), 'Generation 2 attempt must exist.');
    paymos_lp_assert_same(2, $gen2['generation'], 'Replacement attempt must increment generation to 2.');
    paymos_lp_assert_same($inv2, $gen2['invoice_id'], 'Generation 2 invoice_id must match inv2.');
    paymos_lp_assert_same('59.99', $gen2['amount'], 'Generation 2 amount snapshot must be 59.99.');

    // (c) Order total changed again when old invoice cancel returns 409 and GET returns confirming -> fail closed!
    $order->set_total('69.99');

    $transport3 = paymos_lp_test_use_mock_transport([
        paymos_lp_test_json_response(409, [
            'error' => 'invoice_cannot_be_cancelled',
            'message' => 'Invoice is confirming and cannot be cancelled.',
        ]),
        paymos_lp_test_json_response(200, [
            'invoice_id' => $inv2,
            'project_id' => $creds['project_id'],
            'status' => 'confirming',
            'is_test' => false,
            'order' => [
                'external_id' => $gen2['external_order_id'],
                'amount' => '59.99',
                'currency' => 'USD',
            ],
        ]),
    ]);

    $blockedRes = $gateway->process_payment(2001);
    paymos_lp_assert_same('fail', $blockedRes['result'] ?? null, 'Non-cancellable confirming invoice must fail closed.');

    $reqs3 = $transport3->requests();
    paymos_lp_assert_same(2, count($reqs3), 'Fail-closed replacement must only issue cancel + get (0 new POST /v1/invoices).');
    paymos_lp_assert_same('POST', $reqs3[0]['method'], 'First fail-closed call must be POST cancel.');
    paymos_lp_assert_same('https://api.paymos.io/v1/invoices/' . $inv2 . '/cancel', $reqs3[0]['url'], 'Cancel must target inv2.');
    paymos_lp_assert_same('GET', $reqs3[1]['method'], 'Second fail-closed call must be GET invoice.');
    paymos_lp_assert_same('https://api.paymos.io/v1/invoices/' . $inv2, $reqs3[1]['url'], 'GET must target inv2.');

    foreach ($reqs3 as $req) {
        paymos_lp_assert(
            !($req['method'] === 'POST' && $req['url'] === 'https://api.paymos.io/v1/invoices'),
            'Fail-closed replacement must NEVER create a second simultaneously payable invoice.'
        );
    }

    $afterBlock = AttemptStore::latestForOrder(1, 2001);
    paymos_lp_assert(is_array($afterBlock), 'Generation 2 attempt must still be latest.');
    paymos_lp_assert_same(2, $afterBlock['generation'], 'Fail-closed replacement must not create generation 3.');
    paymos_lp_assert_same(1, $afterBlock['manual_review'], 'Fail-closed replacement must mark prior attempt manual_review=1.');
    paymos_lp_assert(count($order->get_notes()) >= 1, 'Fail-closed replacement must append a manual-review order note.');
}

function test_checkout_blocks_cancelled_failed_and_manual_review_orders(): void
{
    paymos_lp_test_reset();
    $creds = paymos_lp_test_seed_credentials('live');
    $gateway = new Gateway();

    // R2: Cancelled and failed orders MUST be refused with 0 API calls (cannot be completed by LP_Order::payment_complete).
    $cancelledOrder = paymos_lp_test_create_order(2101, '49.99', 'USD', LP_ORDER_CANCELLED);
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 2101,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => 'inv_lp_cancelled_001',
        'external_order_id' => 'lp_2101_1_1111222233334444',
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/inv_lp_cancelled_001',
        'status' => 'expired',
    ]);

    $failedOrder = paymos_lp_test_create_order(2102, '49.99', 'USD', LP_ORDER_FAILED);
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 2102,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => 'inv_lp_failed_002',
        'external_order_id' => 'lp_2102_1_5555666677778888',
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/inv_lp_failed_002',
        'status' => 'underpaid',
    ]);

    // R3: Pending order whose latest attempt has manual_review=1 MUST fail closed with 0 API calls (no reuse, no replacement).
    $reviewOrder = paymos_lp_test_create_order(2103, '49.99', 'USD', LP_ORDER_PENDING);
    AttemptStore::create([
        'blog_id' => 1,
        'order_id' => 2103,
        'generation' => 1,
        'environment' => 'live',
        'project_id' => $creds['project_id'],
        'invoice_id' => 'inv_lp_review_003',
        'external_order_id' => 'lp_2103_1_9999aaaabbbbcccc',
        'amount' => '49.99',
        'currency' => 'USD',
        'checkout_url' => 'https://checkout.paymos.io/invoice/inv_lp_review_003',
        'status' => 'awaiting_payment',
        'manual_review' => 1,
    ]);

    $zeroTransport = paymos_lp_test_use_mock_transport([]);

    $cancelledRes = $gateway->process_payment(2101);
    paymos_lp_assert_same('fail', $cancelledRes['result'] ?? null, 'R2: Cancelled order must be refused by Checkout.');
    paymos_lp_assert_same(LP_ORDER_CANCELLED, $cancelledOrder->get_status(), 'Cancelled order status must not change.');
    paymos_lp_assert_same(1, count(AttemptStore::listForOrder(1, 2101)), 'Cancelled order must not create a new attempt.');

    $failedRes = $gateway->process_payment(2102);
    paymos_lp_assert_same('fail', $failedRes['result'] ?? null, 'R2: Failed order must be refused by Checkout.');
    paymos_lp_assert_same(LP_ORDER_FAILED, $failedOrder->get_status(), 'Failed order status must not change.');
    paymos_lp_assert_same(1, count(AttemptStore::listForOrder(1, 2102)), 'Failed order must not create a new attempt.');

    $reviewRes = $gateway->process_payment(2103);
    paymos_lp_assert_same('fail', $reviewRes['result'] ?? null, 'R3: Pending order with manual_review=1 must fail closed.');
    paymos_lp_assert_same(LP_ORDER_PENDING, $reviewOrder->get_status(), 'Manual-review order status must not change.');
    paymos_lp_assert_same(1, count(AttemptStore::listForOrder(1, 2103)), 'Manual-review order must not create a replacement attempt.');

    paymos_lp_assert_same(0, count($zeroTransport->requests()), 'Cancelled/failed/manual_review refusals must issue 0 API calls.');
}

function test_gateway_get_settings_does_not_recurse_when_admin_options_filter_is_hooked(): void
{
    paymos_lp_test_reset();
    paymos_lp_test_seed_credentials('live');
    $gateway = new Gateway();

    // R5-A7-02: Upstream LP_Gateway_Abstract::__construct() registers
    // add_filter('learn-press/admin/get-settings/admin-options-' . $this->id, [$this, 'get_settings']).
    // Gateway::get_settings() MUST NOT call apply_filters() on that same hook (infinite recursion fatal).
    $adminFilterCalls = 0;
    add_filter('learn-press/admin/get-settings/admin-options-paymos', static function ($existing = []) use ($gateway, &$adminFilterCalls): array {
        $adminFilterCalls++;
        if ($adminFilterCalls > 2) {
            throw new \RuntimeException('R5-A7-02 regression: infinite recursion inside Gateway::get_settings()!');
        }

        return $gateway->get_settings();
    });

    $safeFilterCalled = false;
    add_filter('learn-press/gateway-payment/paymos/settings', static function ($settings) use (&$safeFilterCalled) {
        $safeFilterCalled = true;

        return $settings;
    });

    $viaAdminHook = apply_filters('learn-press/admin/get-settings/admin-options-paymos', []);
    paymos_lp_assert_same(1, $adminFilterCalls, 'Admin options filter must invoke Gateway::get_settings() exactly once without recursing.');
    paymos_lp_assert_same(true, $safeFilterCalled, 'Gateway::get_settings() must apply learn-press/gateway-payment/paymos/settings filter.');
    paymos_lp_assert(is_array($viaAdminHook) && count($viaAdminHook) >= 10, 'Gateway::get_settings() must return Paymos setting definitions.');

    $direct = $gateway->get_settings();
    paymos_lp_assert_same(1, $adminFilterCalls, 'Direct Gateway::get_settings() call must NOT trigger admin-options-paymos filter.');
    paymos_lp_assert(is_array($direct) && count($direct) === count($viaAdminHook), 'Direct settings count must match filtered settings count.');
}
