<?php

declare(strict_types=1);

namespace PaymosLearnPress;

use PaymosLearnPressVendor\Paymos\Client;
use PaymosLearnPressVendor\Paymos\Exception\ApiException;
use PaymosLearnPressVendor\Paymos\Plugin\RefundStates;
use PaymosLearnPressVendor\Paymos\Plugin\VerifiedRefund;
use PaymosLearnPressVendor\Paymos\Plugin\WordPressOrderLock;

defined('ABSPATH') || exit;

final class RefundController
{
    public static function registerRoutes(): void
    {
        if (!function_exists('register_rest_route')) {
            return;
        }

        $namespace = defined('PAYMOS_LP_REST_NAMESPACE')
            ? (string) PAYMOS_LP_REST_NAMESPACE
            : 'paymos-learnpress/v1';

        register_rest_route($namespace, '/refunds/create', [
            'methods' => 'POST',
            'permission_callback' => [self::class, 'authorize'],
            'callback' => [self::class, 'create'],
        ]);

        register_rest_route($namespace, '/refunds/sync', [
            'methods' => 'POST',
            'permission_callback' => [self::class, 'authorize'],
            'callback' => [self::class, 'sync'],
        ]);
    }

    /**
     * @return bool|\WP_Error
     */
    public static function authorize(\WP_REST_Request $request)
    {
        $canManage = function_exists('current_user_can') && current_user_can('manage_options');
        $nonce = self::header($request, 'x-wp-nonce', 'X-WP-Nonce');
        $validNonce = $nonce !== null
            && trim($nonce) !== ''
            && function_exists('wp_verify_nonce')
            && (bool) wp_verify_nonce(trim($nonce), 'wp_rest');

        if ($canManage && $validNonce) {
            return true;
        }

        if (class_exists('\WP_Error')) {
            return new \WP_Error(
                'paymos_lp_forbidden',
                'Administrator permissions and a valid WordPress REST nonce are required.',
                ['status' => 403]
            );
        }

        return false;
    }

