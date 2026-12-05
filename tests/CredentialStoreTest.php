<?php

declare(strict_types=1);

use PaymosLearnPress\CredentialStore;
use PaymosLearnPress\Gateway;
use PaymosLearnPressVendor\Paymos\Plugin\WordPressEncryptedOption;

function test_saving_credentials_strips_plaintext_secrets(): void
{
    paymos_lp_test_reset();

    $gateway = new Gateway();
    $initialSettings = $gateway->get_settings();
    paymos_lp_assert(is_array($initialSettings) && count($initialSettings) > 0, 'Gateway::get_settings() must return settings array.');

    $expectedBracketedIds = [
        '[enable]',
        '[title]',
        '[description]',
        '[environment]',
        '[sandbox_project_id]',
        '[sandbox_api_key]',
        '[sandbox_api_secret]',
        '[sandbox_webhook_secret]',
        '[live_project_id]',
        '[live_api_key]',
        '[live_api_secret]',
        '[live_webhook_secret]',
    ];
    $secretFieldIds = [
        '[sandbox_api_secret]',
        '[sandbox_webhook_secret]',
        '[live_api_secret]',
        '[live_webhook_secret]',
    ];
    $inputTypes = ['text', 'password', 'textarea', 'select', 'checkbox', 'yes-no'];

    $seenIds = [];
    foreach ($initialSettings as $field) {
        if (!is_array($field) || !isset($field['id']) || !is_string($field['id'])) {
            continue;
        }
        $id = $field['id'];
        $seenIds[$id] = $field;

        $type = isset($field['type']) && is_string($field['type']) ? strtolower($field['type']) : '';
        if (in_array($type, $inputTypes, true)) {
            paymos_lp_assert(
                strlen($id) >= 3 && $id[0] === '[' && $id[strlen($id) - 1] === ']',
                'LearnPress gateway input field ID must use bracket syntax [field], got: ' . $id
            );
        }
    }

    foreach ($expectedBracketedIds as $requiredId) {
        paymos_lp_assert(
            isset($seenIds[$requiredId]),
            'Gateway::get_settings() is missing required bracketed field: ' . $requiredId
        );
    }

    foreach ($secretFieldIds as $secretId) {
        $field = $seenIds[$secretId];
        paymos_lp_assert_same('password', $field['type'] ?? '', $secretId . ' must be a password input.');
        paymos_lp_assert_same('', (string) ($field['default'] ?? ''), $secretId . ' default must be empty.');
        paymos_lp_assert_same('', (string) ($field['value'] ?? ''), $secretId . ' value must be empty.');
    }

    // Enabling without valid credentials must keep Gateway::is_enabled() === false.
    $gateway->enable(true);
    paymos_lp_assert_same(
        false,
        (new Gateway())->is_enabled(),
        'Gateway::is_enabled() must be false when active environment lacks complete credentials.'
    );

    // Simulate LearnPress 4.5.1 multi-pass LP_Meta_Box_Helper::save_fields() incremental loop:
    // each pass reads learn_press_paymos, writes one field, and calls update_option().
    $liveApiKey = 'pk_live_lp_multipass_key_001';
    $liveApiSecret = 'sk_live_lp_multipass_secret_001';
    $liveWebhookSecret = 'whsec_live_lp_multipass_secret_001';
    $liveProjectId = 'prj_live_lp_multipass_001';

    $passes = [
        ['enable' => 'no'],
        ['environment' => 'live'],
        ['live_project_id' => $liveProjectId],
        ['live_api_key' => $liveApiKey],
        ['live_api_secret' => $liveApiSecret],
        ['live_webhook_secret' => $liveWebhookSecret],
        ['title' => 'Paymos Stablecoins'],
    ];

    foreach ($passes as $index => $patch) {
        $current = get_option(CredentialStore::OPTION_NAME, []);
        if (!is_array($current)) {
            $current = [];
        }
        update_option(CredentialStore::OPTION_NAME, array_merge($current, $patch));

        $storedPlain = get_option(CredentialStore::OPTION_NAME, []);
        paymos_lp_assert(is_array($storedPlain), 'learn_press_paymos must remain an array on pass ' . $index);
        foreach (['live_api_secret', 'live_webhook_secret', 'sandbox_api_secret', 'sandbox_webhook_secret'] as $secretKey) {
            paymos_lp_assert(
                !array_key_exists($secretKey, $storedPlain),
                'Plaintext secret key ' . $secretKey . ' leaked into learn_press_paymos on pass ' . $index
            );
        }

        $serialized = (string) json_encode($storedPlain);
        paymos_lp_assert_not_contains('sk_live_', $serialized, 'Serialized learn_press_paymos leaked sk_live_ on pass ' . $index);
        paymos_lp_assert_not_contains('sk_test_', $serialized, 'Serialized learn_press_paymos leaked sk_test_ on pass ' . $index);
        paymos_lp_assert_not_contains('whsec_', $serialized, 'Serialized learn_press_paymos leaked whsec_ on pass ' . $index);
    }

    // Verify encrypted AES-256-GCM envelope stored under live secret option with blog+env AAD.
    $rawEnvelope = get_option(CredentialStore::SECRET_OPTION_LIVE, '');
    paymos_lp_assert(is_string($rawEnvelope) && $rawEnvelope !== '', 'Encrypted live secret option must be populated.');
    paymos_lp_assert_not_contains($liveApiSecret, $rawEnvelope, 'Encrypted option must not store plaintext api_secret.');
    paymos_lp_assert_not_contains($liveWebhookSecret, $rawEnvelope, 'Encrypted option must not store plaintext webhook_secret.');

    $envelopeData = json_decode($rawEnvelope, true);
    paymos_lp_assert(is_array($envelopeData), 'Encrypted secret option must be a JSON AES-GCM envelope.');
    paymos_lp_assert_same(1, $envelopeData['version'] ?? null, 'AES-GCM envelope version must be 1.');
    paymos_lp_assert_same('A256GCM', $envelopeData['algorithm'] ?? null, 'AES-GCM envelope algorithm must be A256GCM.');

    $decrypted = WordPressEncryptedOption::load(
        CredentialStore::SECRET_OPTION_LIVE,
        'paymos_learnpress:secret:1:live'
    );
    paymos_lp_assert_same($liveApiSecret, $decrypted['api_secret'] ?? null, 'Decrypted api_secret must match.');
    paymos_lp_assert_same($liveWebhookSecret, $decrypted['webhook_secret'] ?? null, 'Decrypted webhook_secret must match.');

    // Simulate LearnPress AJAX LP_Gateway_Abstract::enable(true) toggle with no secret fields present.
    $gateway->enable(true);

    $afterEnable = get_option(CredentialStore::OPTION_NAME, []);
    paymos_lp_assert_same('yes', $afterEnable['enable'] ?? null, 'enable() must persist enable=yes.');
    $afterEnableJson = (string) json_encode($afterEnable);
    paymos_lp_assert_not_contains('sk_', $afterEnableJson, 'enable() must not introduce sk_ secrets.');
    paymos_lp_assert_not_contains('whsec_', $afterEnableJson, 'enable() must not introduce whsec_ secrets.');

    $active = CredentialStore::active();
    paymos_lp_assert(is_array($active), 'Active live credentials must survive enable() toggle.');
    paymos_lp_assert_same('live', $active['environment'], 'Active environment must be live.');
    paymos_lp_assert_same('https://api.paymos.io', $active['base_url'], 'Base URL must be trusted https://api.paymos.io.');
    paymos_lp_assert_same($liveProjectId, $active['project_id'], 'Project ID must survive enable() toggle.');
    paymos_lp_assert_same($liveApiKey, $active['api_key'], 'API key must survive enable() toggle.');
    paymos_lp_assert_same($liveApiSecret, $active['api_secret'], 'API secret must survive enable() toggle.');
    paymos_lp_assert_same($liveWebhookSecret, $active['webhook_secret'], 'Webhook secret must survive enable() toggle.');

    $reloadedGateway = new Gateway();
    paymos_lp_assert_same(true, $reloadedGateway->is_enabled(), 'Gateway::is_enabled() must be true once enabled with valid creds.');

    // Post-save get_settings() must still render empty password values and never leak saved secrets.
    $postSaveSettings = $reloadedGateway->get_settings();
    $postSaveJson = (string) json_encode($postSaveSettings);
    paymos_lp_assert_not_contains($liveApiSecret, $postSaveJson, 'get_settings() must never expose saved api_secret.');
    paymos_lp_assert_not_contains($liveWebhookSecret, $postSaveJson, 'get_settings() must never expose saved webhook_secret.');
    foreach ($postSaveSettings as $field) {
        if (is_array($field) && isset($field['id']) && in_array($field['id'], $secretFieldIds, true)) {
            paymos_lp_assert_same('', (string) ($field['value'] ?? ''), 'Post-save password value must stay empty for ' . $field['id']);
        }
    }

    // Also verify sandbox credentials seal independently with sandbox AAD.
    paymos_lp_test_seed_credentials('sandbox');
    $sandboxDecrypted = WordPressEncryptedOption::load(
        CredentialStore::SECRET_OPTION_SANDBOX,
        'paymos_learnpress:secret:1:sandbox'
    );
    paymos_lp_assert_same('sk_test_lp_secret_001', $sandboxDecrypted['api_secret'] ?? null, 'Sandbox api_secret must decrypt.');
    paymos_lp_assert_same('whsec_test_lp_secret_001', $sandboxDecrypted['webhook_secret'] ?? null, 'Sandbox webhook_secret must decrypt.');
    paymos_lp_assert_same(true, CredentialStore::hasStoredSecret('live', 'api_secret'), 'Live api_secret must remain stored.');
    paymos_lp_assert_same(true, CredentialStore::hasStoredSecret('sandbox', 'webhook_secret'), 'Sandbox webhook_secret must be stored.');
}

