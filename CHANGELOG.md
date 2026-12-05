# Changelog

## 1.0.0

- Added Paymos Hosted Checkout payment gateway (`PaymosLearnPress\Gateway`) for LearnPress 4.5.1+ supporting USDT, USDC, USD1, DAI stablecoins and gold-backed XAUT.
- Added AES-256-GCM encrypted Sandbox/Live credential storage with Payment key scope validation and secret stripping across multi-pass LearnPress settings saves.
- Added invoice reuse and fail-closed `InvoiceReplacement` before issuing replacement invoices on changed totals or currencies.
- Added signed REST webhook verification (`X-Webhook-Signature`, dual-`v1=` rotation), reverse API verification, `AmountGuard`, per-order MySQL locking, event deduplication, and 5-minute WP-Cron reconciliation.
- Added administrator-only full and overpayment refund creation, verification (`VerifiedRefund`), and LearnPress order status projection.
