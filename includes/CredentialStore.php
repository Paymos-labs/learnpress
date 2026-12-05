<?php

declare(strict_types=1);

namespace PaymosLearnPress;

use PaymosLearnPressVendor\Paymos\Client;
use PaymosLearnPressVendor\Paymos\ClientConfig;
use PaymosLearnPressVendor\Paymos\Http\TransportInterface;
use PaymosLearnPressVendor\Paymos\Http\WordPressTransport;
use PaymosLearnPressVendor\Paymos\Plugin\CredentialSet;
use PaymosLearnPressVendor\Paymos\Plugin\WordPressEncryptedOption;

defined('ABSPATH') || exit;

final class CredentialStore
{
    public const OPTION_NAME = 'learn_press_paymos';
    public const SECRET_OPTION_LIVE = 'paymos_learnpress_secret_live';
    public const SECRET_OPTION_SANDBOX = 'paymos_learnpress_secret_sandbox';

    /** @var array<int, string> */
    private const ENVIRONMENTS = ['sandbox', 'live'];

    /** @var array<int, string> */
    private const SECRET_FIELDS = [
        'live_api_secret',
        'live_webhook_secret',
        'sandbox_api_secret',
        'sandbox_webhook_secret',
    ];

    /** @var callable|null */
    private static $transportFactory = null;

    /** @var string|null */
    private static $lastValidationError = null;

