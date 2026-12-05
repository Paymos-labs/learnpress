<?php

declare(strict_types=1);

namespace PaymosLearnPress;

defined('ABSPATH') || exit;

final class Money
{
    /**
     * Extract and format a positive canonical plain decimal string from a LearnPress order.
     *
     * @param mixed $order
     */
    public static function formatOrderTotal($order): ?string
    {
        if (!is_object($order) || !method_exists($order, 'get_total')) {
            return null;
        }

        return self::formatAmount($order->get_total());
    }

    /**
     * Format a positive scalar amount as a canonical plain decimal without float drift.
     *
     * @param mixed $amount
     */
    public static function formatAmount($amount): ?string
    {
        if (is_int($amount)) {
            return $amount > 0 ? (string) $amount : null;
        }

        if (is_float($amount)) {
            if (!is_finite($amount) || $amount <= 0.0) {
                return null;
            }
            if ($amount < 1.0) {
                $raw = sprintf('%.12F', $amount);
            } elseif ($amount < 1000000.0) {
                $raw = sprintf('%.8F', $amount);
            } else {
                $raw = sprintf('%.4F', $amount);
            }
        } elseif (is_string($amount)) {
            $raw = trim($amount);
        } else {
            return null;
        }

        if ($raw === '' || strlen($raw) > 64) {
            return null;
        }

        if (preg_match('/\A[+]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)\z/', $raw) !== 1) {
            return null;
        }

        if ($raw[0] === '+') {
            $raw = substr($raw, 1);
        }

        if (strpos($raw, '.') === false) {
            $intPart = ltrim($raw, '0');
            if ($intPart === '') {
                return null;
            }

            return $intPart;
        }

        $parts = explode('.', $raw, 2);
        $intPart = ltrim($parts[0], '0');
        if ($intPart === '') {
            $intPart = '0';
        }
        $fracPart = rtrim($parts[1], '0');

        $canonical = $fracPart === '' ? $intPart : $intPart . '.' . $fracPart;

        return $canonical === '0' ? null : $canonical;
    }

    /**
     * Normalize a LearnPress currency code to canonical ASCII uppercase.
     *
     * @param mixed $currency
     */
    public static function normalizeCurrency($currency): ?string
    {
        if (!is_string($currency)) {
            return null;
        }

        $code = strtoupper(trim($currency));
        if (preg_match('/\A[A-Z][A-Z0-9]{2,15}\z/', $code) !== 1) {
            return null;
        }

        return $code;
    }
}
