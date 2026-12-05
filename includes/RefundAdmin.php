<?php

declare(strict_types=1);

namespace PaymosLearnPress;

use PaymosLearnPressVendor\Paymos\Plugin\RefundStates;

defined('ABSPATH') || exit;

final class RefundAdmin
{
    public const MENU_SLUG = 'paymos-learnpress-refunds';
    public const SCRIPT_HANDLE = 'paymos-learnpress-refunds';

    public static function register(): void
    {
        if (function_exists('add_action')) {
            add_action('admin_menu', [self::class, 'addMenu'], 20);
            add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        }
    }

    public static function addMenu(): void
    {
        if (!function_exists('add_submenu_page')) {
            return;
        }

        add_submenu_page(
            'learn_press',
            self::translate('Paymos Refunds'),
            self::translate('Paymos Refunds'),
            'manage_options',
            self::MENU_SLUG,
            [self::class, 'renderPage']
        );
    }

    public static function enqueue(string $hookSuffix = ''): void
    {
        if ($hookSuffix !== '' && strpos($hookSuffix, self::MENU_SLUG) === false) {
            return;
        }

        if (function_exists('current_user_can') && !current_user_can('manage_options')) {
            return;
        }

        if (!function_exists('wp_enqueue_script') || !function_exists('wp_localize_script')) {
            return;
        }

        $scriptUrl = (function_exists('plugin_dir_url') && defined('PAYMOS_LP_PLUGIN_FILE'))
            ? (string) plugin_dir_url(PAYMOS_LP_PLUGIN_FILE) . 'assets/js/refunds.js'
            : 'assets/js/refunds.js';
        $version = defined('PAYMOS_LP_PLUGIN_VERSION') ? (string) PAYMOS_LP_PLUGIN_VERSION : '1.0.0';
        $namespace = defined('PAYMOS_LP_REST_NAMESPACE') ? (string) PAYMOS_LP_REST_NAMESPACE : 'paymos-learnpress/v1';

        $createUrl = function_exists('rest_url')
            ? (string) rest_url($namespace . '/refunds/create')
            : '/index.php?rest_route=/' . $namespace . '/refunds/create';
        $syncUrl = function_exists('rest_url')
            ? (string) rest_url($namespace . '/refunds/sync')
            : '/index.php?rest_route=/' . $namespace . '/refunds/sync';

        wp_enqueue_script(self::SCRIPT_HANDLE, $scriptUrl, [], $version, true);
        wp_localize_script(self::SCRIPT_HANDLE, 'PaymosLearnPressRefunds', [
            'createUrl' => $createUrl,
            'syncUrl' => $syncUrl,
            'nonce' => function_exists('wp_create_nonce') ? (string) wp_create_nonce('wp_rest') : '',
            'confirmFull' => self::translate('Initiate a full Paymos refund for this LearnPress order? Paymos calculates the amount and returns funds to the original sender.'),
            'confirmOverpayment' => self::translate('Initiate a Paymos overpayment refund? Only the excess amount is returned and the LearnPress order stays completed.'),
            'working' => self::translate('Processing Paymos refund request...'),
            'failed' => self::translate('Paymos refund request failed. Please review the message and try again.'),
            'succeeded' => self::translate('Paymos refund updated. Reloading...'),
        ]);
    }