    /**
     * @param mixed $newValue
     * @param mixed $oldValue
     * @return array<string, mixed>
     */
    public static function sanitizeOption($newValue, $oldValue = null): array
    {
        $old = is_array($oldValue) ? $oldValue : [];
        if (!is_array($newValue)) {
            return self::stripSecretKeys($old);
        }

        $sanitized = $newValue;
        $blogId = self::resolveBlogId(null);

        if (array_key_exists('enable', $sanitized)) {
            $enable = is_scalar($sanitized['enable']) ? strtolower(trim((string) $sanitized['enable'])) : 'no';
            $sanitized['enable'] = $enable === 'yes' ? 'yes' : 'no';
        }

        if (array_key_exists('title', $sanitized)) {
            $title = is_scalar($sanitized['title']) ? trim((string) $sanitized['title']) : '';
            $sanitized['title'] = function_exists('sanitize_text_field') ? (string) sanitize_text_field($title) : $title;
        }

        if (array_key_exists('description', $sanitized)) {
            $description = is_scalar($sanitized['description']) ? trim((string) $sanitized['description']) : '';
            $sanitized['description'] = function_exists('sanitize_textarea_field')
                ? (string) sanitize_textarea_field($description)
                : $description;
        }

        if (array_key_exists('environment', $sanitized)) {
            $env = is_scalar($sanitized['environment']) ? strtolower(trim((string) $sanitized['environment'])) : '';
            if ($env === '') {
                $sanitized['environment'] = self::previousValidEnvironment($old);
            } elseif (!in_array($env, self::ENVIRONMENTS, true)) {
                self::recordValidationError('Paymos environment must be sandbox or live.');
                $sanitized['environment'] = self::previousValidEnvironment($old);
            } else {
                $sanitized['environment'] = $env;
            }
        }

        foreach (self::ENVIRONMENTS as $env) {
            $projectKey = $env . '_project_id';
            if (array_key_exists($projectKey, $sanitized)) {
                $projectVal = is_scalar($sanitized[$projectKey]) ? trim((string) $sanitized[$projectKey]) : '';
                if ($projectVal === '') {
                    $sanitized[$projectKey] = '';
                } elseif (!self::hasValidPrefixedToken($projectVal, 'prj_')) {
                    self::recordValidationError('Paymos ' . $env . ' project ID is invalid; expected prj_*.');
                    $sanitized[$projectKey] = self::previousValidPublicToken($old, $projectKey, 'prj_');
                } else {
                    $sanitized[$projectKey] = $projectVal;
                }
            }

            $apiKeyField = $env . '_api_key';
            $expectedApiKeyPrefix = $env === 'live' ? 'pk_live_' : 'pk_test_';
            if (array_key_exists($apiKeyField, $sanitized)) {
                $apiKeyVal = is_scalar($sanitized[$apiKeyField]) ? trim((string) $sanitized[$apiKeyField]) : '';
                if ($apiKeyVal === '') {
                    $sanitized[$apiKeyField] = '';
                } elseif (strncmp($apiKeyVal, 'rk_', 3) === 0) {
                    self::recordValidationError('Paymos Payout API keys (rk_*) are not supported in LearnPress; use a Payment API key (' . $expectedApiKeyPrefix . '*).');
                    $sanitized[$apiKeyField] = self::previousValidPublicToken($old, $apiKeyField, $expectedApiKeyPrefix);
                } elseif (!self::hasValidPrefixedToken($apiKeyVal, $expectedApiKeyPrefix)) {
                    self::recordValidationError('Paymos ' . $env . ' API key has the wrong environment or format; expected ' . $expectedApiKeyPrefix . '*.');
                    $sanitized[$apiKeyField] = self::previousValidPublicToken($old, $apiKeyField, $expectedApiKeyPrefix);
                } else {
                    $sanitized[$apiKeyField] = $apiKeyVal;
                }
            }

            $apiSecretField = $env . '_api_secret';
            $webhookSecretField = $env . '_webhook_secret';
            $expectedSecretPrefix = $env === 'live' ? 'sk_live_' : 'sk_test_';

            $submittedApiSecret = array_key_exists($apiSecretField, $newValue) && is_scalar($newValue[$apiSecretField])
                ? trim((string) $newValue[$apiSecretField])
                : '';
            $submittedWebhookSecret = array_key_exists($webhookSecretField, $newValue) && is_scalar($newValue[$webhookSecretField])
                ? trim((string) $newValue[$webhookSecretField])
                : '';

            unset($sanitized[$apiSecretField], $sanitized[$webhookSecretField]);

            $validApiSecret = null;
            if ($submittedApiSecret !== '') {
                if (!self::hasValidPrefixedToken($submittedApiSecret, $expectedSecretPrefix)) {
                    self::recordValidationError('Paymos ' . $env . ' API secret has the wrong environment or format; expected ' . $expectedSecretPrefix . '*.');
                } else {
                    $validApiSecret = $submittedApiSecret;
                }
            }

            $validWebhookSecret = null;
            if ($submittedWebhookSecret !== '') {
                if (!self::hasValidPrefixedToken($submittedWebhookSecret, 'whsec_')) {
                    self::recordValidationError('Paymos ' . $env . ' webhook secret is invalid; expected whsec_*.');
                } else {
                    $validWebhookSecret = $submittedWebhookSecret;
                }
            }

            if ($validApiSecret !== null || $validWebhookSecret !== null) {
                $existing = self::loadSecretsRaw($env, $blogId);
                $payload = [
                    'api_secret' => $validApiSecret !== null ? $validApiSecret : $existing['api_secret'],
                    'webhook_secret' => $validWebhookSecret !== null ? $validWebhookSecret : $existing['webhook_secret'],
                ];
                try {
                    WordPressEncryptedOption::save(self::secretOptionName($env), self::aad($env, $blogId), $payload);
                } catch (\Throwable $e) {
                    self::recordValidationError('Encrypted Paymos ' . $env . ' credentials could not be saved.');
                }
            }
        }

        return self::stripSecretKeys($sanitized);
    }

    /**
     * @return array<string, mixed>
     */
    public static function settings(): array
    {
        $raw = function_exists('get_option') ? get_option(self::OPTION_NAME, []) : [];

        return is_array($raw) ? self::stripSecretKeys($raw) : [];
    }

