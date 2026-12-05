# Paymos Stablecoin Payments for LearnPress

Accept four stablecoins (**USDT**, **USDC**, **USD1**, **DAI**) and gold-backed **XAUT** for online courses in LearnPress via Paymos Hosted Checkout.

## Overview

**Paymos Stablecoin Payments for LearnPress** (`paymos-stablecoin-payments-for-learnpress`) integrates directly with LearnPress 4.5.1+ using `LP_Gateway_Abstract` and a namespace-isolated copy of the official Paymos PHP SDK (`PaymosLearnPressVendor\Paymos`).

- **Encrypted credentials at rest:** Sandbox and Live API secrets and webhook secrets are encrypted per site and environment using AES-256-GCM (`WordPressEncryptedOption`) and stripped from `learn_press_paymos` on every save.
- **Strict key validation:** Enforces `CredentialSet::normalizeEnvironment()` rules (`pk_live_*` / `pk_test_*`, `prj_*`, trusted `https://api.paymos.io` origin) and rejects Payout keys (`rk_*`) or cross-environment keys without overwriting previously valid credentials.
- **Fail-closed invoice lifecycle:** Reuses an unchanged active invoice on retry and cancels/verifies the previous invoice via `InvoiceReplacement::close()` before issuing a replacement when the order total or currency changes.
- **Cryptographically verified settlement:** Verifies `X-Webhook-Signature` (including dual-`v1=` rotation), checks `X-Webhook-Id`, deduplicates by `event_id`, performs reverse verification via `GET /v1/invoices/{invoice_id}` against the immutable attempt snapshot, verifies live order amount/currency with `AmountGuard`, and protects mutations with `WordPressOrderLock`.
- **Scheduled reconciliation:** A 5-minute WP-Cron task (`paymos_learnpress_reconcile`) reconciles open payment attempts and idempotently notes late payments without mutating terminal order statuses.
- **Admin refunds:** Administrators (`manage_options`) can submit server-calculated `full` or `overpayment` refunds from **LearnPress → Paymos Refunds**, verified via `VerifiedRefund::fromApi()` before updating LearnPress order state.

## Requirements

- WordPress `6.5` or later (tested up to `7.2`)
- LearnPress `4.5.1` or later
- PHP `7.4` or later (no `ext-mbstring` or `pdo_sqlite` required)
- An HTTPS WordPress site
- A Paymos account and project (activate individually per site on multisite)

## Installation & Configuration

1. Install and activate **LearnPress**, then install and activate **Paymos Stablecoin Payments for LearnPress**.
2. Go to **LearnPress → Settings → Payments → Paymos**.
3. Select **Sandbox** or **Live** and configure your Paymos Project ID, Payment API key, API secret, and Webhook secret.
4. Configure the webhook URL displayed in settings (`/index.php?rest_route=/paymos-learnpress/v1/webhook`) in your Paymos project.
5. Enable the Paymos gateway and save.

## External Services

This plugin communicates with Paymos services subject to the [Paymos Terms](https://paymos.io/terms) and [Privacy Policy](https://paymos.io/privacy):

- **`https://api.paymos.io`** — Signed Merchant API requests to create/cancel/verify invoices (`POST /v1/invoices`, `POST /v1/invoices/{invoice_id}/cancel`, `GET /v1/invoices/{invoice_id}`) and create/verify refunds (`POST /v1/refunds`, `GET /v1/refunds`, `GET /v1/refunds/{withdrawal_id}`).
- **`https://checkout.paymos.io`** — Hosted payment page where students pay invoices using USDT, USDC, USD1, DAI stablecoins or gold-backed XAUT.

## Support & License

- Support: [support@paymos.io](mailto:support@paymos.io)
- Website: [paymos.io](https://paymos.io)
- License: GNU General Public License v2.0 or later ([LICENSE](LICENSE))
- Bundled SDK attribution: see [NOTICE](NOTICE)
