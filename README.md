# Larabill - Professional Billing & Invoicing for Laravel

<!-- AI-BADGES:START profile=essential -->
[![Latest Version](https://img.shields.io/packagist/v/aichadigital/larabill.svg?style=flat-square)](https://packagist.org/packages/aichadigital/larabill)
[![Total Downloads](https://img.shields.io/packagist/dt/aichadigital/larabill.svg?style=flat-square)](https://packagist.org/packages/aichadigital/larabill)
[![Pipeline](https://gitlab.castris.com/aichadigital/larabill/badges/main/pipeline.svg?style=flat-square)](https://gitlab.castris.com/aichadigital/larabill/-/pipelines)
[![Coverage](https://gitlab.castris.com/aichadigital/larabill/badges/main/coverage.svg?style=flat-square)](https://gitlab.castris.com/aichadigital/larabill/-/pipelines)
[![PHPStan level 8](https://img.shields.io/badge/PHPStan-level%208-brightgreen.svg?style=flat-square&logo=php)](https://phpstan.org/)
[![PHP Version](https://img.shields.io/packagist/php-v/aichadigital/larabill.svg?style=flat-square&logo=php)](https://packagist.org/packages/aichadigital/larabill)
[![Laravel Version](https://img.shields.io/badge/Laravel-13.x-red.svg?style=flat-square&logo=laravel)](https://laravel.com)
[![License](https://img.shields.io/packagist/l/aichadigital/larabill.svg?style=flat-square)](https://packagist.org/packages/aichadigital/larabill)
<!-- AI-BADGES:END -->

> Development happens on
> [gitlab.castris.com](https://gitlab.castris.com/aichadigital/larabill).
> The GitHub repository is a read-only distribution mirror: issues and pull
> requests opened there are not seen.

> 📘 **What larabill does today** — [REFERENCE.md](REFERENCE.md) (also in `vendor/aichadigital/larabill/`): scope, document types and series, numbering, transactions, payment methods, extension points, current limits and the checked index of public entry points.

> 🔒 **Stability contract (effective from v6.0.0)** — larabill is a closed, stable product governed by [STABILITY.md](STABILITY.md): breaking changes only enter with a qualified, documented usage imperative; every major is auto-upgradeable from the previous one; deprecations live through at least one full major before removal. As of 6.0 the deprecated backlog is empty. One **planned major** exists (agreement model redesign — see the notice below).

> 🔔 **Planned major — agreement model redesign ([ADR-015](docs/ADR-015-agreement-anatomy-modality-cadence-lifecycle.md))** — a major release is being planned that redesigns the service agreement model: lifecycle states unify `CANCELLED`/`EXPIRED` into `CLOSED` with a data-driven closure-reason vocabulary, billing cadence becomes a quantity + unit model instead of a closed enum, agreements gain explicit modality (recurring / one-time / non-billable) and renewal attributes, and a per-product guarantee/refund window is introduced. There will be **no second engine and no logic coexistence**; the retired public surface ships through 7.0 as **deprecated shims** (working, mapped to the new model) and is removed in 8.0, honouring the deprecation window of [STABILITY.md](STABILITY.md). Data migrations ship with the release, treating existing rows. Status: decision accepted, implementation pending — see [ADR-015](docs/ADR-015-agreement-anatomy-modality-cadence-lifecycle.md) and [STABILITY.md](STABILITY.md).

> ℹ️ **Schema upgrade policy (stable versions = respect for data)** — since 1.0, larabill treats your database as a contract: schema changes ship WITH their upgrade path. Every release that touches tables includes a data-aware migration (existing rows are transformed, never discarded), and breaking majors ship an `UPGRADE-X.md` guide in the dist. To upgrade an existing install: `composer update aichadigital/larabill`, re-run `php artisan larabill:install --no-migrate` (idempotent — if you run on published copies it adds only the NEW ones; otherwise it publishes nothing, see [Migrations](#migrations)), then `php artisan migrate`. Never use `migrate:fresh` on a database with real data.

> ⚠️ **Upgrading?** Follow the guides sequentially: [UPGRADE-4.0.md](UPGRADE-4.0.md) (3.x → 4.0, VAT verification moves to [`lararoi`](https://github.com/aichadigital/lararoi)), [UPGRADE-5.0.md](UPGRADE-5.0.md) (4.x → 5.0, real fiscal series separated from the fiscal type), [UPGRADE-6.0.md](UPGRADE-6.0.md) (5.x → 6.0, deprecated surface removed — zero migrations), [UPGRADE-7.0.md](UPGRADE-7.0.md) (6.x → 7.0, agreement model redesign) and [UPGRADE-9.0.md](UPGRADE-9.0.md) (8.x → 9.0, advance invoices, PHP 8.4 / Laravel 13, shim retirement).

## 📈 Version support

| larabill line | PHP | Laravel | Support status |
| -- | -- | -- | -- |
| **9.x** | **8.4+** | **13** | **Active** |
| 8.x | 8.3+ | 12–13 | Security fixes only, until **2027-02-24** (Laravel 12 security EOL, per https://laravel.com/docs/releases) |
| 7.x and older | — | — | End of support |

Version lines track Laravel's majors: a new larabill major follows the new Laravel and abandons the previous lines, which keep receiving security fixes only for as long as their Laravel version does (stack policy: AID-1793). 9.x is the Laravel 13 line, so 8.x is the Laravel 12 line: its security support ends with Laravel 12's, even when installed on Laravel 13. Apps on Laravel 13 move to 9.x, which requires PHP 8.4. EOL dates are taken from the policy published at https://laravel.com/docs/releases, never from memory.

Larabill is a professional, **UUID-first** billing and invoicing package for Laravel applications. It provides tax calculation for Spain/EU/worldwide and flexible invoice generation with immutability protection, plus an optional thin bridge to intra-community VAT/NIF verification (delegated to the [`lararoi`](https://github.com/aichadigital/lararoi) package). The consumer app's `users.id` MUST be UUID v7 char(36) — see [`docs/setup-uuid.md`](docs/setup-uuid.md) and [ADR-006](docs/ADR-006-uuid-first-no-agnostic.md).

## 🎯 Features

### Core Functionality
- **Invoice Management**: UUID-based IDs, sequential numbering, proforma invoices, immutable records
- **Tax Calculation**: Spanish (IVA), Canary Islands (IGIC), Ceuta/Melilla (IPSI), EU reverse charge, worldwide
- **VAT/NIF Verification (optional)**: thin bridge that delegates to the `lararoi` package (VIES and other providers). Not wired into invoice issuance — reverse charge is driven by the `is_roi_taxed` flag
- **Fiscal Data Management**: Company and customer fiscal configurations with temporal validity
- **PDF Generation**: Built-in invoice PDF generation using DomPDF
- **EU Compliance**: Full support for EU B2B reverse charge and destination VAT rules

### Technical Excellence
- **String UUID v7**: Ordered UUIDs for invoices and the consumer's `users.id` (ADR-006)
- **FixedDecimal money**: Precise monetary value objects backed by base-100 integers (no floating-point errors)
- **Preflight check**: `larabill:install` aborts cleanly when `users.id` is not UUID-compatible
- **Temporal Validity**: Fiscal configurations with `valid_from`/`valid_until` dates
- **Invoice Immutability**: Protection against modifications after issuance
- **Non-overlapping prices**: at most one active price per article and billing frequency on any date, enforced on write (ADR-012)

## 📦 Requirements

- PHP ^8.4 (the platform check refuses PHP 8.3 — use PHP 8.4 or later locally and in CI)
- Laravel ^13.0
- `users.id` UUID v7 char(36) — see [`docs/setup-uuid.md`](docs/setup-uuid.md)

## 🚀 Installation

### Via Composer

```bash
composer require aichadigital/larabill
```

### Publish Configuration

```bash
php artisan vendor:publish --tag="larabill-config"
```

### Run the Installer

```bash
php artisan larabill:install
```

This checks that `users.id` is UUID-compatible, publishes the config, and tells you to run (or runs) `php artisan migrate`.

### Migrations

`php artisan migrate` runs larabill's migrations straight from the package, in every environment, production included. There is nothing to publish.

An application that prefers to own the files can publish copies of them: the first `larabill:install` in production does it when no larabill migration has run yet, and `larabill:install --force` does it anywhere. From then on the copies in `database/migrations` are the only source, in every environment:

- Commit them, and never rename, move or delete them.
- Run `php artisan larabill:install --no-migrate` after each update, to publish the new ones.

If the copies are incomplete, or a migration would run twice, `migrate` stops before the first one and names the files and the way out. Limits of that check:

- It knows a copy by its file name, not by its content.
- It looks at `database/migrations` and the registered migration paths, not at the files of `migrate --path`. Larabill's migrations are not part of a `--path` run unless you name their directory.
- `migrate:fresh` drops the tables before any check.
- `larabill:install` reads the default connection. To restore lost copies from the records of another one, run it with `DB_CONNECTION` set to that one.

### Diagnostic Commands

```bash
# List article prices that are active at the same time for the same article
# and billing frequency. Read-only; exits 1 when any pair exists.
php artisan larabill:diagnose-price-overlaps
```

Larabill enforces at most one active price per article and billing frequency on
any given date (ADR-012), and rejects writes that would break it. A database
written before that invariant may already hold overlapping prices, so run this
as a **pre-upgrade gate** and resolve what it reports. It does not repair
anything on purpose: deciding which of two prices survives is a pricing
decision, and it is yours.

### Manual Installation (if preferred)

```bash
# Run migrations
php artisan migrate

# Seed default data
php artisan db:seed --class="AichaDigital\Larabill\Database\Seeders\TaxRatesSeeder"
```

## ⚙️ Configuration

### Environment Variables

Add these to your `.env` file:

```env
# Invoice Numbering
LARABILL_INVOICE_PREFIX="FAC"
LARABILL_PROFORMA_PREFIX="PRO"

# Optional: override the User model class. Must use UUID v7 char(36) ids.
LARABILL_USER_MODEL="App\\Models\\User"
```

### Model Configuration

The user model resolves through `user_model` (env `LARABILL_USER_MODEL`) in `config/larabill.php`:

```php
'user_model' => env('LARABILL_USER_MODEL', App\Models\User::class),
```

`models.user` is an optional explicit override — when set to an existing class it wins over `user_model`. If neither key points to an existing class, larabill fails loudly (no silent default). Package models can be swapped through the `models` block:

```php
'models' => [
    'invoice' => \AichaDigital\Larabill\Models\Invoice::class,
    'invoice_item' => \AichaDigital\Larabill\Models\InvoiceItem::class,
    // ...
],
```

## 🏗️ Architecture

### Fiscal Data Model

Larabill separates company and customer fiscal data with temporal validity:

```
CompanyFiscalConfig    → Issuer fiscal settings (one active at a time)
UserTaxProfile         → Customer fiscal data, temporally versioned per user
Invoice                → Immutable invoice with fiscal snapshot
```

**Key principles**:
- The customer is a `User` (ADR-003); businesses and sub-accounts are modelled with `parent_user_id`. The legacy `CustomerFiscalData` model was removed.
- Company config changes apply from a specific date forward
- `UserTaxProfile` records are temporally versioned (`valid_from`/`valid_until`) — never modify past records
- Invoices capture a fiscal snapshot at creation time
- Invoices are **absolutely immutable** once issued

### UUID Strategy

Larabill uses **string UUID v7** for invoices:

```php
// Model with UUID
use AichaDigital\Larabill\Concerns\HasUuid;

class Invoice extends Model
{
    use HasUuid;
}

// Migration
$table->uuid('id')->primary();
```

### Monetary Values (FixedDecimal)

**Money is stored as base-100 integers and exposed as `FixedDecimal` value objects** (from `lara100`), so there are no floating-point errors. You assign the unscaled base-100 integer; reading the attribute returns a `FixedDecimal`:

```php
// Assign the base-100 integer (€12.34 → 1234):
$invoice->total_amount = 1234;

// Reading the attribute returns a FixedDecimal value object
// (base-100 backed, scale 2) — not a raw int:
$money = $invoice->total_amount; // FixedDecimal
```

Invoice and invoice-item money attributes use the `FixedDecimalCast` (scale 2) from the `lara100` package. Note: query-builder access (`->value()`, `->sum()`, `->where()`) returns the raw integer, while Eloquent attribute access returns a `FixedDecimal`.

## 📖 Usage

### Creating an Invoice

```php
use AichaDigital\Larabill\Services\InvoiceService;

$invoiceService = app(InvoiceService::class);

$invoice = $invoiceService->createInvoice([
    'billable_user_id' => $user->id, // UUID v7 of the billed customer (ADR-003)
    'items' => [
        [
            'description'  => 'Professional Service',
            'quantity'     => 100,           // base-100: 100 = 1.0 unit
            'base_price'   => 10000,         // base-100: 10000 = €100.00
            'tax_group_id' => $taxGroup->id, // resolves the applicable VAT/IGIC/IPSI
        ],
    ],
]);
```

Invoice numbers are correlative per series (`invoice_series_control`, EU/RD 1619/2012): `fiscal_number`, `prefix`, `series_number` and `fiscal_year` all derive atomically from `InvoiceNumberingService`. An active `CompanyFiscalConfig` must exist — `createInvoice()` snapshots the issuer's fiscal data and refuses to emit without it.

> **Removed in 6.0:** the former `BillingService` quick-start path is gone — `InvoiceService` is the emission path. See [UPGRADE-6.0.md](UPGRADE-6.0.md) for the 1:1 mapping.

### Tax Calculation

```php
use AichaDigital\Larabill\Services\TaxCalculationService;

$taxService = app(TaxCalculationService::class);

// Calculate taxes for a single line. Amounts are base-100 integers. The
// applicable rate (Spanish IVA, Canary IGIC, Ceuta/Melilla IPSI, EU reverse
// charge or destination VAT) is resolved from the TaxGroup and the customer's
// fiscal profile — not passed in directly.
$result = $taxService->calculateForInvoiceItem([
    'quantity'         => 100,           // base-100: 1.0 unit
    'base_price'       => 10000,         // base-100: €100.00
    'tax_group_id'     => $taxGroup->id,
    'billable_user_id' => $user->id,     // optional: drives B2B / destination rules
]);

// $result keys (base-100 integers + breakdown):
//   taxable_amount, total_tax_amount, total_amount, tax_group_id, taxes_applied
```

### VAT/NIF Verification (optional bridge to lararoi)

Intra-community VAT/NIF verification is owned by the [`lararoi`](https://github.com/aichadigital/lararoi) package. Larabill exposes a single thin bridge action that delegates to lararoi's contract and returns its canonical result unchanged:

```php
use AichaDigital\Larabill\Actions\VerifyVatNumber;

// Pass the VAT number WITHOUT the country prefix ("B12345678", not "ESB12345678").
$result = VerifyVatNumber::run('B12345678', 'ES');

if ($result['is_valid']) {
    echo 'Valid VAT for: '.$result['company_name'];
}
```

Providers (VIES, isvat, vatlayer, …), caching and optional tracking are configured in lararoi, not here — publish its config with `php artisan vendor:publish --tag="lararoi-config"`. This bridge is **not** wired into invoice issuance: reverse charge is decided by the invoice's `is_roi_taxed` flag, never by a live lookup.

### Company Fiscal Configuration

```php
use AichaDigital\Larabill\Models\CompanyFiscalConfig;

// Get current active config
$config = CompanyFiscalConfig::getActive();

// Create new config (the previous active one is auto-closed)
$newConfig = CompanyFiscalConfig::createNew([
    'tax_id'        => 'ESB12345678',
    'business_name' => 'Your Company S.L.',
    'address'       => 'Calle Test 123',
    'city'          => 'Madrid',
    'zip_code'      => '28001',
    'country_code'  => 'ES',
    'is_oss'        => true,
    'valid_from'    => now(),
]);
```

### User Tax Profile

The customer is a `User` (ADR-003); their fiscal data lives in `UserTaxProfile`, temporally versioned. This replaces the removed `CustomerFiscalData` model.

```php
use AichaDigital\Larabill\Models\UserTaxProfile;

// Get the active fiscal profile for a user
$profile = UserTaxProfile::getActiveForOwner($user->id);

// Create a new profile (previous stays as history)
$newProfile = UserTaxProfile::createForOwner($user->id, [
    'fiscal_name'  => 'Client SARL',
    'tax_id'       => 'FR12345678901',
    'country_code' => 'FR',
    'is_company'   => true,
]);
```

## 🧪 Testing

```bash
# Run all tests
composer test

# Run specific tests
composer test -- --filter=Invoice

# Run with coverage
composer test-coverage

# Static analysis
vendor/bin/phpstan analyse
```

**Current status (v3.1.3)**: 928 tests passing on SQLite, plus MySQL 8 integration tests (real column types and unique constraints) and fork-based concurrency tests. The UUID-first contract is demonstrated on MySQL 8.

## 📚 Documentation

| Document | Description |
|----------|-------------|
| [ARCHITECTURE.md](docs/ARCHITECTURE.md) | Core architecture and domain model |
| [setup-uuid.md](docs/setup-uuid.md) | UUID-first onboarding for the consumer app |
| [ADR-006](docs/ADR-006-uuid-first-no-agnostic.md) | UUID-first decision (supersedes the agnostic id contract) |
| [TAX_RATES_MIGRATION_GUIDE.md](docs/TAX_RATES_MIGRATION_GUIDE.md) | Tax rates migration guide |
| [STABILITY.md](STABILITY.md) | Stability contract: how larabill evolves from v6.0.0 |
| [UPGRADE-4.0.md](UPGRADE-4.0.md) | Upgrade guide: larabill 3.x → 4.0 (VAT verification bridge) |
| [UPGRADE-5.0.md](UPGRADE-5.0.md) | Upgrade guide: larabill 4.x → 5.0 (fiscal series vs fiscal type) |
| [UPGRADE-6.0.md](UPGRADE-6.0.md) | Upgrade guide: larabill 5.x → 6.0 (deprecated surface removed) |
| [UPGRADE-9.0.md](UPGRADE-9.0.md) | Upgrade guide: larabill 8.x → 9.0 (advance invoices, PHP 8.4 / Laravel 13, shim retirement) |
| [CHANGELOG.md](CHANGELOG.md) | Version history and breaking changes |

For AI agents working with this package, see [.claude/project.md](.claude/project.md).

## 🗺️ Roadmap

### Shipped
- ✅ Core invoice management (immutable records, UUID v7, sequential numbering, proforma)
- ✅ Spanish tax system (IVA, IGIC, IPSI)
- ✅ EU reverse charge (B2B) and destination VAT
- ✅ Fiscal data with temporal validity (`CompanyFiscalConfig`, `UserTaxProfile`)
- ✅ `FixedDecimal` money type (base-100, no floating-point errors)
- ✅ VeriFACTU integration (Spain AEAT) via `lara-verifactu`
- ✅ Grouped payments
- ✅ Legal-retention contract (`LegallyRetainable`) for GDPR tooling

### Under consideration
- Subscription billing
- Payment gateway integration (Stripe, PayPal, Redsys)
- Advanced reporting

See the [CHANGELOG](CHANGELOG.md) for the full release history.

## 🤝 Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## 🔒 Security

Please review [our security policy](../../security/policy) on how to report security vulnerabilities.

## 📄 License

GNU Affero General Public License v3.0 (AGPL-3.0-or-later). See [LICENSE.md](LICENSE.md) for details.

This means:
- ✅ You can use, modify, and distribute this software
- ✅ You must share any modifications under the same license
- ⚠️ If you run this as a network service, you must provide the source code to users
- ⚠️ You must preserve copyright and attribution notices

## 👥 Credits

- [AichaDigital](https://aichadigital.es)
- [All Contributors](../../contributors)