    public static function activeEnvironment(): string
    {
        $settings = self::settings();
        $env = isset($settings['environment']) && is_scalar($settings['environment'])
            ? strtolower(trim((string) $settings['environment']))
            : 'sandbox';

        return $env === 'live' ? 'live' : 'sandbox';
    }

    /**
     * @return array<string, string>|null
     */
    public static function forEnvironment(string $environment, ?int $blogId = null): ?array
    {
        $env = strtolower(trim($environment));
        if (!in_array($env, self::ENVIRONMENTS, true)) {
            return null;
        }

        $resolvedBlogId = self::resolveBlogId($blogId);
        $settings = self::settings();

        try {
            $secrets = WordPressEncryptedOption::load(self::secretOptionName($env), self::aad($env, $resolvedBlogId));
        } catch (\Throwable $e) {
            return null;
        }

        $raw = [
            'base_url' => CredentialSet::DEFAULT_BASE_URL,
            'project_id' => isset($settings[$env . '_project_id']) ? $settings[$env . '_project_id'] : '',
            'api_key' => isset($settings[$env . '_api_key']) ? $settings[$env . '_api_key'] : '',
            'api_secret' => isset($secrets['api_secret']) ? $secrets['api_secret'] : '',
            'webhook_secret' => isset($secrets['webhook_secret']) ? $secrets['webhook_secret'] : '',
        ];

        try {
            $normalized = CredentialSet::normalizeEnvironment($env, $raw);
        } catch (\Throwable $e) {
            return null;
        }

        return [
            'environment' => $env,
            'base_url' => (string) $normalized['base_url'],
            'project_id' => (string) $normalized['project_id'],
            'api_key' => (string) $normalized['api_key'],
            'api_secret' => (string) $normalized['api_secret'],
            'webhook_secret' => (string) $normalized['webhook_secret'],
        ];
    }

    /**
     * @return array<string, string>|null
     */
    public static function active(?int $blogId = null): ?array
    {
        return self::forEnvironment(self::activeEnvironment(), $blogId);
    }

    public static function hasStoredSecret(string $environment, string $field, ?int $blogId = null): bool
    {
        $env = strtolower(trim($environment));
        if (!in_array($env, self::ENVIRONMENTS, true) || !in_array($field, ['api_secret', 'webhook_secret'], true)) {
            return false;
        }

        $resolvedBlogId = self::resolveBlogId($blogId);
        try {
            $secrets = WordPressEncryptedOption::load(self::secretOptionName($env), self::aad($env, $resolvedBlogId));
        } catch (\Throwable $e) {
            return false;
        }

        return isset($secrets[$field]) && is_string($secrets[$field]) && trim($secrets[$field]) !== '';
    }

    /**
     * @param array<string, mixed> $creds
     */
    public static function buildClient(array $creds): Client
    {
        $baseUrl = isset($creds['base_url']) && is_string($creds['base_url']) && trim($creds['base_url']) !== ''
            ? trim($creds['base_url'])
            : CredentialSet::DEFAULT_BASE_URL;

        $config = new ClientConfig(
            isset($creds['api_key']) ? (string) $creds['api_key'] : '',
            isset($creds['api_secret']) ? (string) $creds['api_secret'] : '',
            $baseUrl,
            30
        );

        /** @var TransportInterface $transport */
        $transport = self::$transportFactory !== null
            ? (self::$transportFactory)($creds)
            : new WordPressTransport();

        return new Client($config, $transport);
    }

    public static function setTransportFactory(?callable $factory): void
    {
        self::$transportFactory = $factory;
    }

    public static function lastValidationError(): ?string
    {
        return self::$lastValidationError;
    }

    public static function resetValidationError(): void
    {
        self::$lastValidationError = null;
    }