    public static function create(\WP_REST_Request $request): \WP_REST_Response
    {
        if (self::authorize($request) !== true) {
            return self::reply(403, ['error' => 'forbidden']);
        }

        if (!Install::ready()) {
            return self::reply(503, ['error' => 'unavailable']);
        }

        $params = self::jsonParams($request);
        $orderId = isset($params['order_id']) && is_numeric($params['order_id']) ? (int) $params['order_id'] : 0;
        $mode = isset($params['mode']) && is_string($params['mode']) ? strtolower(trim($params['mode'])) : '';

        if ($orderId <= 0 || !in_array($mode, [RefundStates::FULL, RefundStates::OVERPAYMENT], true)) {
            return self::reply(400, [
                'error' => 'invalid_request',
                'message' => 'A valid order_id and refund mode (full or overpayment) are required.',
            ]);
        }

        $order = self::getOrder($orderId);
        if ($order === null) {
            return self::reply(404, ['error' => 'order_not_found']);
        }

        $blogId = self::currentBlogId();

        try {
            $lock = AttemptStore::lock($orderId);
            if (!$lock->acquire()) {
                return self::reply(409, ['error' => 'busy']);
            }
        } catch (\Throwable $e) {
            return self::reply(409, ['error' => 'busy']);
        }

        try {
            $lock->assertOwned();

            $attempt = AttemptStore::latestPaidForOrder($blogId, $orderId);
            if ($attempt === null) {
                return self::reply(409, [
                    'error' => 'no_paid_attempt',
                    'message' => 'No settled Paymos payment attempt was found for this order.',
                ]);
            }

            if ((int) ($attempt['manual_review'] ?? 0) !== 0) {
                return self::reply(409, [
                    'error' => 'manual_review_required',
                    'message' => 'This Paymos payment attempt requires manual review and cannot be refunded automatically.',
                ]);
            }

            if (method_exists($order, 'has_status') && !$order->has_status('completed')) {
                return self::reply(409, [
                    'error' => 'order_not_completed',
                    'message' => 'Only completed LearnPress orders can be refunded via Paymos.',
                ]);
            }

            if ($mode === RefundStates::OVERPAYMENT && (string) $attempt['status'] !== 'paid_over') {
                return self::reply(409, [
                    'error' => 'overpayment_not_available',
                    'message' => 'Overpayment refunds are only available for overpaid Paymos invoices.',
                ]);
            }

            if (RefundStore::hasActiveOrCompleted($blogId, $orderId, $mode)) {
                return self::reply(409, [
                    'error' => 'refund_already_exists',
                    'message' => 'An active or completed refund already exists for this order and mode.',
                ]);
            }

            $creds = CredentialStore::forEnvironment((string) $attempt['environment'], $blogId);
            if ($creds === null) {
                return self::reply(503, [
                    'error' => 'credentials_unavailable',
                    'message' => 'Paymos credentials for this payment environment are not configured.',
                ]);
            }

            $externalOrderId = 'lpref_' . $orderId . '_' . $mode . '_' . bin2hex(random_bytes(8));

            // Persist durable intent row before making the outbound refund creation request.
            $lock->assertOwned();
            $refundId = RefundStore::create([
                'blog_id' => $blogId,
                'order_id' => $orderId,
                'environment' => (string) $attempt['environment'],
                'project_id' => (string) $attempt['project_id'],
                'invoice_id' => (string) $attempt['invoice_id'],
                'mode' => $mode,
                'external_order_id' => $externalOrderId,
                'withdrawal_id' => '',
                'status' => 'intent',
                'amount' => '',
                'currency' => '',
                'projected' => 0,
            ]);

            $client = CredentialStore::buildClient($creds);
            try {
                $apiRefund = $client->refunds()->create(
                    (string) $attempt['invoice_id'],
                    $mode,
                    $externalOrderId
                );
            } catch (\Throwable $e) {
                if (
                    $e instanceof ApiException
                    && in_array((int) $e->statusCode(), [400, 401, 403, 404, 422], true)
                    && (string) $e->errorCode() !== 'idempotency_conflict'
                ) {
                    $lock->assertOwned();
                    RefundStore::updateStatus($refundId, 'failed');
                }

                $safeMessage = CredentialStore::redactSecrets(
                    $e->getMessage(),
                    [$creds['api_secret'], $creds['webhook_secret']]
                );

                return self::reply(502, [
                    'error' => 'paymos_api_error',
                    'refund_id' => $refundId,
                    'message' => $safeMessage,
                ]);
            }

            $lock->assertOwned();
            RefundStore::updateFromApi($refundId, $apiRefund);
            $row = RefundStore::findById($refundId);
            if ($row === null) {
                return self::reply(500, ['error' => 'refund_record_missing']);
            }

            $returnedStatus = isset($apiRefund['status']) && is_string($apiRefund['status'])
                ? strtolower(trim($apiRefund['status']))
                : '';

            if ($returnedStatus === RefundStates::COMPLETED) {
                return self::verifyAndProjectLocked($row, $creds, $client, $lock);
            }

            return self::reply(200, [
                'status' => 'ok',
                'refund' => $row,
            ]);
        } catch (\Throwable $e) {
            return self::reply(500, [
                'error' => 'refund_error',
                'message' => CredentialStore::redactSecrets($e->getMessage()),
            ]);
        } finally {
            $lock->release();
        }
    }

