<?php

declare(strict_types=1);

namespace PaymosLearnPress;

defined('ABSPATH') || exit;

class Gateway extends \LP_Gateway_Abstract
{
    /** @var string */
    public $id = 'paymos';

    public function __construct()
    {
        $this->id = 'paymos';
        $this->method_title = __('Paymos Stablecoins', 'paymos-stablecoin-payments-for-learnpress');
        $this->method_description = __('Accept USDT, USDC, USD1, DAI stablecoins and gold-backed XAUT via Paymos Hosted Checkout.', 'paymos-stablecoin-payments-for-learnpress');
        $this->icon = '';

        $parentClass = get_parent_class($this);
        if ($parentClass !== false && method_exists($parentClass, '__construct')) {
            parent::__construct();
        }

        $settings = CredentialStore::settings();
        if (empty($this->title)) {
            $savedTitle = isset($settings['title']) && is_string($settings['title']) ? trim($settings['title']) : '';
            $this->title = $savedTitle !== '' ? $savedTitle : __('Pay with Stablecoins (Paymos)', 'paymos-stablecoin-payments-for-learnpress');
        }
        if (empty($this->description)) {
            $savedDescription = isset($settings['description']) && is_string($settings['description']) ? trim($settings['description']) : '';
            $this->description = $savedDescription !== ''
                ? $savedDescription
                : __('Pay securely with USDT, USDC, USD1, DAI, or gold-backed XAUT on Paymos Hosted Checkout.', 'paymos-stablecoin-payments-for-learnpress');
        }
    }