    /**
     * @param array<int, string> $extraSecrets
     */
    public static function redactSecrets(string $message, array $extraSecrets = []): string
    {
        $secrets = [];
        foreach ($extraSecrets as $secret) {
            if (is_string($secret) && $secret !== '') {
                $secrets[] = $secret;
            }
        }

        $blogId = self::resolveBlogId(null);
        foreach (self::ENVIRONMENTS as $env) {
            $stored = self::loadSecretsRaw($env, $blogId);
            if ($stored['api_secret'] !== '') {
                $secrets[] = $stored['api_secret'];
            }
            if ($stored['webhook_secret'] !== '') {
                $secrets[] = $stored['webhook_secret'];
            }
        }

        if ($secrets !== []) {
            $secrets = array_values(array_unique($secrets));
            usort($secrets, static function (string $a, string $b): int {
                return strlen($b) <=> strlen($a);
            });
            $message = str_replace($secrets, '[REDACTED]', $message);
        }

        $redacted = preg_replace('/\b(?:sk|rk)_(?:live|test)_[A-Za-z0-9_-]{4,}\b/', '[REDACTED]', $message);
        if (is_string($redacted)) {
            $message = $redacted;
        }
        $redacted = preg_replace('/\bwhsec_[A-Za-z0-9_-]{4,}\b/', '[REDACTED]', $message);
        if (is_string($redacted)) {
            $message = $redacted;
        }

        return $message;
    }

    private static function resolveBlogId(?int $blogId): int
    {
        if ($blogId !== null && $blogId > 0) {
            return $blogId;
        }

        return function_exists('get_current_blog_id') ? max(1, (int) get_current_blog_id()) : 1;
    }

    private static function secretOptionName(string $environment): string
    {
        if ($environment === 'live') {
            return self::SECRET_OPTION_LIVE;
        }
        if ($environment === 'sandbox') {
            return self::SECRET_OPTION_SANDBOX;
        }

        throw new \InvalidArgumentException('Unsupported Paymos environment: ' . $environment);
    }

    private static function aad(string $environment, int $blogId): string
    {
        return 'paymos_learnpress:secret:' . $blogId . ':' . $environment;
    }

    /**
     * @return array{api_secret: string, webhook_secret: string}
     */
    private static function loadSecretsRaw(string $environment, int $blogId): array
    {
        try {
            $loaded = WordPressEncryptedOption::load(self::secretOptionName($environment), self::aad($environment, $blogId));
        } catch (\Throwable $e) {
            $loaded = [];
        }

        return [
            'api_secret' => isset($loaded['api_secret']) && is_string($loaded['api_secret']) ? $loaded['api_secret'] : '',
            'webhook_secret' => isset($loaded['webhook_secret']) && is_string($loaded['webhook_secret']) ? $loaded['webhook_secret'] : '',
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function stripSecretKeys(array $values): array
    {
        foreach (self::SECRET_FIELDS as $field) {
            unset($values[$field]);
        }

        return $values;
    }

    private static function hasValidPrefixedToken(string $value, string $prefix): bool
    {
        $prefixLen = strlen($prefix);

        return strlen($value) > $prefixLen
            && strlen($value) <= 512
            && strncmp($value, $prefix, $prefixLen) === 0
            && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }

    /**
     * @param array<string, mixed> $old
     */
    private static function previousValidEnvironment(array $old): string
    {
        $prev = isset($old['environment']) && is_scalar($old['environment'])
            ? strtolower(trim((string) $old['environment']))
            : '';

        return in_array($prev, self::ENVIRONMENTS, true) ? $prev : 'sandbox';
    }

    /**
     * @param array<string, mixed> $old
     */
    private static function previousValidPublicToken(array $old, string $key, string $prefix): string
    {
        if (!isset($old[$key]) || !is_scalar($old[$key])) {
            return '';
        }

        $prev = trim((string) $old[$key]);

        return self::hasValidPrefixedToken($prev, $prefix) ? $prev : '';
    }

    private static function recordValidationError(string $message): void
    {
        self::$lastValidationError = $message;
        if (function_exists('add_settings_error')) {
            add_settings_error(self::OPTION_NAME, 'paymos_learnpress_credentials', $message, 'error');
        }
    }
}
