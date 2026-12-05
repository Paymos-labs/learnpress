<?php

declare(strict_types=1);

namespace PaymosLearnPress;

defined('ABSPATH') || exit;

final class Plugin
{
    public static function registerHooks(): void
    {
        if (function_exists('add_filter')) {
            add_filter('learn-press/payment-methods', [self::class, 'registerGateway']);
            add_filter('pre_update_option_learn_press_paymos', [CredentialStore::class, 'sanitizeOption'], 10, 2);
        }

        if (function_exists('add_action')) {
            add_action('admin_init', [Install::class, 'maybeUpgrade']);
            add_action('rest_api_init', [WebhookController::class, 'registerRoutes']);
            add_action('rest_api_init', [RefundController::class, 'registerRoutes']);
        }

        if (class_exists(Reconciler::class)) {
            Reconciler::registerHooks();
        }

        if (class_exists(RefundAdmin::class)) {
            RefundAdmin::register();
        }
    }

    /**
     * @param mixed $methods
     * @return array<string, mixed>
     */
    public static function registerGateway($methods): array
    {
        if (!is_array($methods)) {
            $methods = [];
        }

        if (!self::supportsLearnPress()) {
            return $methods;
        }

        if (!isset($methods['paymos'])) {
            $methods['paymos'] = Gateway::class;
        }

        return $methods;
    }

    public static function supportsLearnPress(): bool
    {
        if (!class_exists('\LP_Gateway_Abstract') || !class_exists('\LP_Order')) {
            return false;
        }

        if (defined('LEARNPRESS_VERSION') && is_string(LEARNPRESS_VERSION) && LEARNPRESS_VERSION !== '') {
            return version_compare(LEARNPRESS_VERSION, '4.5.1', '>=');
        }

        return true;
    }

    public static function webhookUrl(): string
    {
        $namespace = defined('PAYMOS_LP_REST_NAMESPACE')
            ? (string) PAYMOS_LP_REST_NAMESPACE
            : 'paymos-learnpress/v1';
        $path = '/index.php?rest_route=/' . $namespace . '/webhook';

        if (function_exists('home_url')) {
            return (string) home_url($path);
        }

        return $path;
    }
}