    public function is_enabled(): bool
    {
        return (bool) parent::is_enabled()
            && Install::ready()
            && CredentialStore::active() !== null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function get_settings(): array
    {
        $webhookUrl = Plugin::webhookUrl();
        $escapedWebhookUrl = function_exists('esc_url') ? (string) esc_url($webhookUrl) : $webhookUrl;

        $sandboxApiSecretSaved = CredentialStore::hasStoredSecret('sandbox', 'api_secret');
        $sandboxWebhookSecretSaved = CredentialStore::hasStoredSecret('sandbox', 'webhook_secret');
        $liveApiSecretSaved = CredentialStore::hasStoredSecret('live', 'api_secret');
        $liveWebhookSecretSaved = CredentialStore::hasStoredSecret('live', 'webhook_secret');

        $settings = [
            [
                'title' => __('Enable', 'paymos-stablecoin-payments-for-learnpress'),
                'id' => '[enable]',
                'default' => 'no',
                'type' => 'checkbox',
                'desc' => __('Enable Paymos Stablecoin Payments for LearnPress checkout.', 'paymos-stablecoin-payments-for-learnpress'),
            ],
            [
                'title' => __('Title', 'paymos-stablecoin-payments-for-learnpress'),
                'id' => '[title]',
                'default' => __('Pay with Stablecoins (Paymos)', 'paymos-stablecoin-payments-for-learnpress'),
                'type' => 'text',
                'desc' => __('Payment method label shown to students during checkout.', 'paymos-stablecoin-payments-for-learnpress'),
            ],
            [
                'title' => __('Description', 'paymos-stablecoin-payments-for-learnpress'),
                'id' => '[description]',
                'default' => __('Pay with USDT, USDC, USD1, DAI, or gold-backed XAUT on Paymos Hosted Checkout.', 'paymos-stablecoin-payments-for-learnpress'),
                'type' => 'textarea',
                'desc' => __('Instructions displayed when Paymos is selected at checkout.', 'paymos-stablecoin-payments-for-learnpress'),
            ],
            [
                'title' => __('Environment', 'paymos-stablecoin-payments-for-learnpress'),
                'id' => '[environment]',
                'default' => 'sandbox',
                'type' => 'select',
                'options' => [
                    'sandbox' => __('Sandbox (Testnet)', 'paymos-stablecoin-payments-for-learnpress'),
                    'live' => __('Live (Production)', 'paymos-stablecoin-payments-for-learnpress'),
                ],
                'desc' => __('Select Sandbox for test keys (pk_test_*) or Live for production keys (pk_live_*). Webhook endpoint: ', 'paymos-stablecoin-payments-for-learnpress') . $escapedWebhookUrl,
            ],
            [
                'title' => __('Sandbox Project ID', 'paymos-stablecoin-payments-for-learnpress'),
                'id' => '[sandbox_project_id]',
                'default' => '',
                'type' => 'text',
                'desc' => __('Paymos Sandbox Project ID (prj_*).', 'paymos-stablecoin-payments-for-learnpress'),
            ],
            [
                'title' => __('Sandbox Payment API Key', 'paymos-stablecoin-payments-for-learnpress'),
                'id' => '[sandbox_api_key]',
                'default' => '',
                'type' => 'text',
                'desc' => __('Paymos Sandbox Payment API Key (pk_test_*). Payout keys (rk_*) are not accepted.', 'paymos-stablecoin-payments-for-learnpress'),
            ],
            [
                'title' => __('Sandbox Payment API Secret', 'paymos-stablecoin-payments-for-learnpress'),
                'id' => '[sandbox_api_secret]',
                'default' => '',
                'value' => '',
                'type' => 'password',
                'desc' => $sandboxApiSecretSaved
                    ? __('Saved (encrypted). Leave blank to keep the current Sandbox API secret, or enter a new sk_test_* secret to replace it.', 'paymos-stablecoin-payments-for-learnpress')
                    : __('Not saved. Enter your Paymos Sandbox Payment API secret (sk_test_*).', 'paymos-stablecoin-payments-for-learnpress'),
            ],
            [
                'title' => __('Sandbox Webhook Secret', 'paymos-stablecoin-payments-for-learnpress'),
                'id' => '[sandbox_webhook_secret]',
                'default' => '',
                'value' => '',
                'type' => 'password',
                'desc' => ($sandboxWebhookSecretSaved
                    ? __('Saved (encrypted). Leave blank to keep the current Sandbox webhook secret, or enter a new whsec_* secret.', 'paymos-stablecoin-payments-for-learnpress')
                    : __('Not saved. Enter your Paymos Sandbox webhook secret (whsec_*).', 'paymos-stablecoin-payments-for-learnpress'))
                    . ' ' . __('Configure this webhook URL in Paymos: ', 'paymos-stablecoin-payments-for-learnpress') . $escapedWebhookUrl,
            ],
            [
                'title' => __('Live Project ID', 'paymos-stablecoin-payments-for-learnpress'),
                'id' => '[live_project_id]',
                'default' => '',
                'type' => 'text',
                'desc' => __('Paymos Live Project ID (prj_*).', 'paymos-stablecoin-payments-for-learnpress'),
            ],
            [
                'title' => __('Live Payment API Key', 'paymos-stablecoin-payments-for-learnpress'),
                'id' => '[live_api_key]',
                'default' => '',
                'type' => 'text',
                'desc' => __('Paymos Live Payment API Key (pk_live_*). Payout keys (rk_*) are not accepted.', 'paymos-stablecoin-payments-for-learnpress'),
            ],
            [
                'title' => __('Live Payment API Secret', 'paymos-stablecoin-payments-for-learnpress'),
                'id' => '[live_api_secret]',
                'default' => '',
                'value' => '',
                'type' => 'password',
                'desc' => $liveApiSecretSaved
                    ? __('Saved (encrypted). Leave blank to keep the current Live API secret, or enter a new sk_live_* secret to replace it.', 'paymos-stablecoin-payments-for-learnpress')
                    : __('Not saved. Enter your Paymos Live Payment API secret (sk_live_*).', 'paymos-stablecoin-payments-for-learnpress'),
            ],
            [
                'title' => __('Live Webhook Secret', 'paymos-stablecoin-payments-for-learnpress'),
                'id' => '[live_webhook_secret]',
                'default' => '',
                'value' => '',
                'type' => 'password',
                'desc' => ($liveWebhookSecretSaved
                    ? __('Saved (encrypted). Leave blank to keep the current Live webhook secret, or enter a new whsec_* secret.', 'paymos-stablecoin-payments-for-learnpress')
                    : __('Not saved. Enter your Paymos Live webhook secret (whsec_*).', 'paymos-stablecoin-payments-for-learnpress'))
                    . ' ' . __('Configure this webhook URL in Paymos: ', 'paymos-stablecoin-payments-for-learnpress') . $escapedWebhookUrl,
            ],
        ];

        if (function_exists('apply_filters')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Upstream LearnPress gateway settings filter name.
            $filtered = apply_filters('learn-press/gateway-payment/' . $this->id . '/settings', $settings);
            if (is_array($filtered)) {
                return $filtered;
            }
        }

        return $settings;
    }

    public function get_payment_form(): string
    {
        $description = is_string($this->description) && trim($this->description) !== ''
            ? trim($this->description)
            : __('Pay with USDT, USDC, USD1, DAI, or gold-backed XAUT on Paymos Hosted Checkout.', 'paymos-stablecoin-payments-for-learnpress');

        $html = '<p class="paymos-lp-payment-description">' . esc_html($description) . '</p>';

        if (function_exists('wp_kses_post')) {
            return (string) wp_kses_post($html);
        }

        return $html;
    }

    /**
     * @param mixed $order_id
     * @return array<string, mixed>
     */
    public function process_payment($order_id): array
    {
        return Checkout::start((int) $order_id, $this);
    }
}