    public static function sync(\WP_REST_Request $request): \WP_REST_Response
    {
        if (self::authorize($request) !== true) {
            return self::reply(403, ['error' => 'forbidden']);
        }

        if (!Install::ready()) {
            return self::reply(503, ['error' => 'unavailable']);
        }

        $params = self::jsonParams($request);
        $refundId = isset($params['refund_id']) && is_numeric($params['refund_id']) ? (int) $params['refund_id'] : 0;
        if ($refundId <= 0) {
            return self::reply(400, [
                'error' => 'invalid_request',
                'message' => 'A valid refund_id is required.',
            ]);
        }

        $blogId = self::currentBlogId();
        $row = RefundStore::findById($refundId);
        if ($row === null || (int) $row['blog_id'] !== $blogId) {
            return self::reply(404, ['error' => 'refund_not_found']);
        }

        $orderId = (int) $row['order_id'];

        try {
            $lock = AttemptStore::lock($orderId);
            if (!$lock->acquire()) {
                return self::reply(409, ['error' => 'busy']);
            }
        } catch (\Throwable $e) {
            return self::reply(409, ['error' => 'busy']);
        }

        try {
            $lock->assertOwned();

            $row = RefundStore::findById($refundId);
            if ($row === null || (int) $row['blog_id'] !== $blogId) {
                return self::reply(404, ['error' => 'refund_not_found']);
            }

            $creds = CredentialStore::forEnvironment((string) $row['environment'], $blogId);
            if ($creds === null) {
                return self::reply(503, [
                    'error' => 'credentials_unavailable',
                    'message' => 'Paymos credentials for this refund environment are not configured.',
                ]);
            }

            $client = CredentialStore::buildClient($creds);

            $withdrawalId = trim((string) $row['withdrawal_id']);
            if ($withdrawalId === '') {
                try {
                    $discoveredId = self::discoverWithdrawalId(
                        $client,
                        (string) $row['invoice_id'],
                        (string) $row['external_order_id']
                    );
                } catch (\Throwable $e) {
                    $safeMessage = CredentialStore::redactSecrets(
                        $e->getMessage(),
                        [$creds['api_secret'], $creds['webhook_secret']]
                    );

                    return self::reply(502, [
                        'error' => 'paymos_api_error',
                        'message' => $safeMessage,
                    ]);
                }

                if ($discoveredId === null) {
                    return self::reply(404, [
                        'error' => 'refund_not_found_upstream',
                        'refund' => $row,
                        'message' => 'No matching Paymos refund was found yet for this intent.',
                    ]);
                }

                $lock->assertOwned();
                RefundStore::updateFromApi($refundId, ['withdrawal_id' => $discoveredId]);
                $row = RefundStore::findById($refundId);
                if ($row === null) {
                    return self::reply(500, ['error' => 'refund_record_missing']);
                }
            }

            return self::verifyAndProjectLocked($row, $creds, $client, $lock);
        } catch (\Throwable $e) {
            return self::reply(500, [
                'error' => 'refund_error',
                'message' => CredentialStore::redactSecrets($e->getMessage()),
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Perform fresh signed reads of both the refund and its invoice, verify via VerifiedRefund::fromApi(),
     * persist the latest state, and project completed refunds idempotently onto the LearnPress order.
     *
     * @param array<string, mixed> $row
     * @param array<string, string> $creds
     */
    private static function verifyAndProjectLocked(
        array $row,
        array $creds,
        Client $client,
        WordPressOrderLock $lock
    ): \WP_REST_Response {
        $refundId = (int) $row['id'];
        $withdrawalId = trim((string) $row['withdrawal_id']);
        $invoiceId = trim((string) $row['invoice_id']);

        if ($withdrawalId === '' || $invoiceId === '') {
            return self::reply(409, [
                'error' => 'verification_failed',
                'message' => 'Refund record is missing withdrawal_id or invoice_id.',
            ]);
        }

        try {
            $apiRefund = $client->refunds()->get($withdrawalId);
            $apiInvoice = $client->invoices()->get($invoiceId);
        } catch (\Throwable $e) {
            $safeMessage = CredentialStore::redactSecrets(
                $e->getMessage(),
                [$creds['api_secret'], $creds['webhook_secret']]
            );

            return self::reply(502, [
                'error' => 'paymos_api_error',
                'message' => $safeMessage,
            ]);
        }

        try {
            $verified = VerifiedRefund::fromApi($apiRefund, $apiInvoice, new \DateTimeImmutable());
        } catch (\UnexpectedValueException $e) {
            return self::reply(409, [
                'error' => 'verification_failed',
                'message' => $e->getMessage(),
            ]);
        }

        if ($verified->withdrawalId() !== $withdrawalId
            || $verified->invoiceId() !== $invoiceId
            || $verified->projectId() !== (string) $row['project_id']
            || $verified->environment() !== (string) $row['environment']
            || $verified->mode() !== (string) $row['mode']
            || $verified->externalOrderId() !== (string) $row['external_order_id']) {
            return self::reply(409, [
                'error' => 'verification_failed',
                'message' => 'Paymos refund evidence does not match the stored refund binding.',
            ]);
        }

        $lock->assertOwned();
        RefundStore::updateFromApi($refundId, $apiRefund);
        $updated = RefundStore::findById($refundId);
        if ($updated === null) {
            return self::reply(500, ['error' => 'refund_record_missing']);
        }

        if (RefundStates::cashState($verified->status()) === RefundStates::COMPLETED
            && (int) ($updated['projected'] ?? 0) === 0) {
            $lock->assertOwned();
            if (!self::projectRefund($updated, $verified)) {
                return self::reply(409, [
                    'error' => 'projection_failed',
                    'refund' => $updated,
                    'message' => 'Verified Paymos refund could not be projected onto the LearnPress order.',
                ]);
            }

            $reloaded = RefundStore::findById($refundId);
            if ($reloaded !== null) {
                $updated = $reloaded;
            }
        }

        return self::reply(200, [
            'status' => 'ok',
            'refund' => $updated,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function projectRefund(array $row, VerifiedRefund $verified): bool
    {
        $orderId = (int) $row['order_id'];
        $refundId = (int) $row['id'];
        $order = self::getOrder($orderId);
        if ($order === null) {
            return false;
        }

        $amountText = $verified->principalDecimal()
            . ' ' . strtoupper($verified->currency())
            . ' (' . $verified->network() . ')';

        if ($verified->mode() === RefundStates::FULL) {
            if (method_exists($order, 'has_status') && !$order->has_status('completed')) {
                $currentStatus = method_exists($order, 'get_status') ? (string) $order->get_status() : 'non-completed';
                self::addOrderNote(
                    $order,
                    'Paymos full refund completed: ' . $verified->withdrawalId()
                    . ' (' . $amountText . ', invoice ' . $verified->invoiceId()
                    . '). Order status "' . $currentStatus . '" was not completed and was preserved for manual review.'
                );
                RefundStore::markProjected($refundId);

                return true;
            }

            $order->update_status('refunded', false);
            if (method_exists($order, 'has_status') && !$order->has_status('refunded')) {
                return false;
            }

            self::addOrderNote(
                $order,
                'Paymos full refund completed: ' . $verified->withdrawalId()
                . ' (' . $amountText . ', invoice ' . $verified->invoiceId() . '). Order marked refunded.'
            );
            RefundStore::markProjected($refundId);

            return true;
        }

        if ($verified->mode() === RefundStates::OVERPAYMENT) {
            // Overpayment refund returns only the excess paid; LearnPress order stays completed.
            self::addOrderNote(
                $order,
                'Paymos overpayment refund completed: ' . $verified->withdrawalId()
                . ' (' . $amountText . ' excess returned for invoice ' . $verified->invoiceId() . '). Order status remains completed.'
            );
            RefundStore::markProjected($refundId);

            return true;
        }

        return false;
    }

    private static function discoverWithdrawalId(Client $client, string $invoiceId, string $externalOrderId): ?string
    {
        $filters = ['invoice_id' => $invoiceId];
        $seenCursors = [];

        for ($pageIndex = 0; $pageIndex < 5; $pageIndex++) {
            $page = $client->refunds()->listPage($filters);
            $items = isset($page['items']) && is_array($page['items']) ? $page['items'] : [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $ext = isset($item['external_order_id']) && is_string($item['external_order_id'])
                    ? trim($item['external_order_id'])
                    : '';
                $wid = isset($item['withdrawal_id']) && is_string($item['withdrawal_id'])
                    ? trim($item['withdrawal_id'])
                    : '';
                if ($ext === $externalOrderId && $wid !== '') {
                    return $wid;
                }
            }

            $nextCursor = isset($page['next_cursor']) && is_string($page['next_cursor']) && trim($page['next_cursor']) !== ''
                ? trim($page['next_cursor'])
                : null;
            if ($nextCursor === null || isset($seenCursors[$nextCursor])) {
                break;
            }

            $seenCursors[$nextCursor] = true;
            $filters['cursor'] = $nextCursor;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function jsonParams(\WP_REST_Request $request): array
    {
        if (method_exists($request, 'get_json_params')) {
            $params = $request->get_json_params();
            if (is_array($params) && $params !== []) {
                return $params;
            }
        }

        if (method_exists($request, 'get_body')) {
            $raw = (string) $request->get_body();
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        $fallback = [];
        if (method_exists($request, 'get_param')) {
            foreach (['order_id', 'mode', 'refund_id'] as $key) {
                $value = $request->get_param($key);
                if ($value !== null) {
                    $fallback[$key] = $value;
                }
            }
        }

        return $fallback;
    }

    private static function header(\WP_REST_Request $request, string $lower, string $canonical): ?string
    {
        $value = $request->get_header($lower);
        if (!is_string($value) || $value === '') {
            $value = $request->get_header($canonical);
        }

        return is_string($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function reply(int $statusCode, array $body): \WP_REST_Response
    {
        $response = new \WP_REST_Response($body, $statusCode);
        if (method_exists($response, 'header')) {
            $response->header('Cache-Control', 'private, no-store');
        }

        return $response;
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
     */
    private static function addOrderNote($order, string $note): void
    {
        if (is_object($order) && method_exists($order, 'add_note')) {
            $order->add_note($note);
        }
    }

    private static function currentBlogId(): int
    {
        return function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1;
    }
}
