=== Paymos Stablecoin Payments for LearnPress ===
Contributors: paymos
Tags: learnpress, stablecoins, usdc, usdt, crypto payments
Requires Plugins: learnpress
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept USDT, USDC, USD1, DAI stablecoins and gold-backed XAUT in LearnPress via Paymos Hosted Checkout.

== Description ==

Paymos Stablecoin Payments for LearnPress adds a native LearnPress payment gateway so course creators and academies can accept four stablecoins (USDT, USDC, USD1, DAI) and gold-backed XAUT through Paymos Hosted Checkout.

Students select Paymos at LearnPress checkout and complete payment on the hosted Paymos invoice page. Order completion and course enrollment never rely on a browser redirect alone — the plugin verifies signed webhooks (`X-Webhook-Signature`), performs a reverse API read against the Paymos Merchant API, confirms exact amount, currency, project, and environment bindings, and only then completes the LearnPress order.

Key features:

* **Encrypted credentials at rest:** Sandbox and Live Payment API secrets and webhook signing secrets are encrypted per site and environment using authenticated AES-256-GCM encryption and are never saved in plaintext inside `learn_press_paymos`.
* **Strict Payment scope:** Validates Payment keys for Sandbox and Live independently and rejects Payout keys or mismatched environment prefixes.
* **Safe invoice lifecycle:** Reuses an unchanged active invoice on checkout retry and closes prior open invoices fail-closed before issuing a replacement when the order total or currency changes.
* **Verified webhooks & WP-Cron reconciliation:** Dual-secret webhook signature verification, replay deduplication, per-order database locking, amount-drift protection, idempotent late-payment notes, and a 5-minute scheduled reconciliation job for missed webhooks.
* **Full and overpayment refunds:** Authorized administrators (`manage_options`) can initiate server-calculated full or overpayment refunds directly from **LearnPress → Paymos Refunds**, with verified completion before LearnPress order projection.
* **Namespace-isolated PHP SDK:** Bundles a namespace-scoped copy of the Paymos PHP SDK (`PaymosLearnPressVendor\Paymos`) so the plugin coexists safely with Paymos plugins for WooCommerce, Easy Digital Downloads, and GiveWP.

Requirements: an HTTPS WordPress site (6.5 or later), LearnPress 4.5.1 or later, PHP 7.4 or later, and a Paymos project. On multisite networks, activate the plugin separately on each site.

== Installation ==

1. Install and activate **LearnPress** (4.5.1 or later), then install and activate **Paymos Stablecoin Payments for LearnPress**.
2. Open **LearnPress → Settings → Payments → Paymos**.
3. Choose **Sandbox** or **Live** mode and enter your Paymos Project ID (`prj_*`), Payment API key (`pk_test_*` or `pk_live_*`), API secret, and Webhook secret from the Paymos dashboard.
4. Copy the webhook URL shown in the Paymos settings panel (`/index.php?rest_route=/paymos-learnpress/v1/webhook`) and configure it in your Paymos project webhook settings.
5. Enable the Paymos gateway and save changes.

== External services ==

