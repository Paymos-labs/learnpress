<?php

declare(strict_types=1);

namespace PaymosLearnPress;

use PaymosLearnPressVendor\Paymos\Exception\ApiException;
use PaymosLearnPressVendor\Paymos\Plugin\EnvironmentGuard;
use PaymosLearnPressVendor\Paymos\Plugin\InvoiceReverseVerifier;
use PaymosLearnPressVendor\Paymos\Webhook\WebhookEvent;
use PaymosLearnPressVendor\Paymos\Webhook\WebhookVerifier;

defined('ABSPATH') || exit;

final class WebhookController
{
    public const MAX_BODY_BYTES = 65536;
    public const MAX_SIGNATURE_BYTES = 768;

    public static function registerRoutes(): void
    {
        if (!function_exists('register_rest_route')) {
            return;
        }

        $namespace = defined('PAYMOS_LP_REST_NAMESPACE')
            ? (string) PAYMOS_LP_REST_NAMESPACE
            : 'paymos-learnpress/v1';

        register_rest_route($namespace, '/webhook', [
            'methods' => 'POST',
            'permission_callback' => '__return_true',
            'callback' => [self::class, 'handle'],
        ]);
    }

    public static function handle(\WP_REST_Request $request): \WP_REST_Response
    {
        if (!Install::ready()) {
            return self::reply(503, 'unavailable');
        }

        $raw = (string) $request->get_body();
        if ($raw === '') {
            return self::reply(400, 'invalid_body');
        }
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            return self::reply(413, 'payload_too_large');
        }

        $signature = self::header($request, 'x-webhook-signature', 'X-Webhook-Signature');
        if ($signature === null || trim($signature) === '' || strlen($signature) > self::MAX_SIGNATURE_BYTES) {
            return self::reply(401, 'invalid_signature');
        }

        $blogId = self::currentBlogId();
        $configuredCreds = [];
        $verifiedEnvs = [];

        foreach (['live', 'sandbox'] as $env) {
            $creds = CredentialStore::forEnvironment($env, $blogId);
            if ($creds === null) {
                continue;
            }
            $configuredCreds[$env] = $creds;

            try {
                if ((new WebhookVerifier($creds['webhook_secret']))->verify($signature, $raw)) {
                    $verifiedEnvs[$env] = $creds;
                }
            } catch (\Throwable $e) {
                // Treat invalid verifier state as non-matching signature.
            }
        }

        if ($configuredCreds === []) {
            return self::reply(503, 'unavailable');
        }

        if ($verifiedEnvs === []) {
            return self::reply(401, 'invalid_signature');
        }

        $payload = json_decode($raw, true, 32);
        if (!self::isValidEnvelope($payload)) {
            return self::reply(400, 'invalid_event');
        }

        $eventId = trim((string) $payload['event_id']);
        $eventType = trim((string) $payload['event_type']);

        $headerWebhookId = self::header($request, 'x-webhook-id', 'X-Webhook-Id');
        if ($headerWebhookId !== null && trim($headerWebhookId) !== '' && trim($headerWebhookId) !== $eventId) {
            return self::reply(400, 'invalid_event');
        }

        $webhookEvent = new WebhookEvent($payload);
        if (!$webhookEvent->isInvoiceEvent()) {
            return self::reply(200, 'ignored');
        }

        $invoiceId = trim($webhookEvent->invoiceId());
        $externalOrderId = trim($webhookEvent->externalOrderId());

        $attempt = $invoiceId !== '' ? AttemptStore::findByInvoiceId($blogId, $invoiceId) : null;
        if ($attempt === null && $externalOrderId !== '') {
            $attempt = AttemptStore::findByExternalOrderId($blogId, $externalOrderId);
        }
        if ($attempt === null) {
            return self::reply(200, 'ignored');
        }

        $attemptEnv = isset($attempt['environment']) ? (string) $attempt['environment'] : '';
        if (!isset($verifiedEnvs[$attemptEnv])) {
            return self::reply(401, 'invalid_signature');
        }

        $rawIsTest = array_key_exists('is_test', $payload['data']) ? $payload['data']['is_test'] : null;
        if (!EnvironmentGuard::matchesIsTest($rawIsTest, $attemptEnv)) {
            return self::reply(400, 'invalid_event');
        }

        $creds = $verifiedEnvs[$attemptEnv];

        $orderId = (int) $attempt['order_id'];
        try {
            $lock = AttemptStore::lock($orderId);
            if (!$lock->acquire()) {
                return self::reply(409, 'busy');
            }
        } catch (\Throwable $e) {
            return self::reply(409, 'busy');
        }

