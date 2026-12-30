# Changelog

## [Unreleased]

## [1.0.4] - 2026-12-30

- fix(cms-plugins): align php-sdk floor to ^1.14.2 and add standalone CI to all 11 Tier-1 CMS repos
- chore: rebuild canonical CMS package

## [1.0.3] - 2026-12-30

- fix(plugins): align PrestaShop native test with D8-07 and clear LearnPress Plugin Check warnings
- fix(plugins,sdks): harden webhook env parity, retry storms, SSRF, redirects & release scripts (Waves 3-10)
- chore: bundle Paymos PHP SDK v1.14.2
- chore: rebuild canonical CMS package

## [1.0.2] - 2026-12-29

- fix(plugins): bump Woo 11.4 / GF WP 7.2 compatibility, wire LearnPress 20/20 tests and CI, fix a2a homepage

### Added
- Added GitHub Actions CI workflow (PHP 8.1–8.4 lint, WordPress.org `readme.txt`/version parity, and complete test-registry check).

### Fixed
- Registered all 6 cross-environment isolation tests from `WebhookSettlementTest.php` and `ReconcilerTest.php` in `tests/run.php` (20/20 tests active).

## [1.0.1] - 2026-12-28

- fix(plugins): document cross-environment isolation releases for 9 newly onboarded mirrors

### Security
- Enforce strict active-environment (`live` vs `sandbox`) isolation across webhook handling, scheduled reconciliation, settlement, and admin refunds so stale sandbox invoices cannot settle or enroll students after switching to live.
- Require strict boolean `is_test` matching on reverse-verified invoice payloads (fail closed when missing, non-boolean, or mismatched).

## 1.0.0

- Added Paymos Hosted Checkout payment gateway (`PaymosLearnPress\Gateway`) for LearnPress 4.5.1+ supporting USDT, USDC, USD1, DAI stablecoins and gold-backed XAUT.
- Added AES-256-GCM encrypted Sandbox/Live credential storage with Payment key scope validation and secret stripping across multi-pass LearnPress settings saves.
- Added invoice reuse and fail-closed `InvoiceReplacement` before issuing replacement invoices on changed totals or currencies.
- Added signed REST webhook verification (`X-Webhook-Signature`, dual-`v1=` rotation), reverse API verification, `AmountGuard`, per-order MySQL locking, event deduplication, and 5-minute WP-Cron reconciliation.
- Added administrator-only full and overpayment refund creation, verification (`VerifiedRefund`), and LearnPress order status projection.
