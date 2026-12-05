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
            __('Paymos Refunds', 'paymos-stablecoin-payments-for-learnpress'),
            __('Paymos Refunds', 'paymos-stablecoin-payments-for-learnpress'),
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
            'confirmFull' => __('Initiate a full Paymos refund for this LearnPress order? Paymos calculates the amount and returns funds to the original sender.', 'paymos-stablecoin-payments-for-learnpress'),
            'confirmOverpayment' => __('Initiate a Paymos overpayment refund? Only the excess amount is returned and the LearnPress order stays completed.', 'paymos-stablecoin-payments-for-learnpress'),
            'working' => __('Processing Paymos refund request...', 'paymos-stablecoin-payments-for-learnpress'),
            'failed' => __('Paymos refund request failed. Please review the message and try again.', 'paymos-stablecoin-payments-for-learnpress'),
            'succeeded' => __('Paymos refund updated. Reloading...', 'paymos-stablecoin-payments-for-learnpress'),
        ]);
    }

    public static function renderPage(): void
    {
        if (function_exists('current_user_can') && !current_user_can('manage_options')) {
            if (function_exists('wp_die')) {
                wp_die(
                    esc_html__('You do not have permission to manage Paymos refunds.', 'paymos-stablecoin-payments-for-learnpress'),
                    '',
                    ['response' => 403]
                );
            }

            return;
        }

        echo '<div class="wrap" id="paymos-lp-refunds">';
        echo '<h1>' . esc_html__('Paymos Refunds for LearnPress', 'paymos-stablecoin-payments-for-learnpress') . '</h1>';

        if (!Install::ready()) {
            echo '<div class="notice notice-warning"><p>'
                . esc_html__('Paymos LearnPress database tables are not initialized yet.', 'paymos-stablecoin-payments-for-learnpress')
                . '</p></div></div>';

            return;
        }

        $blogId = function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1;
        $attempts = AttemptStore::listSettledForAdmin($blogId, 50);
        $refunds = RefundStore::listRecent($blogId, 50);

        echo '<div class="notice" id="paymos-lp-refund-notice" hidden="hidden"><p></p></div>';

        echo '<h2>' . esc_html__('Settled Paymos Orders', 'paymos-stablecoin-payments-for-learnpress') . '</h2>';
        if ($attempts === []) {
            echo '<p>' . esc_html__('No settled Paymos orders found yet.', 'paymos-stablecoin-payments-for-learnpress') . '</p>';
        } else {
            echo '<table class="widefat striped">';
            echo '<thead><tr>';
            echo '<th>' . esc_html__('Order ID', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Invoice ID', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Environment', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Amount', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Status', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Actions', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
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
                echo '<td>#' . esc_html((string) $orderId) . '</td>';
                echo '<td><code>' . esc_html($invoiceId) . '</code></td>';
                echo '<td>' . esc_html($environment) . '</td>';
                echo '<td>' . esc_html($amount) . '</td>';
                echo '<td>' . esc_html($status) . '</td>';
                echo '<td>';
                echo '<button type="button" class="button paymos-lp-refund-create" data-order-id="'
                    . esc_attr((string) $orderId) . '" data-mode="full"'
                    . ($hasFull ? ' disabled="disabled"' : '') . '>'
                    . esc_html__('Full Refund', 'paymos-stablecoin-payments-for-learnpress') . '</button> ';

                if ($status === 'paid_over') {
                    echo '<button type="button" class="button paymos-lp-refund-create" data-order-id="'
                        . esc_attr((string) $orderId) . '" data-mode="overpayment"'
                        . ($hasOverpayment ? ' disabled="disabled"' : '') . '>'
                        . esc_html__('Overpayment Refund', 'paymos-stablecoin-payments-for-learnpress') . '</button>';
                }

                echo '</td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
        }

        echo '<h2>' . esc_html__('Refund Records', 'paymos-stablecoin-payments-for-learnpress') . '</h2>';
        if ($refunds === []) {
            echo '<p>' . esc_html__('No Paymos refunds recorded yet.', 'paymos-stablecoin-payments-for-learnpress') . '</p>';
        } else {
            echo '<table class="widefat striped">';
            echo '<thead><tr>';
            echo '<th>' . esc_html__('Refund ID', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Order ID', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Invoice ID', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Mode', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Withdrawal ID', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Amount', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Status', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Projected', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
            echo '<th>' . esc_html__('Actions', 'paymos-stablecoin-payments-for-learnpress') . '</th>';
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
                    ? __('Yes', 'paymos-stablecoin-payments-for-learnpress')
                    : __('No', 'paymos-stablecoin-payments-for-learnpress');

                echo '<tr>';
                echo '<td>#' . esc_html((string) $refundId) . '</td>';
                echo '<td>#' . esc_html((string) $orderId) . '</td>';
                echo '<td><code>' . esc_html($invoiceId) . '</code></td>';
                echo '<td>' . esc_html($mode) . '</td>';
                echo '<td><code>' . esc_html($withdrawalId !== '' ? $withdrawalId : '-') . '</code></td>';
                echo '<td>' . esc_html($amountStr !== '' ? $amountStr : '-') . '</td>';
                echo '<td>' . esc_html($status) . '</td>';
                echo '<td>' . esc_html($projected) . '</td>';
                echo '<td>';
                echo '<button type="button" class="button paymos-lp-refund-sync" data-refund-id="'
                    . esc_attr((string) $refundId) . '">'
                    . esc_html__('Sync Status', 'paymos-stablecoin-payments-for-learnpress') . '</button>';
                echo '</td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
        }

        echo '</div>';
    }
}