This plugin connects your WordPress site to Paymos to create hosted invoices, verify payment statuses, and process refunds. Please review the [Paymos Terms](https://paymos.io/terms) and [Privacy Policy](https://paymos.io/privacy).

**Checkout and invoice management (`https://api.paymos.io`).** When a student submits a LearnPress order with Paymos, WordPress sends signed HTTPS requests (`POST /v1/invoices`, `POST /v1/invoices/{invoice_id}/cancel`, and `GET /v1/invoices/{invoice_id}`) to `https://api.paymos.io` containing your `project_id`, the order `amount`, `currency`, and a randomly generated `external_order_id`. Student names, emails, and WordPress account details are not transmitted to Paymos. API requests are authenticated with your Payment API key ID, timestamp, and HMAC signature; the signing secret remains encrypted on your WordPress site.

**Hosted payment page (`https://checkout.paymos.io`).** After an invoice is created, the student is redirected to `https://checkout.paymos.io` to choose a supported network and pay with USDT, USDC, USD1, DAI stablecoins or gold-backed XAUT.

**Webhooks and scheduled reconciliation.** Paymos delivers signed invoice event notifications to your site's REST endpoint (`/index.php?rest_route=/paymos-learnpress/v1/webhook`). The plugin verifies `X-Webhook-Signature` against the raw request body, performs a reverse read via `GET /v1/invoices/{invoice_id}` on `https://api.paymos.io`, and validates the order binding before enrolling the student. A scheduled 5-minute WP-Cron job (`paymos_learnpress_reconcile`) also polls open payment attempts via `GET /v1/invoices/{invoice_id}` to recover any missed webhooks.

**Refunds (`https://api.paymos.io`).** When an administrator with `manage_options` capability initiates or synchronizes a refund from **LearnPress → Paymos Refunds**, WordPress sends signed requests (`POST /v1/refunds`, `GET /v1/refunds`, `GET /v1/refunds/{withdrawal_id}`, and `GET /v1/invoices/{invoice_id}`) to `https://api.paymos.io` containing the `invoice_id`, refund `mode` (`full` or `overpayment`), and a random `external_order_id`. Paymos determines the destination address from the original on-chain payment.

== Frequently Asked Questions ==

= Which digital assets can students pay with? =

Students can pay using four stablecoins (USDT, USDC, USD1, DAI) as well as gold-backed XAUT across the networks enabled in your Paymos project.

= Can I use a Paymos Payout key with this plugin? =

No. LearnPress checkout and refunds require a Paymos Payment API key (`pk_test_*` for Sandbox or `pk_live_*` for Live). Payout keys (`rk_*`) are intentionally rejected by credential validation.

= Does a return URL redirect automatically complete a LearnPress order? =

No. An order is marked completed and the student is enrolled only after a signed webhook or scheduled reconciliation verifies the paid invoice directly against the Paymos Merchant API and confirms the exact order amount and currency.

= What happens when I deactivate or delete the plugin? =

Deactivating the plugin unschedules the background reconciliation cron job. Deleting the plugin removes the `learn_press_paymos` settings option, encrypted Sandbox and Live secret options, the schema version option, and scheduled cron hooks. LearnPress keeps its native order records, and existing payment/refund reference tables are retained for financial auditing. Manage remote API keys and webhooks in the Paymos dashboard.

= Where can I get help? =

Contact [support@paymos.io](mailto:support@paymos.io) for assistance with LearnPress setup, webhook verification, or refunds.

== Changelog ==

= 1.0.4 =
* fix(cms-plugins): align php-sdk floor to ^1.14.2 and add standalone CI to all 11 Tier-1 CMS repos
* chore: rebuild canonical CMS package

= 1.0.3 =
* fix(plugins): align PrestaShop native test with D8-07 and clear LearnPress Plugin Check warnings
* fix(plugins,sdks): harden webhook env parity, retry storms, SSRF, redirects & release scripts (Waves 3-10)
* chore: bundle Paymos PHP SDK v1.14.2
* chore: rebuild canonical CMS package

= 1.0.2 =
* fix(plugins): bump Woo 11.4 / GF WP 7.2 compatibility, wire LearnPress 20/20 tests and CI, fix a2a homepage

Added:
* Added GitHub Actions CI workflow (PHP 8.1–8.4 lint, WordPress.org `readme.txt`/version parity, and complete test-registry check).

Fixed:
* Registered all 6 cross-environment isolation tests from `WebhookSettlementTest.php` and `ReconcilerTest.php` in `tests/run.php` (20/20 tests active).

= 1.0.1 =
* fix(plugins): document cross-environment isolation releases for 9 newly onboarded mirrors

Security:
* Enforce strict active-environment (`live` vs `sandbox`) isolation across webhook handling, scheduled reconciliation, settlement, and admin refunds so stale sandbox invoices cannot settle or enroll students after switching to live.
* Require strict boolean `is_test` matching on reverse-verified invoice payloads (fail closed when missing, non-boolean, or mismatched).

= 1.0.0 =
* Added Paymos Hosted Checkout payment gateway (`PaymosLearnPress\Gateway`) for LearnPress 4.5.1+ supporting USDT, USDC, USD1, DAI stablecoins and gold-backed XAUT.
* Added AES-256-GCM encrypted Sandbox/Live credential storage with Payment key scope validation and secret stripping across multi-pass LearnPress settings saves.
* Added invoice reuse and fail-closed `InvoiceReplacement` before issuing replacement invoices on changed totals or currencies.
* Added signed REST webhook verification (`X-Webhook-Signature`, dual-`v1=` rotation), reverse API verification, `AmountGuard`, per-order MySQL locking, event deduplication, and 5-minute WP-Cron reconciliation.
* Added administrator-only full and overpayment refund creation, verification (`VerifiedRefund`), and LearnPress order status projection.