    public static function renderPage(): void
    {
        if (function_exists('current_user_can') && !current_user_can('manage_options')) {
            if (function_exists('wp_die')) {
                wp_die(self::escHtml(self::translate('You do not have permission to manage Paymos refunds.')), '', ['response' => 403]);
            }

            return;
        }

        echo '<div class="wrap" id="paymos-lp-refunds">';
        echo '<h1>' . self::escHtml(self::translate('Paymos Refunds for LearnPress')) . '</h1>';

        if (!Install::ready()) {
            echo '<div class="notice notice-warning"><p>'
                . self::escHtml(self::translate('Paymos LearnPress database tables are not initialized yet.'))
                . '</p></div></div>';

            return;
        }

        $blogId = function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1;
        $attempts = AttemptStore::listSettledForAdmin($blogId, 50);
        $refunds = RefundStore::listRecent($blogId, 50);

        echo '<div class="notice" id="paymos-lp-refund-notice" hidden="hidden"><p></p></div>';

        echo '<h2>' . self::escHtml(self::translate('Settled Paymos Orders')) . '</h2>';
        if ($attempts === []) {
            echo '<p>' . self::escHtml(self::translate('No settled Paymos orders found yet.')) . '</p>';
        } else {
            echo '<table class="widefat striped">';
            echo '<thead><tr>';
            echo '<th>' . self::escHtml(self::translate('Order ID')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Invoice ID')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Environment')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Amount')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Status')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Actions')) . '</th>';
            echo '</tr></thead><tbody>';

            foreach ($attempts as $attempt) {
                $orderId = (int) $attempt['order_id'];
                $invoiceId = (string) $attempt['invoice_id'];
                $environment = (string) $attempt['environment'];
                $amount = (string) $attempt['amount'] . ' ' . strtoupper((string) $attempt['currency']);
                $status = (string) $attempt['status'];

                $hasFull = RefundStore::hasActiveOrCompleted($blogId, $orderId, RefundStates::FULL);
                $hasOverpayment = RefundStore::hasActiveOrCompleted($blogId, $orderId, RefundStates::OVERPAYMENT);

                echo '<tr>';
                echo '<td>#' . self::escHtml((string) $orderId) . '</td>';
                echo '<td><code>' . self::escHtml($invoiceId) . '</code></td>';
                echo '<td>' . self::escHtml($environment) . '</td>';
                echo '<td>' . self::escHtml($amount) . '</td>';
                echo '<td>' . self::escHtml($status) . '</td>';
                echo '<td>';
                echo '<button type="button" class="button paymos-lp-refund-create" data-order-id="'
                    . self::escAttr((string) $orderId) . '" data-mode="full"'
                    . ($hasFull ? ' disabled="disabled"' : '') . '>'
                    . self::escHtml(self::translate('Full Refund')) . '</button> ';

                if ($status === 'paid_over') {
                    echo '<button type="button" class="button paymos-lp-refund-create" data-order-id="'
                        . self::escAttr((string) $orderId) . '" data-mode="overpayment"'
                        . ($hasOverpayment ? ' disabled="disabled"' : '') . '>'
                        . self::escHtml(self::translate('Overpayment Refund')) . '</button>';
                }

                echo '</td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
        }

        echo '<h2>' . self::escHtml(self::translate('Refund Records')) . '</h2>';
        if ($refunds === []) {
            echo '<p>' . self::escHtml(self::translate('No Paymos refunds recorded yet.')) . '</p>';
        } else {
            echo '<table class="widefat striped">';
            echo '<thead><tr>';
            echo '<th>' . self::escHtml(self::translate('Refund ID')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Order ID')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Invoice ID')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Mode')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Withdrawal ID')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Amount')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Status')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Projected')) . '</th>';
            echo '<th>' . self::escHtml(self::translate('Actions')) . '</th>';
            echo '</tr></thead><tbody>';

            foreach ($refunds as $refund) {
                $refundId = (int) $refund['id'];
                $orderId = (int) $refund['order_id'];
                $invoiceId = (string) $refund['invoice_id'];
                $mode = (string) $refund['mode'];
                $withdrawalId = (string) $refund['withdrawal_id'];
                $amountStr = trim((string) $refund['amount'] . ' ' . strtoupper((string) $refund['currency']));
                $status = (string) $refund['status'];
                $projected = (int) $refund['projected'] === 1
                    ? self::translate('Yes')
                    : self::translate('No');

                echo '<tr>';
                echo '<td>#' . self::escHtml((string) $refundId) . '</td>';
                echo '<td>#' . self::escHtml((string) $orderId) . '</td>';
                echo '<td><code>' . self::escHtml($invoiceId) . '</code></td>';
                echo '<td>' . self::escHtml($mode) . '</td>';
                echo '<td><code>' . self::escHtml($withdrawalId !== '' ? $withdrawalId : '-') . '</code></td>';
                echo '<td>' . self::escHtml($amountStr !== '' ? $amountStr : '-') . '</td>';
                echo '<td>' . self::escHtml($status) . '</td>';
                echo '<td>' . self::escHtml($projected) . '</td>';
                echo '<td>';
                echo '<button type="button" class="button paymos-lp-refund-sync" data-refund-id="'
                    . self::escAttr((string) $refundId) . '">'
                    . self::escHtml(self::translate('Sync Status')) . '</button>';
                echo '</td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
        }

        echo '</div>';
    }

    private static function translate(string $text): string
    {
        if (function_exists('__')) {
            return (string) __($text, 'paymos-stablecoin-payments-for-learnpress');
        }

        return $text;
    }

    private static function escHtml(string $value): string
    {
        if (function_exists('esc_html')) {
            return (string) esc_html($value);
        }

        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private static function escAttr(string $value): string
    {
        if (function_exists('esc_attr')) {
            return (string) esc_attr($value);
        }

        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
