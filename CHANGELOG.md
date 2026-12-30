# Changelog

All notable changes to the Paymos gateway extension for Paymenter are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and
this project uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

The public release history also lives at [paymos.io/changelog](https://paymos.io/changelog).

## [Unreleased]

## [1.0.18] - 2026-12-30

- fix(cms-plugins): align php-sdk floor to ^1.14.2 and add standalone CI to all 11 Tier-1 CMS repos
- chore: rebuild canonical CMS package

## [1.0.17] - 2026-12-30

- fix(plugins,sdks): harden webhook env parity, retry storms, SSRF, redirects & release scripts (Waves 3-10)
- chore: bundle Paymos PHP SDK v1.14.2
- chore: rebuild canonical CMS package

## [1.0.16] - 2026-12-28

- security(plugins): enforce active-environment isolation and strict boolean is_test across 26 packages
- chore: bundle Paymos PHP SDK v1.14.1

## [1.0.15] - 2026-12-27

- chore: bundle Paymos PHP SDK v1.14.0

## [1.0.14] - 2026-12-26

- chore: bundle Paymos PHP SDK v1.13.4
- chore: rebuild canonical CMS package

## [1.0.13] - 2026-12-16

- fix(plugins): sanitize raw exception messages in legacy CMS HTTP controllers and promote addons.ddev.com LIVE

## [1.0.12] - 2026-12-08

- chore: bundle Paymos PHP SDK v1.13.3
- chore: rebuild canonical CMS package

## [1.0.11] - 2026-11-30

- chore: rebuild canonical CMS package

## [1.0.10] - 2026-11-30

- fix(plugins): harden all 12 CMS plugins, SDKs, and WordPress live CI gate to 10/10
- chore: bundle Paymos PHP SDK v1.13.2
- chore: rebuild canonical CMS package

## [1.0.9] - 2026-11-29

- chore: bundle Paymos PHP SDK v1.13.1
- chore: rebuild canonical CMS package

## [1.0.8] - 2026-11-29

- fix(paymenter,woocommerce): require php-sdk ^1.12.0 for the refund candidate store

### Changed
- `composer.json` now requires `paymos/php-sdk` `^1.12.0`, the first SDK release with the `RefundCandidateStoreInterface` that `RefundIntentStore` implements. The release ZIP already bundles a newer SDK, so installed stores see no change.

## [1.0.7] - 2026-11-28

- fix(paymenter): tell the admin about review notes by system email

### Fixed
- Manual review and `paid_late` notes also reach the admin as a Paymenter system email (Settings, system email address; listed in Admin > Email logs), at most once a day per invoice and note. Paymenter invoices have no notes; releases without system emails keep the warning log only.

## [1.0.6] - 2026-11-28

- fix(paymenter): buyer-facing checkout errors, refund safety, snapshot status

### Removed
- The `button_text` setting and its `pay_button` / `config_button_text_*` strings: Paymenter labels the payment button with the gateway name, so the setting changed nothing.

### Fixed
- Checkout errors (blocked replacement, `paid_late`, API `4xx`) now reach the buyer as a localized message in the payment modal instead of a "Server Error" page.
- A definitive `4xx` on invoice creation ends the pending attempt; the next payment creates a new invoice for the current amount. A new attempt answered with an already final invoice is not bound to the Paymenter invoice.
- A passed local `expires_at` reads the invoice back from Paymos before replacing it, so a buyer who already picked a network keeps the same payment link.
- An invoice paid another way no longer hides a later Paymos payment: non-final events record their real status, and the Paymos payment is recorded with its transaction and a manual-review note.
- Manual review and `paid_late` notes are logged at `warning`, so they survive `LOG_LEVEL=warning`.
- Line items priced at `0.00` are sent in `products[]` instead of dropping the whole list.
- Full refund projection passes a `float` to `ExtensionHelper::refundLocally()` (Paymenter master signature) and treats a transaction with `refunded_amount` as already refunded.
- `Gateway::refund()` called inside Paymenter's database transaction sends nothing and points the admin to the Paymos refunds panel, so a rolled-back transaction can no longer erase the record of a refund already sent.
- The refunds panel served over `GET` (route and invoice page) only reads local state. Refunds created in the Paymos dashboard are found by the 10-minute schedule; a plugin refund is updated by the refund webhook, the schedule, or the CSRF-protected "Check status".
- The 10-minute reconciliation tolerates a 30-second schedule drift instead of skipping every other run, and pages through more than 50 open invoices.
- Connect shows the server's reason (for example the HTTPS requirement) instead of a generic error.

## [1.0.5] - 2026-11-27

- chore(cms): register Blesta Marketplace #466, update store status, fix Paymenter arch lint [skip ecosystem release]
- chore: rebuild canonical CMS package

### Added
- One-Click **Connect Paymos** (`ConnectHandler`, `CredentialStore`, `resources/views/connect.blade.php`) using RFC 8628 `DeviceConnectClient` bound to slug `paymenter` and the installation's HTTPS URL, storing Sandbox and Live credentials inside an AES-256-GCM envelope keyed from Laravel `config('app.key')`.
- Crash-safe checkout (`CheckoutService`) with pre-POST `STATUS_CREATING` intent recovery, `paid_late_noted` guard, fail-closed `InvoiceReplacement::close()`, `InvoiceRenewal`, `$invoice->remaining` priority, and `products[]` line-item forwarding (1–50 items with amount-only fallback).
- Multi-environment webhook verification (`CallbackProcessor`) via `MultiEnvironmentWebhookVerifier` (Sandbox + Live, dual-`v1=`, 300s skew, `200`/`409`/`401`/`400`), `withdrawal.*` refund routing, `InvoiceReverseVerifier`, `AmountGuard`, roll-back guard, and note-only `invoice.paid_late`.
- Scheduled 10-minute reconciliation (`Reconciler` + `Paymos::boot()` Laravel `Schedule` registration) sweeping unpaid invoices over the last 24 hours with 600-second throttling alongside background refund reconciliation.
- Full refunds lifecycle (`RefundIntentStore`, `RefundAdapter`, `resources/views/refunds-panel.blade.php`) implementing `RefundIntentStoreInterface`, `RefundCandidateStoreInterface`, `NativeRefundProjectorInterface`, `RefundCoordinator`, `RefundDiscovery`, and `RefundCopy` for both `full` and `overpayment` modes, with async-safe `ExtensionHelper::refundLocally()` projection strictly inside `applyCompleted()`.
- Strict admin authorization (`admin.gateways.update` / `Gate::allows('update', Gateway::class)` for Connect, `admin.invoices.update` / `Gate::allows('update', Invoice::class)` for Refunds) and CSRF protection on all admin routes, rejecting regular customers with HTTP `403`.
- Six native localization catalogs (`lang/{en,ru,de,es,tr,zh-Hans}.php`) and `Translation` resolver.

### Changed
- Replaced manual credential settings in `Paymos::getConfig()` with Filament `Placeholder` (Connect Paymos), `mode` (`sandbox`/`live`), and `button_text`.
- Updated `composer.json` to require `paymos/php-sdk: ^1.11.0` and point all repository URLs to `https://github.com/Paymos-labs/paymenter`.

### Removed
- Legacy manual-credential `GatewayService.php` MVP implementation and obsolete standalone `scripts/package.py` / `dist/Paymos-Paymenter-v1.0.0.zip` artifacts.

## [1.0.4] - 2026-11-26

- docs(plugins): add 6-language READMEs (EN/zh-CN/ru/es/de/tr) and YouTube walkthrough previews across all 25 Paymos-labs repos
- chore: bundle Paymos PHP SDK v1.13.0

### Added
- One-Click **Connect Paymos** (`ConnectHandler`, `CredentialStore`, `resources/views/connect.blade.php`) using RFC 8628 `DeviceConnectClient` bound to slug `paymenter` and the installation's HTTPS URL, storing Sandbox and Live credentials inside an AES-256-GCM envelope keyed from Laravel `config('app.key')`.
- Crash-safe checkout (`CheckoutService`) with pre-POST `STATUS_CREATING` intent recovery, `paid_late_noted` guard, fail-closed `InvoiceReplacement::close()`, `InvoiceRenewal`, `$invoice->remaining` priority, and `products[]` line-item forwarding (1–50 items with amount-only fallback).
- Multi-environment webhook verification (`CallbackProcessor`) via `MultiEnvironmentWebhookVerifier` (Sandbox + Live, dual-`v1=`, 300s skew, `200`/`409`/`401`/`400`), `withdrawal.*` refund routing, `InvoiceReverseVerifier`, `AmountGuard`, roll-back guard, and note-only `invoice.paid_late`.
- Scheduled 10-minute reconciliation (`Reconciler` + `Paymos::boot()` Laravel `Schedule` registration) sweeping unpaid invoices over the last 24 hours with 600-second throttling alongside background refund reconciliation.
- Full refunds lifecycle (`RefundIntentStore`, `RefundAdapter`, `resources/views/refunds-panel.blade.php`) implementing `RefundIntentStoreInterface`, `RefundCandidateStoreInterface`, `NativeRefundProjectorInterface`, `RefundCoordinator`, `RefundDiscovery`, and `RefundCopy` for both `full` and `overpayment` modes, with async-safe `ExtensionHelper::refundLocally()` projection strictly inside `applyCompleted()`.
- Strict admin authorization (`admin.gateways.update` / `Gate::allows('update', Gateway::class)` for Connect, `admin.invoices.update` / `Gate::allows('update', Invoice::class)` for Refunds) and CSRF protection on all admin routes, rejecting regular customers with HTTP `403`.
- Six native localization catalogs (`lang/{en,ru,de,es,tr,zh-Hans}.php`) and `Translation` resolver.

### Changed
- Replaced manual credential settings in `Paymos::getConfig()` with Filament `Placeholder` (Connect Paymos), `mode` (`sandbox`/`live`), and `button_text`.
- Updated `composer.json` to require `paymos/php-sdk: ^1.11.0` and point all repository URLs to `https://github.com/Paymos-labs/paymenter`.

### Removed
- Legacy manual-credential `GatewayService.php` MVP implementation and obsolete standalone `scripts/package.py` / `dist/Paymos-Paymenter-v1.0.0.zip` artifacts.

## [1.0.3] - 2026-11-25

- fix(plugins): accept stamped SemVer and avoid PHP 8.5 setAccessible deprecation in plugin tests
- fix(plugins): resolve 13 live CMS runtime issues in FOSSBilling 0.8.9, Paymenter v1.5.9, and Blesta 6.0.5

### Added
- One-Click **Connect Paymos** (`ConnectHandler`, `CredentialStore`, `resources/views/connect.blade.php`) using RFC 8628 `DeviceConnectClient` bound to slug `paymenter` and the installation's HTTPS URL, storing Sandbox and Live credentials inside an AES-256-GCM envelope keyed from Laravel `config('app.key')`.
- Crash-safe checkout (`CheckoutService`) with pre-POST `STATUS_CREATING` intent recovery, `paid_late_noted` guard, fail-closed `InvoiceReplacement::close()`, `InvoiceRenewal`, `$invoice->remaining` priority, and `products[]` line-item forwarding (1–50 items with amount-only fallback).
- Multi-environment webhook verification (`CallbackProcessor`) via `MultiEnvironmentWebhookVerifier` (Sandbox + Live, dual-`v1=`, 300s skew, `200`/`409`/`401`/`400`), `withdrawal.*` refund routing, `InvoiceReverseVerifier`, `AmountGuard`, roll-back guard, and note-only `invoice.paid_late`.
- Scheduled 10-minute reconciliation (`Reconciler` + `Paymos::boot()` Laravel `Schedule` registration) sweeping unpaid invoices over the last 24 hours with 600-second throttling alongside background refund reconciliation.
- Full refunds lifecycle (`RefundIntentStore`, `RefundAdapter`, `resources/views/refunds-panel.blade.php`) implementing `RefundIntentStoreInterface`, `RefundCandidateStoreInterface`, `NativeRefundProjectorInterface`, `RefundCoordinator`, `RefundDiscovery`, and `RefundCopy` for both `full` and `overpayment` modes, with async-safe `ExtensionHelper::refundLocally()` projection strictly inside `applyCompleted()`.
- Strict admin authorization (`admin.gateways.update` / `Gate::allows('update', Gateway::class)` for Connect, `admin.invoices.update` / `Gate::allows('update', Invoice::class)` for Refunds) and CSRF protection on all admin routes, rejecting regular customers with HTTP `403`.
- Six native localization catalogs (`lang/{en,ru,de,es,tr,zh-Hans}.php`) and `Translation` resolver.

### Changed
- Replaced manual credential settings in `Paymos::getConfig()` with Filament `Placeholder` (Connect Paymos), `mode` (`sandbox`/`live`), and `button_text`.
- Updated `composer.json` to require `paymos/php-sdk: ^1.11.0` and point all repository URLs to `https://github.com/Paymos-labs/paymenter`.

### Removed
- Legacy manual-credential `GatewayService.php` MVP implementation and obsolete standalone `scripts/package.py` / `dist/Paymos-Paymenter-v1.0.0.zip` artifacts.

## [1.0.2] - 2026-11-25

- chore: rebuild canonical CMS package

### Added
- One-Click **Connect Paymos** (`ConnectHandler`, `CredentialStore`, `resources/views/connect.blade.php`) using RFC 8628 `DeviceConnectClient` bound to slug `paymenter` and the installation's HTTPS URL, storing Sandbox and Live credentials inside an AES-256-GCM envelope keyed from Laravel `config('app.key')`.
- Crash-safe checkout (`CheckoutService`) with pre-POST `STATUS_CREATING` intent recovery, `paid_late_noted` guard, fail-closed `InvoiceReplacement::close()`, `InvoiceRenewal`, `$invoice->remaining` priority, and `products[]` line-item forwarding (1–50 items with amount-only fallback).
- Multi-environment webhook verification (`CallbackProcessor`) via `MultiEnvironmentWebhookVerifier` (Sandbox + Live, dual-`v1=`, 300s skew, `200`/`409`/`401`/`400`), `withdrawal.*` refund routing, `InvoiceReverseVerifier`, `AmountGuard`, roll-back guard, and note-only `invoice.paid_late`.
- Scheduled 10-minute reconciliation (`Reconciler` + `Paymos::boot()` Laravel `Schedule` registration) sweeping unpaid invoices over the last 24 hours with 600-second throttling alongside background refund reconciliation.
- Full refunds lifecycle (`RefundIntentStore`, `RefundAdapter`, `resources/views/refunds-panel.blade.php`) implementing `RefundIntentStoreInterface`, `RefundCandidateStoreInterface`, `NativeRefundProjectorInterface`, `RefundCoordinator`, `RefundDiscovery`, and `RefundCopy` for both `full` and `overpayment` modes, with async-safe `ExtensionHelper::refundLocally()` projection strictly inside `applyCompleted()`.
- Strict admin authorization (`admin.gateways.update` / `Gate::allows('update', Gateway::class)` for Connect, `admin.invoices.update` / `Gate::allows('update', Invoice::class)` for Refunds) and CSRF protection on all admin routes, rejecting regular customers with HTTP `403`.
- Six native localization catalogs (`lang/{en,ru,de,es,tr,zh-Hans}.php`) and `Translation` resolver.

### Changed
- Replaced manual credential settings in `Paymos::getConfig()` with Filament `Placeholder` (Connect Paymos), `mode` (`sandbox`/`live`), and `button_text`.
- Updated `composer.json` to require `paymos/php-sdk: ^1.11.0` and point all repository URLs to `https://github.com/Paymos-labs/paymenter`.

### Removed
- Legacy manual-credential `GatewayService.php` MVP implementation and obsolete standalone `scripts/package.py` / `dist/Paymos-Paymenter-v1.0.0.zip` artifacts.

## [1.0.1] - 2026-11-25

- chore: bundle Paymos PHP SDK v1.13.0

### Added
- One-Click **Connect Paymos** (`ConnectHandler`, `CredentialStore`, `resources/views/connect.blade.php`) using RFC 8628 `DeviceConnectClient` bound to slug `paymenter` and the installation's HTTPS URL, storing Sandbox and Live credentials inside an AES-256-GCM envelope keyed from Laravel `config('app.key')`.
- Crash-safe checkout (`CheckoutService`) with pre-POST `STATUS_CREATING` intent recovery, `paid_late_noted` guard, fail-closed `InvoiceReplacement::close()`, `InvoiceRenewal`, `$invoice->remaining` priority, and `products[]` line-item forwarding (1–50 items with amount-only fallback).
- Multi-environment webhook verification (`CallbackProcessor`) via `MultiEnvironmentWebhookVerifier` (Sandbox + Live, dual-`v1=`, 300s skew, `200`/`409`/`401`/`400`), `withdrawal.*` refund routing, `InvoiceReverseVerifier`, `AmountGuard`, roll-back guard, and note-only `invoice.paid_late`.
- Scheduled 10-minute reconciliation (`Reconciler` + `Paymos::boot()` Laravel `Schedule` registration) sweeping unpaid invoices over the last 24 hours with 600-second throttling alongside background refund reconciliation.
- Full refunds lifecycle (`RefundIntentStore`, `RefundAdapter`, `resources/views/refunds-panel.blade.php`) implementing `RefundIntentStoreInterface`, `RefundCandidateStoreInterface`, `NativeRefundProjectorInterface`, `RefundCoordinator`, `RefundDiscovery`, and `RefundCopy` for both `full` and `overpayment` modes, with async-safe `ExtensionHelper::refundLocally()` projection strictly inside `applyCompleted()`.
- Strict admin authorization (`admin.gateways.update` / `Gate::allows('update', Gateway::class)` for Connect, `admin.invoices.update` / `Gate::allows('update', Invoice::class)` for Refunds) and CSRF protection on all admin routes, rejecting regular customers with HTTP `403`.
- Six native localization catalogs (`lang/{en,ru,de,es,tr,zh-Hans}.php`) and `Translation` resolver.

### Changed
- Replaced manual credential settings in `Paymos::getConfig()` with Filament `Placeholder` (Connect Paymos), `mode` (`sandbox`/`live`), and `button_text`.
- Updated `composer.json` to require `paymos/php-sdk: ^1.11.0` and point all repository URLs to `https://github.com/Paymos-labs/paymenter`.

### Removed
- Legacy manual-credential `GatewayService.php` MVP implementation and obsolete standalone `scripts/package.py` / `dist/Paymos-Paymenter-v1.0.0.zip` artifacts.

## [1.0.0] - 2026-11-25

- feat(cms): rebuild Blesta, FOSSBilling, and Paymenter to full Paymos CMS lifecycle standard [skip ecosystem release]
- feat(plugins,distribution): add Package B hosting/billing gateways (Blesta, FOSSBilling, Paymenter) and archive Forge change [skip ecosystem release]
- chore: bundle Paymos PHP SDK v1.12.0
- chore: rebuild canonical CMS package

### Added
- One-Click **Connect Paymos** (`ConnectHandler`, `CredentialStore`, `resources/views/connect.blade.php`) using RFC 8628 `DeviceConnectClient` bound to slug `paymenter` and the installation's HTTPS URL, storing Sandbox and Live credentials inside an AES-256-GCM envelope keyed from Laravel `config('app.key')`.
- Crash-safe checkout (`CheckoutService`) with pre-POST `STATUS_CREATING` intent recovery, `paid_late_noted` guard, fail-closed `InvoiceReplacement::close()`, `InvoiceRenewal`, `$invoice->remaining` priority, and `products[]` line-item forwarding (1–50 items with amount-only fallback).
- Multi-environment webhook verification (`CallbackProcessor`) via `MultiEnvironmentWebhookVerifier` (Sandbox + Live, dual-`v1=`, 300s skew, `200`/`409`/`401`/`400`), `withdrawal.*` refund routing, `InvoiceReverseVerifier`, `AmountGuard`, roll-back guard, and note-only `invoice.paid_late`.
- Scheduled 10-minute reconciliation (`Reconciler` + `Paymos::boot()` Laravel `Schedule` registration) sweeping unpaid invoices over the last 24 hours with 600-second throttling alongside background refund reconciliation.
- Full refunds lifecycle (`RefundIntentStore`, `RefundAdapter`, `resources/views/refunds-panel.blade.php`) implementing `RefundIntentStoreInterface`, `RefundCandidateStoreInterface`, `NativeRefundProjectorInterface`, `RefundCoordinator`, `RefundDiscovery`, and `RefundCopy` for both `full` and `overpayment` modes, with async-safe `ExtensionHelper::refundLocally()` projection strictly inside `applyCompleted()`.
- Strict admin authorization (`admin.gateways.update` / `Gate::allows('update', Gateway::class)` for Connect, `admin.invoices.update` / `Gate::allows('update', Invoice::class)` for Refunds) and CSRF protection on all admin routes, rejecting regular customers with HTTP `403`.
- Six native localization catalogs (`lang/{en,ru,de,es,tr,zh-Hans}.php`) and `Translation` resolver.

### Changed
- Replaced manual credential settings in `Paymos::getConfig()` with Filament `Placeholder` (Connect Paymos), `mode` (`sandbox`/`live`), and `button_text`.
- Updated `composer.json` to require `paymos/php-sdk: ^1.11.0` and point all repository URLs to `https://github.com/Paymos-labs/paymenter`.

### Removed
- Legacy manual-credential `GatewayService.php` MVP implementation and obsolete standalone `scripts/package.py` / `dist/Paymos-Paymenter-v1.0.0.zip` artifacts.