        try {
            $lock->assertOwned();

            if (EventStore::has($blogId, $eventId)) {
                return self::reply(200, 'duplicate');
            }

            $currentAttempt = AttemptStore::findById((int) $attempt['id']);
            if ($currentAttempt === null) {
                return self::reply(200, 'ignored');
            }

            $client = CredentialStore::buildClient($creds);
            $attemptExpected = [
                'invoice_id' => (string) $currentAttempt['invoice_id'],
                'project_id' => (string) $currentAttempt['project_id'],
                'environment' => (string) $currentAttempt['environment'],
                'external_order_id' => (string) $currentAttempt['external_order_id'],
                'amount' => (string) $currentAttempt['amount'],
                'currency' => (string) $currentAttempt['currency'],
            ];

            try {
                $result = (new InvoiceReverseVerifier($client))->verify($webhookEvent, $attemptExpected);
            } catch (ApiException $e) {
                $code = $e->statusCode();
                if ($code >= 400 && $code < 500 && $code !== 408 && $code !== 429) {
                    $lock->assertOwned();
                    AttemptStore::markManualReview((int) $currentAttempt['id']);
                    self::addManualReviewNote(
                        $orderId,
                        'Paymos manual review required: reverse verification returned permanent API error HTTP '
                        . $code . ' for invoice ' . (string) $currentAttempt['invoice_id'] . '.'
                    );
                    EventStore::record($blogId, $eventId, $eventType, (string) $currentAttempt['invoice_id']);

                    return self::reply(200, 'manual_review');
                }

                return self::reply(503, 'upstream_unavailable');
            } catch (\Throwable $e) {
                return self::reply(503, 'upstream_unavailable');
            }

            if (!$result->isVerified()) {
                $lock->assertOwned();
                AttemptStore::markManualReview((int) $currentAttempt['id']);
                $reason = $result->reason() !== '' ? $result->reason() : 'reverse_verification_failed';
                self::addManualReviewNote(
                    $orderId,
                    'Paymos manual review required: reverse verification mismatch (' . $reason
                    . ') for invoice ' . (string) $currentAttempt['invoice_id'] . '.'
                );
                EventStore::record($blogId, $eventId, $eventType, (string) $currentAttempt['invoice_id']);

                return self::reply(200, 'manual_review');
            }

            $lock->assertOwned();

            $activeEnv = CredentialStore::activeEnvironment();
            $outcome = Settlement::applyInvoiceState($currentAttempt, $result->invoice(), $eventType);

            $lock->assertOwned();
            EventStore::record($blogId, $eventId, $eventType, (string) $currentAttempt['invoice_id']);

            if (
                $outcome === 'environment_mismatch'
                || $outcome === 'environment_mismatch_ignored'
                || !EnvironmentGuard::isSettlementAllowed((string) $currentAttempt['environment'], $activeEnv)
            ) {
                return self::reply(200, 'environment_mismatch');
            }

            return self::reply(200, 'ok');
        } catch (\Throwable $e) {
            return self::reply(409, 'busy');
        } finally {
            $lock->release();
        }
    }

    /**
     * @param mixed $payload
     */
    private static function isValidEnvelope($payload): bool
    {
        if (!is_array($payload)) {
            return false;
        }

        if (!isset($payload['event_id']) || !is_string($payload['event_id']) || trim($payload['event_id']) === '') {
            return false;
        }

        if (!isset($payload['event_type']) || !is_string($payload['event_type']) || trim($payload['event_type']) === '') {
            return false;
        }

        if (!isset($payload['data']) || !is_array($payload['data'])) {
            return false;
        }

        if (array_key_exists('version', $payload) && (!is_int($payload['version']) || $payload['version'] < 1)) {
            return false;
        }

        if (array_key_exists('occurred_at', $payload) && (!is_int($payload['occurred_at']) || $payload['occurred_at'] < 0)) {
            return false;
        }

        return true;
    }

    private static function header(\WP_REST_Request $request, string $lower, string $canonical): ?string
    {
        $value = $request->get_header($lower);
        if (!is_string($value) || $value === '') {
            $value = $request->get_header($canonical);
        }

        return is_string($value) ? $value : null;
    }

    private static function reply(int $statusCode, string $status): \WP_REST_Response
    {
        $response = new \WP_REST_Response(['status' => $status], $statusCode);
        if (method_exists($response, 'header')) {
            $response->header('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    private static function addManualReviewNote(int $orderId, string $note): void
    {
        if ($orderId <= 0) {
            return;
        }
        $order = null;
        if (function_exists('learn_press_get_order')) {
            $candidate = learn_press_get_order($orderId);
            if (is_object($candidate)) {
                $order = $candidate;
            }
        } elseif (class_exists('\LP_Order')) {
            $candidate = new \LP_Order($orderId);
            if (is_object($candidate) && method_exists($candidate, 'get_id') && (int) $candidate->get_id() > 0) {
                $order = $candidate;
            }
        }
        if ($order !== null && method_exists($order, 'add_note')) {
            $order->add_note($note);
        }
    }

    private static function currentBlogId(): int
    {
        return function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1;
    }
}
