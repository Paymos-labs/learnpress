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
        $this->method_title = self::translate('Paymos Stablecoins');
        $this->method_description = self::translate('Accept USDT, USDC, USD1, DAI stablecoins and gold-backed XAUT via Paymos Hosted Checkout.');
        $this->icon = '';

        $parentClass = get_parent_class($this);
        if ($parentClass !== false && method_exists($parentClass, '__construct')) {
            parent::__construct();
        }

        $settings = CredentialStore::settings();
        if (empty($this->title)) {
            $savedTitle = isset($settings['title']) && is_string($settings['title']) ? trim($settings['title']) : '';
            $this->title = $savedTitle !== '' ? $savedTitle : self::translate('Pay with Stablecoins (Paymos)');
        }
        if (empty($this->description)) {
            $savedDescription = isset($settings['description']) && is_string($settings['description']) ? trim($settings['description']) : '';
            $this->description = $savedDescription !== ''
                ? $savedDescription
                : self::translate('Pay securely with USDT, USDC, USD1, DAI, or gold-backed XAUT on Paymos Hosted Checkout.');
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
                'title' => self::translate('Enable'),
                'id' => '[enable]',
                'default' => 'no',
                'type' => 'checkbox',
                'desc' => self::translate('Enable Paymos Stablecoin Payments for LearnPress checkout.'),
            ],
            [
                'title' => self::translate('Title'),
                'id' => '[title]',
                'default' => self::translate('Pay with Stablecoins (Paymos)'),
                'type' => 'text',
                'desc' => self::translate('Payment method label shown to students during checkout.'),
            ],
            [
                'title' => self::translate('Description'),
                'id' => '[description]',
                'default' => self::translate('Pay with USDT, USDC, USD1, DAI, or gold-backed XAUT on Paymos Hosted Checkout.'),
                'type' => 'textarea',
                'desc' => self::translate('Instructions displayed when Paymos is selected at checkout.'),
            ],
            [
                'title' => self::translate('Environment'),
                'id' => '[environment]',
                'default' => 'sandbox',
                'type' => 'select',
                'options' => [
                    'sandbox' => self::translate('Sandbox (Testnet)'),
                    'live' => self::translate('Live (Production)'),
                ],
                'desc' => self::translate('Select Sandbox for test keys (pk_test_*) or Live for production keys (pk_live_*). Webhook endpoint: ') . $escapedWebhookUrl,
            ],
            [
                'title' => self::translate('Sandbox Project ID'),
                'id' => '[sandbox_project_id]',
                'default' => '',
                'type' => 'text',
                'desc' => self::translate('Paymos Sandbox Project ID (prj_*).'),
            ],
            [
                'title' => self::translate('Sandbox Payment API Key'),
                'id' => '[sandbox_api_key]',
                'default' => '',
                'type' => 'text',
                'desc' => self::translate('Paymos Sandbox Payment API Key (pk_test_*). Payout keys (rk_*) are not accepted.'),
            ],
            [
                'title' => self::translate('Sandbox Payment API Secret'),
                'id' => '[sandbox_api_secret]',
                'default' => '',
                'value' => '',
                'type' => 'password',
                'desc' => $sandboxApiSecretSaved
                    ? self::translate('Saved (encrypted). Leave blank to keep the current Sandbox API secret, or enter a new sk_test_* secret to replace it.')
                    : self::translate('Not saved. Enter your Paymos Sandbox Payment API secret (sk_test_*).'),
            ],
            [
                'title' => self::translate('Sandbox Webhook Secret'),
                'id' => '[sandbox_webhook_secret]',
                'default' => '',
                'value' => '',
                'type' => 'password',
                'desc' => ($sandboxWebhookSecretSaved
                    ? self::translate('Saved (encrypted). Leave blank to keep the current Sandbox webhook secret, or enter a new whsec_* secret.')
                    : self::translate('Not saved. Enter your Paymos Sandbox webhook secret (whsec_*).'))
                    . ' ' . self::translate('Configure this webhook URL in Paymos: ') . $escapedWebhookUrl,
            ],
            [
                'title' => self::translate('Live Project ID'),
                'id' => '[live_project_id]',
                'default' => '',
                'type' => 'text',
                'desc' => self::translate('Paymos Live Project ID (prj_*).'),
            ],
            [
                'title' => self::translate('Live Payment API Key'),
                'id' => '[live_api_key]',
                'default' => '',
                'type' => 'text',
                'desc' => self::translate('Paymos Live Payment API Key (pk_live_*). Payout keys (rk_*) are not accepted.'),
            ],
            [
                'title' => self::translate('Live Payment API Secret'),
                'id' => '[live_api_secret]',
                'default' => '',
                'value' => '',
                'type' => 'password',
                'desc' => $liveApiSecretSaved
                    ? self::translate('Saved (encrypted). Leave blank to keep the current Live API secret, or enter a new sk_live_* secret to replace it.')
                    : self::translate('Not saved. Enter your Paymos Live Payment API secret (sk_live_*).'),
            ],
            [
                'title' => self::translate('Live Webhook Secret'),
                'id' => '[live_webhook_secret]',
                'default' => '',
                'value' => '',
                'type' => 'password',
                'desc' => ($liveWebhookSecretSaved
                    ? self::translate('Saved (encrypted). Leave blank to keep the current Live webhook secret, or enter a new whsec_* secret.')
                    : self::translate('Not saved. Enter your Paymos Live webhook secret (whsec_*).'))
                    . ' ' . self::translate('Configure this webhook URL in Paymos: ') . $escapedWebhookUrl,
            ],
        ];

        if (function_exists('apply_filters')) {
            $filtered = apply_filters('learn-press/admin/get-settings/admin-options-' . $this->id, $settings);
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
            : self::translate('Pay with USDT, USDC, USD1, DAI, or gold-backed XAUT on Paymos Hosted Checkout.');

        $escapedText = function_exists('esc_html')
            ? (string) esc_html($description)
            : htmlspecialchars($description, ENT_QUOTES, 'UTF-8');

        $html = '<p class="paymos-lp-payment-description">' . $escapedText . '</p>';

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

    private static function translate(string $text): string
    {
        if (function_exists('__')) {
            return (string) __($text, 'paymos-stablecoin-payments-for-learnpress');
        }

        return $text;
    }
}