function test_rejects_payout_key_and_cross_env_key(): void
{
    paymos_lp_test_reset();

    $liveCreds = paymos_lp_test_seed_credentials('live');
    $sandboxCreds = paymos_lp_test_seed_credentials('sandbox');
    // Switch active environment back to live while keeping both sets stored.
    $opts = get_option(CredentialStore::OPTION_NAME, []);
    $opts['environment'] = 'live';
    update_option(CredentialStore::OPTION_NAME, $opts);

    paymos_lp_assert(is_array(CredentialStore::forEnvironment('live')), 'Initial live credentials must be valid.');
    paymos_lp_assert(is_array(CredentialStore::forEnvironment('sandbox')), 'Initial sandbox credentials must be valid.');

    // 1. Reject Payout API key (rk_live_*) in live_api_key.
    CredentialStore::resetValidationError();
    $opts = get_option(CredentialStore::OPTION_NAME, []);
    $opts['live_api_key'] = 'rk_live_payout_key_forbidden_001';
    update_option(CredentialStore::OPTION_NAME, $opts);

    $errPayout = CredentialStore::lastValidationError();
    paymos_lp_assert(is_string($errPayout) && $errPayout !== '', 'Saving rk_live_* payout key must record a validation error.');

    $afterPayout = CredentialStore::forEnvironment('live');
    paymos_lp_assert(is_array($afterPayout), 'Prior valid live credentials must remain intact after rk_live_* rejection.');
    paymos_lp_assert_same($liveCreds['api_key'], $afterPayout['api_key'], 'Prior valid live_api_key must not be overwritten by rk_live_*.');
    paymos_lp_assert_same($liveCreds['api_secret'], $afterPayout['api_secret'], 'Encrypted live api_secret must remain intact.');

    // 2. Reject cross-environment pk_test_* key in live_api_key and sk_test_* in live_api_secret.
    CredentialStore::resetValidationError();
    $opts = get_option(CredentialStore::OPTION_NAME, []);
    $opts['live_api_key'] = 'pk_test_wrong_environment_001';
    $opts['live_api_secret'] = 'sk_test_wrong_environment_001';
    update_option(CredentialStore::OPTION_NAME, $opts);

    $errCrossLive = CredentialStore::lastValidationError();
    paymos_lp_assert(is_string($errCrossLive) && $errCrossLive !== '', 'Saving pk_test_*/sk_test_* in live mode must record a validation error.');

    $afterCrossLive = CredentialStore::forEnvironment('live');
    paymos_lp_assert(is_array($afterCrossLive), 'Live credentials must remain intact after cross-env rejection.');
    paymos_lp_assert_same($liveCreds['api_key'], $afterCrossLive['api_key'], 'Live api_key must stay pk_live_*.');
    paymos_lp_assert_same($liveCreds['api_secret'], $afterCrossLive['api_secret'], 'Live api_secret must stay sk_live_*.');

    // 3. Reject cross-environment pk_live_* / sk_live_* and rk_test_* in sandbox fields.
    CredentialStore::resetValidationError();
    $opts = get_option(CredentialStore::OPTION_NAME, []);
    $opts['sandbox_api_key'] = 'pk_live_wrong_environment_002';
    $opts['sandbox_api_secret'] = 'sk_live_wrong_environment_002';
    update_option(CredentialStore::OPTION_NAME, $opts);

    $errCrossSandbox = CredentialStore::lastValidationError();
    paymos_lp_assert(is_string($errCrossSandbox) && $errCrossSandbox !== '', 'Saving pk_live_*/sk_live_* in sandbox mode must record a validation error.');

    $afterCrossSandbox = CredentialStore::forEnvironment('sandbox');
    paymos_lp_assert(is_array($afterCrossSandbox), 'Sandbox credentials must remain intact after cross-env rejection.');
    paymos_lp_assert_same($sandboxCreds['api_key'], $afterCrossSandbox['api_key'], 'Sandbox api_key must stay pk_test_*.');
    paymos_lp_assert_same($sandboxCreds['api_secret'], $afterCrossSandbox['api_secret'], 'Sandbox api_secret must stay sk_test_*.');

    // 4. Reject rk_test_* payout key in sandbox mode as well.
    CredentialStore::resetValidationError();
    $opts = get_option(CredentialStore::OPTION_NAME, []);
    $opts['sandbox_api_key'] = 'rk_test_payout_key_forbidden_002';
    update_option(CredentialStore::OPTION_NAME, $opts);

    paymos_lp_assert(
        is_string(CredentialStore::lastValidationError()) && CredentialStore::lastValidationError() !== '',
        'Saving rk_test_* payout key in sandbox mode must record a validation error.'
    );
    $afterSandboxPayout = CredentialStore::forEnvironment('sandbox');
    paymos_lp_assert(is_array($afterSandboxPayout), 'Sandbox credentials must remain intact after rk_test_* rejection.');
    paymos_lp_assert_same($sandboxCreds['api_key'], $afterSandboxPayout['api_key'], 'Sandbox api_key must not be overwritten by rk_test_*.');

    $plainOptionJson = (string) json_encode(get_option(CredentialStore::OPTION_NAME, []));
    paymos_lp_assert_not_contains('sk_live_', $plainOptionJson, 'Rejected secrets must never leak into learn_press_paymos.');
    paymos_lp_assert_not_contains('sk_test_', $plainOptionJson, 'Rejected secrets must never leak into learn_press_paymos.');
    paymos_lp_assert_not_contains('whsec_', $plainOptionJson, 'Webhook secrets must never leak into learn_press_paymos.');
}
