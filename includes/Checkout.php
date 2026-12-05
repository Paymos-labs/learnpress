<?php

declare(strict_types=1);

namespace PaymosLearnPress;

use PaymosLearnPressVendor\Paymos\Plugin\AmountGuard;
use PaymosLearnPressVendor\Paymos\Plugin\InvoiceReplacement;
use PaymosLearnPressVendor\Paymos\Plugin\StatusMapper;

defined('ABSPATH') || exit;

final class Checkout
{
    public const TRUSTED_CHECKOUT_ORIGIN = 'https://checkout.paymos.io';

    /**
     * Start or resume Paymos Hosted Checkout for a LearnPress order.
     *
     * @return array<string, mixed>
     */
    public static function start(int $orderId, ?Gateway $gateway = null): array
    {
        if (!Install::ready()) {
            return self::fail('Paymos gateway is not ready yet. Please contact the site administrator.');
        }

        if ($orderId <= 0) {
            return self::fail('Invalid LearnPress order ID.');
        }

        $order = self::getOrder($orderId);
        if ($order === null) {
            return self::fail('LearnPress order could not be found.');
        }

        if (!self::orderHasStatus($order, ['pending', 'processing'])) {
            return self::fail('Only pending or processing LearnPress orders can start a Paymos payment.');
        }

        $blogId = self::currentBlogId();
        $creds = CredentialStore::active($blogId);
        if ($creds === null) {
            return self::fail('Paymos gateway credentials are not configured.');
        }

        $amount = Money::formatOrderTotal($order);
        $currency = method_exists($order, 'get_currency')
            ? Money::normalizeCurrency($order->get_currency())
            : null;
        if ($amount === null || $currency === null) {
            return self::fail('Order total or currency is invalid for Paymos checkout.');
        }

        try {
            $lock = AttemptStore::lock($orderId);
            if (!$lock->acquire()) {
                return self::fail('Another payment action is already in progress for this order. Please try again.');
            }
        } catch (\Throwable $e) {
            return self::fail('Unable to acquire payment lock for this order. Please try again.');
        }

        try {
            $lock->assertOwned();

            $freshOrder = self::getOrder($orderId);
            if ($freshOrder !== null) {
                $order = $freshOrder;
            }

            if (!self::orderHasStatus($order, ['pending', 'processing'])) {
                return self::fail('Only pending or processing LearnPress orders can start a Paymos payment.');
            }

            $amount = Money::formatOrderTotal($order);
            $currency = method_exists($order, 'get_currency')
                ? Money::normalizeCurrency($order->get_currency())
                : null;
            if ($amount === null || $currency === null) {
                return self::fail('Order total or currency is invalid for Paymos checkout.');
            }

            $latest = AttemptStore::latestForOrder($blogId, $orderId);
            if ($latest !== null) {
                if ((int) ($latest['manual_review'] ?? 0) === 1) {
                    return self::fail('A previous Paymos payment attempt requires manual review before retrying.');
                }

                $latestStatus = isset($latest['status']) ? (string) $latest['status'] : '';
                $latestInvoiceId = isset($latest['invoice_id']) ? (string) $latest['invoice_id'] : '';
                $latestCheckoutUrl = isset($latest['checkout_url']) ? (string) $latest['checkout_url'] : '';

                $canReuse = !StatusMapper::isFinalStatus($latestStatus)
                    && (string) $latest['environment'] === $creds['environment']
                    && (string) $latest['project_id'] === $creds['project_id']
                    && AmountGuard::amountsEqual((string) $latest['amount'], $amount)
                    && strtoupper(trim((string) $latest['currency'])) === $currency
                    && self::isTrustedCheckoutUrl($latestCheckoutUrl, $latestInvoiceId);

                if ($canReuse) {
                    self::emptyCart();

                    return [
                        'result' => 'success',
                        'redirect' => $latestCheckoutUrl,
                    ];
                }

                // Fail-closed closure of the previous invoice before cutting any replacement (BUG-166).
                $previousEnv = (string) $latest['environment'];
                $replacement = new InvoiceReplacement(static function () use ($previousEnv, $blogId) {
                    $previousCreds = CredentialStore::forEnvironment($previousEnv, $blogId);
                    if ($previousCreds === null) {
                        throw new \RuntimeException('Paymos credentials for the previous payment environment are not configured.');
                    }

                    return CredentialStore::buildClient($previousCreds);
                });

                $closeResult = $replacement->close($latestInvoiceId, $latestStatus);
                $lock->assertOwned();

                if (!$closeResult->isClosed()) {
                    AttemptStore::markManualReview((int) $latest['id']);
                    self::addOrderNote($order, $closeResult->summary());

                    return self::fail('A previous Paymos payment attempt could not be closed. Manual review is required before retrying.');
                }

                if ($closeResult->status() !== '' && $closeResult->status() !== $latestStatus) {
                    AttemptStore::updateStatus((int) $latest['id'], $closeResult->status());
                }
            }

            $nextGen = AttemptStore::nextGeneration($blogId, $orderId);
            $externalOrderId = 'lp_' . $orderId . '_' . $nextGen . '_' . bin2hex(random_bytes(8));

            $client = CredentialStore::buildClient($creds);
            try {
                $invoice = $client->invoices()->create([
                    'project_id' => $creds['project_id'],
                    'amount' => $amount,
                    'currency' => $currency,
                    'external_order_id' => $externalOrderId,
                ]);
            } catch (\Throwable $e) {
                $safeError = CredentialStore::redactSecrets(
                    $e->getMessage(),
                    [$creds['api_secret'], $creds['webhook_secret']]
                );
                self::addOrderNote($order, 'Paymos invoice creation failed: ' . $safeError);

                return self::fail('Unable to start Paymos checkout right now. Please try again.');
            }

            $invoiceId = isset($invoice['invoice_id']) && is_string($invoice['invoice_id'])
                ? trim($invoice['invoice_id'])
                : '';

            $checkoutUrl = '';
            if (isset($invoice['payment_url']) && is_string($invoice['payment_url']) && trim($invoice['payment_url']) !== '') {
                $checkoutUrl = trim($invoice['payment_url']);
            } elseif (isset($invoice['checkout_url']) && is_string($invoice['checkout_url']) && trim($invoice['checkout_url']) !== '') {
                $checkoutUrl = trim($invoice['checkout_url']);
            }

            if ($invoiceId === '' || !self::isTrustedCheckoutUrl($checkoutUrl, $invoiceId)) {
                self::addOrderNote($order, 'Paymos returned an invalid or untrusted checkout URL; redirect was blocked.');

                return self::fail('Paymos returned an untrusted checkout URL. Please contact support.');
            }

            $status = isset($invoice['status']) && is_string($invoice['status']) && trim($invoice['status']) !== ''
                ? strtolower(trim($invoice['status']))
                : 'awaiting_client';

            $lock->assertOwned();

            AttemptStore::create([
                'blog_id' => $blogId,
                'order_id' => $orderId,
                'generation' => $nextGen,
                'environment' => $creds['environment'],
                'project_id' => $creds['project_id'],
                'invoice_id' => $invoiceId,
                'external_order_id' => $externalOrderId,
                'amount' => $amount,
                'currency' => $currency,
                'checkout_url' => $checkoutUrl,
                'status' => $status,
                'manual_review' => 0,
                'paid_late_noted' => 0,
            ]);

            self::addOrderNote(
                $order,
                'Paymos invoice ' . $invoiceId . ' created (' . $amount . ' ' . $currency . ', ' . $creds['environment'] . '). Awaiting customer payment.'
            );

            self::emptyCart();

            return [
                'result' => 'success',
                'redirect' => $checkoutUrl,
            ];
        } catch (\Throwable $e) {
            $safeError = CredentialStore::redactSecrets(
                $e->getMessage(),
                [$creds['api_secret'], $creds['webhook_secret']]
            );
            self::addOrderNote($order, 'Paymos checkout aborted: ' . $safeError);

            return self::fail('Unable to complete Paymos checkout setup. Please try again.');
        } finally {
            $lock->release();
        }
    }

    public static function isTrustedCheckoutUrl(string $url, string $invoiceId): bool
    {
        $invoiceId = trim($invoiceId);
        if ($invoiceId === '' || preg_match('/[\x00-\x1F\x7F\/\\\\?#]/', $invoiceId) === 1) {
            return false;
        }

        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = wp_parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'], $parts['path'])) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            return false;
        }

        if (strtolower((string) $parts['scheme']) !== 'https'
            || strtolower((string) $parts['host']) !== 'checkout.paymos.io') {
            return false;
        }

        $expectedPath = '/invoice/' . rawurlencode($invoiceId);
        if ((string) $parts['path'] !== $expectedPath) {
            return false;
        }

        return !isset($parts['query']) || $parts['query'] === '';
    }

    /**
     * @return array<string, string>
     */
    private static function fail(string $message): array
    {
        return [
            'result' => 'fail',
            'message' => $message,
        ];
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

        if (method_exists($order, 'get_status')) {
            $raw = strtolower(trim((string) $order->get_status()));
            $normalized = strncmp($raw, 'lp-', 3) === 0 ? substr($raw, 3) : $raw;

            return in_array($normalized, $statuses, true);
        }

        return false;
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

    private static function emptyCart(): void
    {
        $lp = null;
        if (function_exists('LP')) {
            $lp = LP();
        } elseif (function_exists('LearnPress')) {
            $lp = LearnPress();
        } elseif (class_exists('\LearnPress') && method_exists('\LearnPress', 'instance')) {
            $lp = \LearnPress::instance();
        }

        if (is_object($lp) && isset($lp->cart) && is_object($lp->cart) && method_exists($lp->cart, 'empty_cart')) {
            $lp->cart->empty_cart();
        }
    }

    private static function currentBlogId(): int
    {
        return function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1;
    }
}
