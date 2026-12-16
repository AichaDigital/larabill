# Changelog

All notable changes to `larabill` will be documented in this file.

## [Unreleased]

## [9.8.0] - 2026-12-16

> **Ships migrations: no.** From 9.7.0: `composer update aichadigital/larabill`, nothing else — no seed, no publish, no config step. A published `config/larabill.php` without the new key gets the default. `grouped_payments.method` and `credit_movements.method` are `unsignedTinyInteger` columns without a CHECK, so the new payment method needs no schema change. **From 9.6.0 or earlier, read the 9.7.0 entry first:** its change to `php artisan migrate` in production applies on the way, and its ritual (`composer update aichadigital/larabill`, `php artisan larabill:install --no-migrate`, `php artisan migrate`) is the one to run.

### Added

- **Simplified invoice (factura simplificada, AID-2376; RD 1619/2012 arts. 4.1.a and 7.1).** A SIMPLIFIED fiscal document, numbered in the `simplified` series, or in an explicit series that `larabill.invoice_numbering` configures for no other fiscal type, collected like any invoice (`openForCollection()` then `receive()`).
  - `InvoiceService::createInvoice()` accepts `type => 'simplified'`. With `rectifies_invoice_id`, or with an explicit `series` that `larabill.invoice_numbering` configures for another fiscal type, it throws `InvalidSimplifiedInvoiceRequestException` (new, `@api`) before any write.
  - `InvoiceService::convertAndIssue()` and `convertProformaToInvoice()` accept the option `type => 'invoice'|'simplified'`. Absent or `null`, a proforma converts to an ordinary invoice exactly as before. **Any other value now throws `InvalidArgumentException`** (in 9.6.0 an unknown `type` was ignored). On a replay the existing child is resolved first, and an explicit `type` that differs from it throws `ConversionTypeMismatchException` (new, `@api`). `convertProformaToInvoice()` returns a matching child as it is, issued or not, whatever the series configuration or the limit say now. `convertAndIssue()` then issues a matching unissued child, or throws `SimplifiedInvoiceLimitExceededException` if it no longer fits.
  - Limit: `larabill.simplified_invoice.max_total` (env `LARABILL_SIMPLIFIED_MAX_TOTAL`), base-100, default `40000` (400.00, VAT included). A total equal to the limit is accepted. The default is read at the point of use, so a config published before 9.8.0 still gets it. The value must be an integer, or a string of digits that reads back unchanged (so `040000` and a value beyond the integer range are refused); anything else (`400.00`, `1.9`, `40000oops`, `true`) throws `InvalidArgumentException` instead of being truncated.
  - The limit compares the GREATER of the header total and the sum of the line totals, VAT included.
  - `InvoiceService::issue()` refuses a SIMPLIFIED row above the limit with `SimplifiedInvoiceLimitExceededException` (new, `@api`) **before a number is consumed**, for any DRAFT or PREPARED row however it was created (also `Invoice::create()`). The conversion with `type => 'simplified'` refuses before writing anything.
  - The series and the rectification link of a simplified document are checked where the row is decided, with `InvalidSimplifiedInvoiceRequestException`. `createInvoice()` and `convertProformaToInvoice()`, before it creates a new simplified child, check the series the row will carry — the explicit `series`, or the configured `simplified` series when none is given — so a configured `simplified` series equal to another type's series is refused before any write. `issue()` checks the row it reloads under its lock, beside the limit and before a number is consumed: a SIMPLIFIED row whose stored `prefix` is a series configured for another fiscal type, or whose `rectifies_invoice_id` is set (an update after creation, or a configuration changed since), is refused and stays unnumbered. A stored `prefix` that is simply no longer the configured `simplified` series, and belongs to no other type, still issues in it. A replay that returns an existing child is not checked at conversion; `issue()` checks it while it is unissued.
  - `InvoiceService::fitsSimplifiedInvoice(Invoice|FixedDecimal): bool` (new, `@api`): the same rule, side-effect free, to ask before charging. A raw amount is rounded to cents like the model cast.
  - The package decides no policy: it does not refuse a simplified invoice for a customer with a tax id, and it adds no tax-id guard to ordinary invoices.
  - **`TemplateInvoiceType` gains a fifth case, `SIMPLIFIED` (backing value `4`, registry key `simplified`).** Code with an exhaustive `match` over the enum must add the arm. The view `larabill::pdf.invoice.simplified` is titled «FACTURA SIMPLIFICADA» and prints no recipient block. On the stock rendering path it prints the stock reverse-charge or exempt mention only when the document charges no tax at all: no header tax and no non-zero entry in any line's tax breakdown.
- **Direct debit as a payment method (AID-2398).** `PaymentMethod::DirectDebit` (value `4`, label «Direct debit» / «Domiciliación bancaria») for money collected by SEPA direct debit (domiciliación). `GroupedPaymentService::register()` gains a trailing optional parameter `PaymentMethod $method = PaymentMethod::Card` and stores it on the payment. **Old:** `register()` recorded every grouped payment as `Card`. **New:** it records the method the caller names; a call that names none still records `Card`, so existing callers see no change.
  - **A `match` over `PaymentMethod` without a `default` arm needs the new arm, even with no direct debit recorded.** PHP throws `UnhandledMatchError` as soon as such a `match` receives `DirectDebit`: when it meets a stored direct debit, and also on any screen that loops over `PaymentMethod::cases()` (a select of methods, a legend) and passes each case through it, which fails on its first render after the update. A consumer that matches every case of the enum (to label, report or reconcile payments) must add `PaymentMethod::DirectDebit`. Nothing in larabill matches on it beyond `label()` and `toArray()`, which include the new case.
  - The replay of a `register()` key is unchanged (`ReplayPolicy::Legacy`: payer, currency, amount and invoice ids). The method is not compared and is not part of the derived key, as with the reference and the date: a retry that names another method returns the payment already recorded, with its original method.
  - **Lists of methods offer the new case.** A select built from `PaymentMethod::cases()` or `toArray()` now shows «Direct debit», and `Rule::enum(PaymentMethod::class)` accepts `4`. The package does not stop it from being used on money going out: `CustomerCredit::refund()` and the one-off sale refund (`SaleRefundRequest`) accept `DirectDebit`, although a direct debit is not a way to pay a customer back. Filtering it out of those choices is the consumer's decision.
  - Going back to a release without this case: a row stored with `4` cannot be read by it (`ValueError` when the `method` cast runs). Downgrade only before any direct debit is recorded.
  - Other paths that set the method keep their behaviour: `PaymentService::receive()`, the voucher sale, the one-off sale and `CustomerCredit::refund()` already take it from the caller and now accept `DirectDebit` too.
- **`REFERENCE.md` (AID-2429), in the package root and in the dist:** what larabill does in this release, what it leaves to the consumer, its transaction and numbering contracts, its extension points and current limits with their tickets, and an index of the public entry points. `tests/Unit/Contract/ReferenceSurfaceIndexTest.php`, in the default suite, fails when a public entry of the indexed classes appears, disappears or changes its signature without the index changing. `README.md` points to it.

### Changed

- **A SIMPLIFIED row now renders with the `simplified` template.** Before 9.8.0 it rendered with `fiscal`, or with `reverse-charge` or `exempt` when the document was one of those, recipient block included. A consumer registry row or override of those three types no longer applies to SIMPLIFIED rows; with no `simplified` registry row the stock view is used, with no seed, publish or config step.
- **`createInvoice(['type' => 'simplified'])` now creates a simplified invoice.** Before 9.8.0 an unknown `type` fell into the default branch, so this call created an ordinary invoice in the ordinary series. It now creates a SIMPLIFIED document in its configured `simplified` series, subject to the limit.
- `InvoiceTemplate::getAvailableTypes()` gains `'simplified' => 'Factura Simplificada'`.
- **Compatibility (CONSTITUTION §8): why these are in the 9.x line and not a major.** This release refuses, or answers differently, calls that 9.7.0 accepted. The first three points below are narrowings approved under §9 by the owner (umbrella record `governance/changes/2026-12-16-larabill-9-8-0-estrechamiento-simplificada.md`). The other three are effects of the same additions, declared in that record. Precedents: 9.7.0, 9.5.0 and 8.3.0 shipped declared narrowings in a minor. A document already issued keeps its number and its data: `issue()` returns it unchanged, and only its rendering can differ (fourth point).
  - **An unknown `type` in `convertAndIssue()` or `convertProformaToInvoice()` throws `InvalidArgumentException`.** 9.7.0 ignored the option and produced an ordinary invoice, also on a replay. Now that the option chooses the fiscal type, ignoring a misspelled value would number a document of a type the caller did not ask for. Way out: omit `type`, or pass `'invoice'`. `createInvoice()` is not narrowed: there an unknown `type` still creates an ordinary invoice.
  - **`createInvoice(['type' => 'simplified'])` creates a simplified invoice, subject to its limit.** 9.7.0 did not know the word and created an ordinary invoice. Keeping that would issue an ordinary invoice to a caller that names the simplified type. Way out, for a caller that wants the old result: `type => 'invoice'`, or no `type`.
  - **`issue()` refuses a SIMPLIFIED row above the limit, in a series configured for another fiscal type, or with `rectifies_invoice_id` set.** 9.7.0 numbered all three. It only concerns rows the consumer wrote itself, because no 9.7.0 service created a SIMPLIFIED row. A warning that does not stop would still consume a number for a document that exceeds the legal amount or repeats the printed numbers of another type. Way out: an ordinary invoice for the amount, the `simplified` series for the number, a rectificative for the correction.
  - **A SIMPLIFIED row renders with the `simplified` template.** 9.7.0 rendered it with `fiscal`, or with `reverse-charge` or `exempt` when the document was one of those, recipient block included. Way out, for a consumer with its own design: a default registry row of type `simplified` that points to its view.
  - **The other effects of `type => 'simplified'`.** The two conversion methods ignored it in 9.7.0 and produced an ordinary invoice; they now produce a simplified one, refuse a total above the limit, and throw `ConversionTypeMismatchException` when the proforma already has an ordinary child. In the conversions and in `createInvoice()`, the request is also refused when no `simplified` series is configured and none is passed (`MissingFiscalSeriesException`) or when the series is configured for another fiscal type; `createInvoice()` also refuses it together with `rectifies_invoice_id`. Way out: the same as above, plus setting `larabill.invoice_numbering.series.simplified`.
  - **Code that extends or matches what grew.** A subclass of `GroupedPaymentService` that overrides `register()` with the 9.7.0 signature no longer loads (PHP fatal error): add the trailing `PaymentMethod $method = PaymentMethod::Card`. A `match` without a `default` arm over `PaymentMethod` or `TemplateInvoiceType` needs the new arm, as said above.

### Known limits

- A row inserted directly as already ISSUED and numbered (`Invoice::create()` with the issuance fields) never goes through `issue()`, so it bypasses every issuance guard, the simplified limit included. This holds for every type and predates 9.8.0; the historical import relies on it.
- The limit carries no currency: it is compared in the document's own units, with no conversion.
- `fitsSimplifiedInvoice()` answers the amount only; it does not say whether the simplified series is configured.
- `Invoice::final()` selects the ordinary series only, as before this release: an issued simplified invoice is not in it (AID-2422).
- A caller that issues inside its own transaction and then reads the document's lines again in that transaction reads its snapshot: render the PDF after commit, from a fresh instance. The stored document and its frozen tax data are the issued ones.
- The recipient omission is a property of the stock view. A consumer's own registry template for `simplified` is the consumer's responsibility.
- Issuing a simplified invoice reads its lines with a locking read, which under REPEATABLE READ also locks the index gap after them until the transaction ends. (i) An insert of invoice lines by another connection may wait until that transaction commits. Measured on MySQL 8.4 and MariaDB 11.4: the first line of another invoice whose id sorts after the issued one in the `invoice_id` index waits when no other invoice's lines sit between the two, goes through at once when some do, and goes through once the issuing transaction commits (`tests/Integration/Mysql/SimplifiedLineGapWaitEngineTest.php`). (ii) A transaction that does more than issue one simplified invoice (it issues a second one, or inserts invoice lines afterwards) can be a deadlock victim (error 1213) and must be retried at the caller's outermost transaction; `issue()` called as the outermost transaction retries by itself (`tests/Concurrency/SimplifiedIssueConcurrencyTest.php`, case D2: a second conversion inserts its lines and issues after the first issue). Concurrent conversions of distinct proformas into a series already in use measured no engine deadlock on either path (same file, case D1 and its baseline); the first use of a series may still meet a numbering deadlock, retried by the package at its outermost transaction, as before this release. None of this can leave a document half-issued, a gap or a duplicate number.
- The simplified limit reads a document's lines through its `items()` relation, as `calculateTotals()`, the frozen tax data and the PDF do: a row hidden by a global scope of the configured line model (`larabill.models.invoice_item`) is absent from the line sum the limit compares and from those parts (`tests/Feature/SimplifiedInvoice/SimplifiedInvoiceRound5Test.php`); the header, which the limit also compares, is not recomputed from the lines: `issue()` compares the row it reloads under its lock, `convertProformaToInvoice()`, before it creates a new simplified child, the proforma it reloads under its lock, `fitsSimplifiedInvoice()` the header of the instance it is given. One reader of lines does not go through the relation: the refund plan of a one-off sale reads the stored rows (`OneOffSaleService::buildRefundPlan()`, unchanged in this release, AID-2400), so under such a line model a full refund rectifies rows the original did not show. The stock line model is not affected.
- The series crossing is refused only for simplified documents, and only against the series `larabill.invoice_numbering` configures for another fiscal type (and the legacy `invoice_prefix` and `proforma_prefix`). An explicit series that no configuration names, but that another type has already used, is not detected when the document is created: at issue its fiscal number collides with the unique index on `fiscal_number` and `issue()` throws `Illuminate\Database\UniqueConstraintViolationException`. No duplicate document is produced, no number is consumed, and the simplified draft remains. The comparison is case-sensitive, while the database collation may not be: with the ordinary series configured as `FAC`, an explicit simplified series `fac` passes the check and then collides at issue as above (measured on MySQL 8.4 and MariaDB 11.4 with `utf8mb4_unicode_ci`). An ordinary or rectificative document with an explicit series of another type (pre-existing) is tracked, with this general crossing, in AID-2391.
- `createInvoice(['type' => 'simplified'])` does not check the limit when it creates the row: above the limit, its issuance step refuses with `SimplifiedInvoiceLimitExceededException` and an unnumbered simplified draft remains. Ask `fitsSimplifiedInvoice()` first to avoid it.
- Concurrent conversions of one proforma asking for different types leave one child; the other type is refused (`tests/Concurrency/ProformaConversionTypeConcurrencyTest.php`, MySQL 8.4 and MariaDB 11.4).

### Not in this release

- Substitution of a simplified invoice by a full one (art. 15.6): AID-2379.
- The VeriFACTU adapter still decides F2 by an empty recipient tax id, not by the serie, and never emits F3. A SIMPLIFIED row whose customer profile has a tax id would be registered as F1 with recipient data while its PDF prints none. Tracked in AID-2324.
- A rectificative of a simplified invoice whose customer has no tax id is mapped by the VeriFACTU adapter (`VerifactuAdapter::mapInvoiceType()`) as R1 without a recipient, which lara-verifactu rejects (rule 1189); it should be R5. This only matters with VeriFACTU registration active: the rectificative is still issued and numbered in larabill. Pre-existing, tracked in AID-2327.

## [9.7.0] - 2026-12-12

> **Ships migrations: no new ones, but `php artisan migrate` in production changes — read the first entry.** Upgrade: the usual ritual, `composer update aichadigital/larabill`, `php artisan larabill:install --no-migrate`, `php artisan migrate`.

### Fixed

- **larabill's migrations load in production (AID-2653).** The package registered its migrations in every environment except `production`, so the first production deploy of an application that had not published them failed on the missing tables. **Old:** in production `migrate` ran only copies published by `larabill:install`; with none, it created no larabill table and said nothing. **New:** the environment no longer counts. The package loads its own migrations unless `database/migrations` holds published copies; then the copies are the only source, also outside production, where both sets used to load and collide. What each install sees:
  - **Never published:** `php artisan migrate --force` creates the whole schema. **An installation that has the package in production and never created its tables gets them on its next `migrate`.**
  - **Published and up to date:** no change. The copies stay the source, and nothing runs twice.
  - **Partly published (a newer larabill, `larabill:install` not run again): `migrate` now fails** before its first migration with `MigrationSourceException`, naming what is missing. It used to end in success without the new tables. Way out: `php artisan larabill:install --no-migrate`, then `migrate`.
  - **Published and migrated, but the copies are gone** (pruned, never committed) **or live in another directory: `migrate` now fails** before its first migration instead of creating the tables again. Way out: `php artisan larabill:install --no-migrate` restores them under the names the database records; copies in another directory move to `database/migrations`, not renamed.
- **`larabill:install` no longer gives a migration a second name (AID-2653).** **`--force`, old:** it deleted the published copies and wrote them under new timestamps, so the next `migrate` ran them again and failed on the first table. **New:** it overwrites them in place. **Without `--force`, new:** a copy that ran and is missing is restored under its recorded name; a migration the package's own files already ran is not published; an application with published copies can complete them before its `users` table exists (it warns that `users.id` was not checked); and an application with published copies gets the new ones in any environment, not only in production. A first `larabill:install` in production, before any larabill migration ran, still publishes.
- **The VeriFactu breakdown no longer drops or repeats a line base (AID-2065).** Two defects in `VerifactuAdapter::toVerifactuBreakdowns()` (behind `InvoiceVerifactuService::registerInvoice()`):
  - **A net negative untaxed base was dropped.** Lines without tax entries are one exempt row, but the row was emitted only for a positive net, so an untaxed discount or credit line vanished from the breakdown (header base 90,00 €, breakdown 100,00 €). **New:** the exempt row carries the net untaxed base whatever its sign; a net of exactly zero still emits no row. Note: the exempt row still has no exemption cause, which lara-verifactu 1.x refuses at XML build — so an invoice whose untaxed lines net to a non-zero amount is now refused loudly by lara-verifactu instead of being declared wrong (AID-2068). A line with a single 0 % tax entry is not untaxed and is not affected.
  - **A line with several tax entries declared its base once per entry.** A `TaxGroup` with two rates (e.g. VAT + recargo de equivalencia), or a frozen line carrying two entries, doubled its base in the breakdown. **New: such a line is refused** — a new refusal on an existing path — with a `ValidationException` (key `verifactu`) before anything is persisted, like the other adapter guards. Surcharge support is a separate feature. This also refuses a multi-entry line with zero base and zero tax, which used to yield coherent zero rows. Issuance, PDF and settlement of these lines are unchanged. The breakdown still trusts frozen tax entries as given (a frozen entry without `amount` counts as zero).
- **`OneOffSaleService::settle()` now resumes a sale past S1, as 9.6.0 promised (AID-2063).** In 9.6.0, once S1 had committed (stage `Paid`) or the S3 marker had (stage `Issuing`), every later `settle()` with the same key threw `SaleStageException`, and `release()` refuses those stages too: a failure between stages (a crash, a deadlock, or a `FiscalConfigChangedException` from the conversion or the issuance) left a POSTED payment with no invoice and no allocation, and no call could move the sale. **Old:** `SaleStageException` at `Paid` and `Issuing`. **New:** the same request re-runs S1's checks against the frozen expectation and the locked proforma, then the same `PaymentService::process()` call under `ReplayPolicy::Full`, which returns the recorded payment without writing; `settle()` goes on to S2-S4 and ends `Settled` with that payment, one invoice and one allocation. A different amount, payer or currency still throws `SaleChargeMismatchException`; a different reference, method or received date under the key throws `IdempotencyConflictException`; both write nothing. A reservation released concurrently is reported as not found. `Settled` keeps replaying its evidence; `release()` stays allowed at `Reserved` only.
- **A resumed one-off sale re-checks its currency and its funding before it numbers and collects (AID-2063).** Resuming makes the time between stages unbounded, so two checks the stages lacked are now enforced. **`InvoiceService::issue()`:** an invoice born of a sale reservation (`sale_reservation_id`) locks its fiscal config and is refused with `SaleIntegrityException` (`currency_drift`) **before the correlative is consumed** when the config currency differs from the reservation's frozen `expected_currency`, the same rule the voucher sale already had; the invoice stays PREPARED and unnumbered. **S4 (`settle()`):** under its locks the funding payment must still be POSTED (`payment_reversed` otherwise) and its currency must match the issued document's (`currency_drift`); nothing is allocated and the stage stays `Issuing`. Ordinary invoices and refund rectificatives carry no `sale_reservation_id` and are not affected.
- **A one-off sale is dated at its payment instant outside UTC (AID-2063).** Since 9.6.0, S4 of `OneOffSaleService::settle()` dated the allocation from the request's instant converted to UTC, while S1 stores the payment's `paid_at` in the application timezone; Eloquent writes the datetime without converting it. **Old:** with an application timezone other than UTC, the allocation's `applied_at` and the sale invoice's `paid_at` landed one zone offset earlier than the payment (measured with `Europe/Madrid`: payment 23:30 UTC, allocation and invoice 22:30 UTC), on **every** one-off sale, resumed or not. **New:** the allocation takes the locked payment's `paid_at`, as the voucher sale already did, and the invoice's `paid_at` follows it. Rows written by 9.6.0 are not rewritten; with `app.timezone = UTC` nothing changes.
- **Compatibility (CONSTITUTION §8): why these are fixes in the 9.x line and not a major.** This release refuses three uses that 9.6.0 accepted. The two narrowings, VeriFactu lines with several taxes and `migrate` on published copies, are approved under §9 by the owner (umbrella record `governance/changes/2026-11-20-larabill-9-7-0-estrechamiento-verifactu.md`). Precedents: 9.5.0 and 8.3.0 shipped declared narrowings in a minor.
  - **A line with several tax entries in the VeriFactu breakdown (AID-2065).** No compatible fix exists: the correct row for VAT plus recargo de equivalencia shares one base, and the frozen tax entries do not say which one is the surcharge. Splitting the base declares bases that do not exist; declaring it once, with the other entries on a zero base, declares the surcharge as a VAT rate. Support needs a new snapshot field (AID-2069). **The refusal includes a line with zero base and zero tax, which 9.6.0 declared correctly.** Keeping that case was possible and was rejected: such a line has no fiscal content to declare, no known consumer produces it, and an unconditional rule is easier to reason about. Way out: give that line a group with a single rate, or leave it out of the invoice.
  - **`migrate` on partly published copies (AID-2653).** 9.6.0 ended in success without creating the new tables. A warning that does not stop would leave the same incomplete schema behind the same apparent success.
  - **`migrate` on published copies that ran and are gone (AID-2653). 9.6.0 had nothing to do here, and that was correct.** Now that the package loads its own migrations, going on would create the tables again. Skipping in silence what the database records under another name is the closest compatible option. It was rejected because later migrations would be split between two sources, and a rebuild from zero would not reproduce the database. Way out, in both cases: `php artisan larabill:install --no-migrate`, then `migrate`.
  - **Waiting for a 10.0** would keep wrong fiscal records and a broken first production deploy through the whole 9.x line.

## [9.6.0] - 2026-11-15

> **Ships migrations: 056 (`add_one_off_sales`).** Upgrade: `composer update aichadigital/larabill` then `php artisan migrate` — or re-run `larabill:install` (additive: it skips the migrations already published and publishes only the new one), then `php artisan migrate`. No backfill: a 9.5 database has no reservation, no refund; every DDL step is guarded and resumable.

### Added

- **One-off sale without vouchers (AID-1997).** `InvoiceService::openForCollection()` — the named C1 transition: an ISSUED fiscal invoice is born with its collection axis at DRAFT and no allocation writer accepts it; this is the only transition that moves it DRAFT → PENDING (refusals typed and exhaustive, idempotent past DRAFT). `OneOffSaleService::reserve()`/`release()` — the C2 reservation: one live reservation per proforma under the proforma lock, the frozen expectation, the immutable freeze, released history coexisting with new reservations, spent keys never re-entering. New models `SaleReservation`/`SaleRefund`, enums `SaleReservationStage`/`SaleRefundStage`, migration `056 add_one_off_sales` (`sale_reservations`, `sale_refunds` with the frozen `bucket_plan`, `invoices.sale_reservation_id`/`sale_refund_id`). `OneOffSaleService::settle()` — the C3/C4 settlement: four resumable stages (charge recorded with no credit movement, conversion under the reservation's authorization, issuance, collection through the C1 transition and one allocation); a mismatching charge refuses with zero writes; a Settled reservation replays the evidence. `ReceiveRequest::forOneOffSale()`. `OneOffSaleService::refund()` — the credit-free refund (D8 rev11): a durable intent first (capacity reserved under the reservation lock, the COMPLETE frozen fiscal plan and the frozen sources stored on the intent), refund-owned issuance (both links in the phase-1 commit, pre-number checks through a bare-PDO verification primitive below Laravel's event system on the pinned write connection), and the R3 split (close → post-commit detection → the intent flip as the refund's last write). No credit movements, no allocation reversal, the funding payment stays POSTED. New public surface: `SaleRefundRequest`, `SaleRefundResult`, `InsufficientRefundableException`.

## [9.5.0] - 2026-11-09

> **Ships migrations: no.** Upgrade: `composer update aichadigital/larabill`, nothing else.

### Fixed

- **`PaymentService::receive()`, `PaymentService::allocate()` and `GroupedPaymentService::register()` refuse to run inside a caller's transaction (AID-1884).** Inside a caller's transaction that had already made a plain read, their row locks returned current rows but the sums that decide how much is left — the outstanding of an invoice, what is left of a credit entry — were read from the caller's REPEATABLE READ snapshot. A payment committed by another connection in between was invisible to them, and both calls committed. Measured on 9.4.0, MySQL 8.4 and MariaDB 11.4, against an invoice or an entry of 100,00: `receive()` allocated **140,00** (invoice left `PARTIALLY_PAID`), `allocate()` left **140,00** of exits on the entry, and `register()` collected **160,00** (invoice `PAID`). `register()`'s docblock called a wrapper «fail-safe»; that stopped being true in 9.0.0, when it began to accept `PARTIALLY_PAID` invoices. The three methods now call the same guard as `reverse()`, `reverseAllocation()`, `CustomerCredit::apply()`/`refund()` and the voucher writes, as their first statement: above `larabill.payments.base_transaction_level` (default `0`; `1` under `RefreshDatabase`) they throw `PaymentOutsideTransactionRequiredException` before reading or validating anything. This narrows what the three methods accept, as a fix under `STABILITY.md` rule 5 (precedent: the same guard on `GroupedPaymentService::reverse()` in 8.3.0). Every case that changes, above the base level:
  - **A wrapper with a prior read** (the defect). **Old:** both writes committed and over-collected. **New:** refused; nothing is written.
  - **A wrapper with no prior read** (`DB::transaction(fn () => $payments->receive(...))`). **Old:** `receive()` and `allocate()` ran correctly. **New:** refused. `register()` was never safe here, because it reads before writing.
  - **An allocation-free `receive()` (credit only) inside a wrapper. Old:** ran. **New:** refused.
  - **A same-key replay inside a wrapper. Old:** returned the original payment. **New:** refused.
  - **Error precedence. Old:** an invalid payload inside a wrapper threw `GroupedPaymentValidationException`. **New:** it throws `PaymentOutsideTransactionRequiredException`; the payload is validated only once the call runs outside the wrapper.
- **The way out is to call them outside your transaction** and do your own work before or after. Raising `larabill.payments.base_transaction_level` is an opt-out, not a repair: it only stops the refusal, and a call inside a transaction that has already read still sums stale rows. Keep it at `0` in production and at the level your test harness opens (`1` under `RefreshDatabase`) in tests.
- **Not changed:** `PaymentService::process()` (`@internal`) stays unguarded. `register()` calls it after its own transaction has returned, at the caller's level; `VoucherSaleService` calls it inside its own transaction with a request that carries no allocations, so it never reads those sums. `CreditMovement::linkAdvanceInvoice()` keeps its own documented, unenforced caller contract.
- **Who notices:** only a caller that runs one of the three methods inside its own `DB::transaction()` (or below a `beginTransaction()`), production or tests. A test suite already running at `base_transaction_level = 1` under `RefreshDatabase` notices only where a test adds a second transaction around the call. The 9.4.0 note that described `receive()`/`allocate()` as tolerating a wrapper with no prior read is superseded by this entry.
- **Compatibility (CONSTITUTION §8): why this is a fix in the 9.x line and not a major.** The refused patterns that were correct on 9.4.0 — a wrapper with no prior read, an allocation-free `receive()` or a same-key replay inside a wrapper — cannot be told apart at runtime from the unsafe one: a plain read the caller made earlier in its transaction leaves no trace the package can observe, so the transaction level is the only boundary it can enforce. The compatible alternative (keeping every pattern working by keeping running totals on the locked rows, which needs a schema change) was evaluated and rejected in the spec; locking reads for the sums were rejected for the gap-lock deadlocks of AID-715. Precedent: 8.3.0 shipped the same guard on `GroupedPaymentService::reverse()` as a narrowing in a minor. The narrowing is approved under §9 by the owner (umbrella record `governance/changes/2026-11-09-larabill-9-5-0-estrechamiento-pagos.md`).
- **The consumer case found before release.** The conformance run of the reference consumer `clientes` against this release turned exactly one of its tests red: `tests/Feature/Notifications/BillingNotificationsTest.php` («sends nothing when the settlement rolls back after the success point») wrapped the whole Stripe settlement, and with it `register()`, in an extra `DB::transaction()` to simulate an outer rollback. `clientes` fixed the test (AID-1937, its MR !388) by opening the outer transaction after `register()` has run, with `base_transaction_level` untouched; with the fix its full suite and its conformance suite on MySQL 8.4 and MariaDB 11.4 show no difference against 9.3.1. Production code of `clientes` calls none of the three methods inside a transaction and is not affected.

## [9.4.0] - 2026-11-07

> **Ships migrations: no.** Upgrade: `composer update aichadigital/larabill`, nothing else.

### Fixed

- **Credit backed by an advance invoice is no longer spent as an ordinary payment (AID-1856).** Since 9.1 `CustomerCredit::breakdown()` separates the balance linked to an advance invoice (`CreditMovement::linkAdvanceInvoice()`) and documents that it «must not be applied as a payment»: its VAT was already declared on the advance, so paying an invoice with it declares that VAT twice. The writers did not honour it. Three behaviours change:
  - **`CustomerCredit::apply()`. Old (9.0.0 to 9.3.2):** entries linked to an advance were spent like any other, and FIFO took them first when they were the oldest. **New:** they are never taken. An amount above the consumable part of the balance (`breakdown()->consumable`) is refused with `InsufficientCreditException`, whose «available» is that consumable part, even when `balance()` covers the amount.
  - **`PaymentService::allocate()`. Old:** it funded the allocation from an advance-backed entry of the payment. **New:** it never does; above what the payment's other entries hold it refuses with `AllocationExceedsPaymentException`.
  - **`GroupedPayment::availableCredit()`. Old:** it counted what was left of advance-backed entries. **New:** it excludes it, so it reports what `allocate()` accepts.
  - **Currency inference of `apply()` on an invoice with no fiscal currency. Old:** advance-backed balance counted as a currency hint. **New:** it does not; a customer whose only credit is advance-backed gets `InsufficientCreditException` («holds no credit in any currency»), and advance-backed credit in one currency plus consumable credit in another is no longer ambiguous.
- **Not changed: `CustomerCredit::refund()`.** It keeps consuming advance-backed entries, in the same FIFO order as the rest, and each such exit keeps feeding `AdvanceInvoiceBuilder::rectificativeLines()` — the refund of an advance and its rectificative. `balance()` and `position()` keep counting the whole balance.
- **How it is decided:** on the entry's own locked row, not on an earlier read. `apply()` and `allocate()` now take a row lock on each entry they may spend, after their payment and invoice locks. A `linkAdvanceInvoice()` that committed before that lock is seen and the entry is left alone; one attempted while the call runs waits for it. The lock is one row at a time by primary key: no neighbouring row and no range waits, only a write of that same entry.
- **Who notices:** only an installation that links credit entries to advance invoices (`linkAdvanceInvoice()`, `AdvanceInvoiceBuilder::forCreditEntry()`). Without linked entries, nothing changes. To see whether advance-backed credit was spent as a payment under earlier versions — the query over-reports on purpose, because an entry applied first and linked afterwards is legitimate and also appears (the link carries no timestamp):

  ```sql
  SELECT e.id AS entry_id, e.advance_invoice_id, SUM(-x.amount) AS applied_base100
  FROM credit_movements e
  JOIN credit_movements x ON x.consumes_movement_id = e.id
  WHERE e.advance_invoice_id IS NOT NULL
    AND x.kind = 2            -- APPLIED
    AND x.reversed_at IS NULL
  GROUP BY e.id, e.advance_invoice_id;
  ```

  Those rows stay valid: they are still counted, their allocations are still reversible with `PaymentService::reverseAllocation()`, and `AdvanceInvoiceBuilder::deductionLine()` still reads them when their band is resolved.
- **Known consequence until AID-1815:** `apply()` and `allocate()` were the only paths of the package that wrote the APPLIED exit `AdvanceInvoiceBuilder::deductionLine()` reads. After this release no package path creates one on an advance-backed entry, so advance-backed balance leaves the ledger only through `refund()`. The order «apply, then compute the deduction line, then put it on the invoice» never closed — `apply()` needs an issued invoice and the line has to enter before issue — and the primitive that consumes an advance as a deduction line on a draft invoice is tracked as AID-1815.
- **Unchanged caller contract of `allocate()` and `receive()`:** call them as the outermost transaction, or inside a wrapper that has made no earlier read. Inside a caller's transaction that has already read, their sums come from that transaction's snapshot and an entry can be consumed past what it holds. This predates the release and is not changed by it; `apply()`, `refund()`, `reverse()` and `reverseAllocation()` refuse to run inside a caller's transaction and are not affected.

### Added

- **`CreditMovement::scopeNotAdvanceBacked()` and `CreditMovement::isAdvanceBacked()` (AID-1856):** the mirror of `scopeNotVoucherBacked()` / `isVoucherBacked()` for entries linked to an advance invoice. The scope narrows a read; it is not the decision of the payment paths, which is taken on locked rows.

## [9.3.2] - 2026-11-06

> **Ships migrations: no.** Upgrade: `composer update aichadigital/larabill`, nothing else.

### Fixed

- **A credit exit whose write is vetoed by a model listener now aborts the whole call (AID-1864).** **Old (9.3.1 and back to 8.3.0):** a `saving` or `creating` listener on `CreditMovement` that returned `false` for an APPLIED or REFUNDED exit made the write silently not happen, and the call still reported success. `CustomerCredit::apply()` and `PaymentService::allocate()` committed the allocation and marked the invoice as collected while the credit stayed unspent — and a later `PaymentService::reverseAllocation()` of that allocation, finding no exit behind it, wrote a new SURPLUS entry: credit the customer never had. `CustomerCredit::refund()` returned an empty collection and recorded nothing. **New:** the four exit writes go through one checked writer; a vetoed exit throws `LogicException` («The write of a credit exit was vetoed by a model listener…») and the transaction rolls back everything the call wrote — the allocation, the exits already written in that call and the invoice state. Applies to both ways an exit is written: one row per band segment, and the single row of an entry that carries a legacy exit with no band.
- **Who notices:** only an installation that registers a listener or observer on `CreditMovement` that can return `false`. Without one, nothing changes. With one, a call that used to return normally now throws; the caller must treat it as a refused operation — nothing of it was kept.
- **What the guarantee covers:** the rows written on the transaction's connection. A listener that changes the exit instead of vetoing it, or that deletes it after it is written, is not detected. In a call that writes several exits, the ones written before the vetoed one have already fired their `created`/`saved` events: what a consumer's listener did outside the database (a cache, an external call, another connection) is not undone by the rollback.
- **Not changed:** the credit entry writes (`receive()`'s remainder, the SURPLUS of a reversal) and the save of the invoice's collection state are still unchecked; a veto there is a separate, known defect.

## [9.3.1] - 2026-11-05

> **Ships migrations: no.** Upgrade: `composer update aichadigital/larabill`, nothing else.

### Fixed

- **An issued invoice keeps the currency frozen in its snapshot on the collection side; an in-place edit of the issuer configuration no longer re-denominates it.** **Old (9.3.0 and back to 8.3.0):** `CustomerCredit::apply()`, `PaymentService::receive()`/`allocate()` (via `Ledger::assertPayable()`), `GroupedPaymentService::register()` and `CustomerCredit::outstanding()` read the invoice's currency from the referenced `CompanyFiscalConfig` *as it is now*, and `apply()` compared that value with itself — so after issuing in EUR and editing the configuration to USD, `apply()` spent USD credit on the EUR document, `receive()`/`register()` accepted a USD payment and refused an EUR one, and the outstanding read counted the invoice under USD. **New:** for an **ISSUED invoice whose `fiscal_snapshot` carries a currency**, all of these use that frozen currency (what `issue()` stamped), and `apply()` decides it from the invoice row it locked. This is what `apply()`'s docblock already promised. No new public API: the reader is `Support\DocumentCurrency` (`@internal`).
- **The guarantee is limited to issued invoices with a currency in their snapshot.** A legacy issued row with no snapshot (or no currency in it) keeps the 9.3.0 fallback: its currency is still read from the referenced configuration, so an edit of that configuration still changes how its payments, credit and outstanding are read. The one addition for those rows: if the configuration's currency changes **during** an `apply()` (between the read that chooses the payments and the read under the locks), `apply()` now refuses with `GroupedPaymentValidationException::currencyMismatch()` instead of planning over payments chosen for another currency.
- **Who notices:** only an installation that edited a configuration's currency in place after issuing on it. Candidates (the snapshot is encrypted, so the per-invoice comparison is done in PHP with `Invoice::getFiscalSnapshotData()['currency']`):

  ```sql
  SELECT c.id, c.currency, COUNT(i.id) AS issued_invoices
  FROM company_fiscal_configs c
  JOIN invoices i ON i.company_fiscal_config_id = c.id
  WHERE i.invoice_document_status = 'issued'
  GROUP BY c.id, c.currency;
  ```

- **Not changed:** what currency a new invoice is issued in (the issuer configuration at issue time), `AdvanceInvoiceBuilder` (emission side), `refund()` (explicit currency), and the fixed `'EUR'` that `VerifactuAdapter` sends to `lara-verifactu` (an open question for that package's owner against the AEAT specification).
- **Known limit, not fixed here — the PDF:** the template data still carries a fixed `totals.currency = 'EUR'`, and the bundled templates print a literal `€` without reading that key. A printed PDF shows `€` whatever the document's currency, as before.

## [9.3.0] - 2026-11-03

> **Ships migrations: no.** Upgrade: `composer update aichadigital/larabill`, nothing else.

### Fixed

- **`SettlementService::rectify()` refuses a voucher-sale invoice (`InvoiceNotRectifiableException::forVoucherSale`, AID-1852).** **Old (9.2.0):** `assertRectifiable()` refused only proformas, drafts and annulled invoices, so a voucher-sale invoice could be rectified — the rectificative lowered `CustomerCredit::outstanding()` while the voucher entry it does not touch kept `balance()` whole (`refund()` never plans a voucher entry), so the customer's `position()` ROSE by the refunded amount and the refunded voucher stayed consumable. **New:** the guard reads `sale_claim_id` from the row (written by the sale only; an instance loaded without the column does not slip through) and refuses on every route — full, partial and keyed — before any write. Mirrors the `annul()` refusal shipped in 9.2.0. Refunding a voucher remains unsupported; that path waits for its fiscal decisions.

## [9.2.0] - 2026-11-03

> **Ships migrations: yes** — `2026_11_01_000001_add_voucher_sales` (055) is additive (new tables `credit_operations` and `voucher_sale_claims`; nullable `credit_movements.sale_invoice_id`, `credit_operation_id`, `service_ref`, `service_description`; nullable `invoices.sale_claim_id`), **no backfill**: a 9.1 database has no voucher, no claim and no consumption. Resumable at constraint level: tables and columns are guarded by existence and every unique, index and foreign key is ensured on its own (the schema builder emits them as separate statements), so a run interrupted between statements adds only what is missing on rerun; on SQLite the foreign keys added to existing tables are skipped (the builder cannot add them there — the SQLite path is the test suite). Upgrade: `composer update aichadigital/larabill` + `php artisan larabill:install` (idempotent — publishes 055) + `php artisan migrate`. `migrate:fresh` is never part of the path.

### Added

- **`VoucherSaleService` (`@api`, AID-1825) — the voucher sale:** accepted proforma → exact payment → voucher-sale invoice → balance → consumption. `sellVoucher(VoucherSaleRequest)` runs four resumable stages under the consumer-declared operation key: S0+S1 claims the proforma under its row lock and records the payment with **no credit entry** (recorded, not spendable); S2 converts the proforma and links the PREPARED invoice to the claim (`invoices.sale_claim_id`); S3a revalidates amount, currency and payer against the claim's frozen expectation and issues under the sale authorization — `issue()` writes the sale mark (`issued_by_sale`) **inside its own transaction**; S3b, in one transaction, moves the collection axis DRAFT → PENDING, writes **one allocation of the full payment** to the sale invoice, recomputes to PAID, creates **one voucher entry** (`sale_invoice_id`) and re-reads the whole tuple before commit. **One payment, one collection, one entry** (operator B5): after SOLD on a 100 € proforma the invoice reads PAID, 100 € collected, 0 € outstanding, and the customer holds 100 € of voucher balance. A same-key re-call replays or resumes; another payload under the key is `IdempotencyConflictException`. Money that is not a sale is **refused with a named `VoucherSaleOutcome` and zero writes** — `AmountMismatch`, `CurrencyMismatch`, `PayerMismatch`, `ProformaNotInForce`, `Duplicate` (a second key on a claimed, converting or converted proforma); its handling is administration's, outside larabill.
- **`VoucherSaleService::consumeVoucher(VoucherConsumptionRequest)` (`@api`, AID-1825):** `CONSUMED` exits FIFO across the customer's voucher-backed entries, **all or nothing** (an amount above the voucher balance refuses the whole consumption with zero writes), idempotent by the consumer's operation key (`credit_operations`, fingerprint-checked), returning one `VoucherReceiptData` per exit — the voucher-sale invoice number and date, the amount consumed, what is left on the entry and on the voucher balance. **Nothing fiscal is emitted per consumption**; the consumer renders the receipt in its own non-fiscal series.
- **`VoucherSaleService::cancelProforma(Invoice, string $actor)` (`@api`, AID-1825):** cancels a DRAFT or SENT top-up proforma under its row lock; refuses a claimed (`SaleClaimedException`), converting, converted or cancelled one (`InvoiceNotCancellableException::proformaNotInForce`). A closed proforma is never reopened.
- **Recovery reads `salesAwaitingBalance()` / `salesIncoherent()` (`@api`, AID-1825)** over the invoices carrying `sale_claim_id` (so a lost claim is listed too), each `SaleRecoveryRow` with invoice, proforma, payment, claim, stage and — for an incoherent sale — the `SaleIntegrityReason`. The same reason is what a re-call throws as `SaleIntegrityException` with zero writes: `paymentNotPosted`, `amountDrift`, `currencyDrift`, `payerDrift`, `contentDrift`, `competingAllocation`, `collectionStateUnexpected`, `claimMissing`, `documentAxisIncoherent`, `markMissing` (an ISSUED sale invoice without the mark; a PREPARED one without it is the normal crash window between the ISSUING stage write and `issue()`, and resumes). **No guarantee that a re-call completes an incoherent sale**; what a person does with it is outside this delivery. Corruption larabill cannot detect: a write outside the package that rewrites claim, invoice and payment coherently, a forged mark, or a nulled `sale_claim_id`.
- **The sale-integrity boundary (AID-1825 §1a) on CLAIMED rows only — rows a sale never touched keep the 9.1 behaviour as it stood when the payment was declared (the five rules below; the 9.1-reaching changes they needed are enumerated under Notes):** (1) no fiscal-content edit or delete of the claimed proforma, its PREPARED invoice or their lines outside the sale (`saving` and `deleting` guards on `Invoice` and `InvoiceItem`; `convertProformaToInvoice()`, `convertAndIssue()`, `issue()` and `cancelPreparedInvoice()` refuse a claimed row) — `SaleClaimedException`; (2) no collection by another path, enforced on the **allocation writers**: `PaymentService::process()` (shared by `receive()` and `GroupedPaymentService::register()`), `allocate()`, `CustomerCredit::apply()` and `reverseAllocation()` refuse an invoice with `sale_claim_id` — the deprecated collection setters are a declared, unsupported consumer mutation; (3) no voucher entry unless the re-read S3b tuple holds, and the writes of the sale and its neighbours are checked (`Support\CheckedWrite`, `@internal`): the claim and its stages, the PENDING collection status, the voucher entry, the consumption operation and its exits, the cloned lines, the totals/snapshot save and the proforma's CONVERTING freeze in `convertProformaToInvoice()`, the ISSUED document and the proforma's CONVERTED mirror in `issue()`, the CANCELLED document and the proforma release in `cancelPreparedInvoice()`, the proforma cancellation, the released claim and the REVERSED payment in `reverse()` — a `save()`/`update()`/`delete()` vetoed by a model listener throws `LogicException` inside the step's transaction instead of leaving a partial row; a BACKED claim is only ever re-proven, never rebuilt; (4) revalidation of amount, currency and billable user — on the invoice (its total, its payer and the currency of its snapshot fiscal config) **and on the payment** — plus the invoice's document axis (a BACKED claim's document must be ISSUED — a PREPARED shape under a BACKED claim is refused, never re-issued), the funding payment's reversal instant and, before settlement, the absence of any allocation, entry or `paid_at`, at S3a **before the stage advances**, again inside `issue()` under its own locks (payment first, then the invoice — before the correlative is consumed and once more after the consumer hook), and again at S3b — the re-call, `issue()` and the recovery reads apply the same predicates and name the same reasons; the voucher entry itself is proven by one predicate (from the claimed payment, expected amount, expected currency, expected payer) at S3b and in the reads, and S3b re-reads the funding payment under lock AFTER its writes; a consumption commits only if its PERSISTED exits are the consumption it declared (`SaleIntegrityReason::ConsumptionIncoherent` otherwise); a `VoucherSaleRequest` amount is cent-exact (a sub-cent amount is refused at construction, as `ReceiveRequest` does); a same-key re-call with another amount, currency, payer, method or reference is `IdempotencyConflictException`; (5) `PaymentService::reverse()` on the funding payment is allowed at stage PENDING only, releasing the claim and cancelling the PREPARED child if S2 ran; refused at ISSUING and BACKED (`SaleStageException`). The sale authorization that lets `sellVoucher()` through rules 1–2 is scoped to ONE claim and switched off while the consumer's issuance hook runs; the line guards check a line's original parent as well as its destination, so a line cannot be moved out of a claimed document; the guards take the parent row lock before reading the claim, and `Invoice`/`InvoiceItem` `save()`/`delete()` now run inside a transaction (a savepoint for callers already in one) so that lock outlives the write — an autocommit edit racing S1 either lands before the claim (the sale then refuses the amount) or waits and is refused as claimed; never inside the window.
- **Voucher filter — entries with `sale_invoice_id` only:** `CustomerCredit::apply()`, `refund()` and `inferCurrency()`, `PaymentService::allocate()` (`availableCredit()`/`consumeEntries()`) never select a voucher-backed entry; `CreditMovement::linkAdvanceInvoice()` refuses one (`InvalidCreditMovementException::voucherBacked`); `SettlementService::annul()` refuses every voucher-sale invoice — unbacked (claim in progress), with live balance or with consumptions — detected by its claim link and by its entries (`InvoiceNotAnnullableException::voucherSale`). **No ordinary refund of voucher balance in this version.**
- **`CustomerCredit::breakdown()` gains `voucherBacked`** (`CreditBreakdown::$voucherBacked`, `CreditEntryRemainder::$saleInvoiceId` / `isVoucherBacked()`): consumable + advance-backed + voucher-backed equals `balance()`; a database without vouchers reports the 9.1 figures and a zero voucher part. `CreditMovementKind::CONSUMED` (4), `CreditMovement::scopeNotVoucherBacked()` / `isVoucherBacked()`, `Invoice::saleClaim()` / `openSaleClaim()`, models `VoucherSaleClaim` and `CreditOperation`, enums `VoucherSaleStage`, `VoucherSaleOutcome`, `SaleIntegrityReason`, `CreditOperationKind`, value objects `VoucherSaleRequest`, `VoucherSaleResult`, `VoucherConsumptionRequest`, `VoucherConsumptionResult`, `VoucherReceiptData`, `SaleRecoveryRow`, exceptions `SaleClaimedException`, `SaleStageException`, `SaleIntegrityException`.
- **Optional issuance hook `VoucherSaleIssuanceHookContract::afterIssue(Invoice)` (`@api`, AID-1825):** when the consumer binds it, `issue()` calls it **inside its transaction, on the same connection**, after the sale invoice is numbered and ISSUED and the sale mark is written, and records `hook_ran` on the claim — so the local fiscal record the hook creates commits with the number or not at all. The hook receives an `ISSUED` invoice; `is_immutable` is not promised either way (the consumer seals before `register()` if its adapter requires it). `issue()` retries its transaction up to 3 times, so the hook may run more than once in one call and must be retry-safe. Not undone by a rollback: logs, events and synchronous listeners except their same-connection writes, writes on another connection, anything external; `afterCommit` callbacks run after the root commit and a failure there leaves the external outcome unknown — the consumer reconciles. Without a binding, larabill makes no fiscal call; fiscal obligations are covered with and without `lara-verifactu`.

### Notes

- **Behaviour changes that reach rows no sale ever touched (named, not hidden):** (a) `Invoice`/`InvoiceItem` `save()` and `delete()` run inside a connection transaction (a savepoint when the caller is already in one), so model events fire inside it and a throwing listener rolls the write back; (b) the ordinary conversion and issuance paths (`convertProformaToInvoice()`, `issue()`, `cancelPreparedInvoice()`), `PaymentService::receive()/process()` and `Ledger::createAllocation()` now throw `LogicException` on a write vetoed by a model listener where 9.1 ignored the `false` — a vetoed write was a corrupt document before, now it is a loud one; (c) the line guards judge the ORIGINAL parent as well as the destination, so a line of an immutable or ISSUED invoice can no longer be moved out of it (a 9.1 hole, closed); (d) a CONVERTED proforma can no longer be unfrozen (`is_immutable` true → false) — its issued child exists; an ordinary CONVERTING proforma is still released by `cancelPreparedInvoice()` as before; (e) the guards read the parent row with a locking read and adopt its committed protection columns, so a writer holding an older repeatable-read snapshot is judged by the row as it is now. Known 9.1 behaviour left as is: a raw `update(['status' => …])` on a CONVERTED proforma (a collection-status write outside any package path) is not refused by the package — it never was.
- **Consumption identity (decision):** a consumption's replay identity is payer, amount, currency, `service_ref` and `service_description` — what was consumed; `consumed_at` and `recorded_by` are retry metadata (a retry carries a new instant and may come from another actor) and do not make a same-key re-call another payload. Change the description under the same key → `IdempotencyConflictException`; change only the instant → the original exits are replayed.
- **Declared limit of the sale-integrity guarantee (decision, 2026-11-02):** the guarantee covers the package's own public paths (the five rules above), concurrent callers of those paths (the 13 fork cases of `tests/Concurrency/VoucherSaleConcurrencyTest.php`, each with a named mutation and its result on MySQL 8.4 — eleven red, two red only under a double mutation because two independent layers refuse, one declared not sensitive by construction and one whose window a plain race cannot reach, covered by its deterministic twin) and the ordinary failures of the optional issuance hook (a throwing hook rolls the issuance back; a hook that writes to a claimed row is refused; a hook that changes the funding payment's amount, currency, payer or posted state, or the invoice's collection state, makes the issuance roll back — its `reference`, `method` and `paid_at` are not compared there; a hook that never ran leaves a RESUMABLE state: the re-call completes it, and it is identifiable through the claim at stage ISSUING, but it is not listed by the recovery reads, which list only sales awaiting balance or incoherent). It does **not** cover code the consumer runs inside larabill's own process and transactions — model listeners registered on larabill's models, raw SQL or query-builder writes — when that code rewrites larabill's rows between a check and its commit: such a write is the consumer's own, it can equally rewrite during a re-read, and no amount of re-reading closes it. S3b re-reads the payment, invoice, allocation and entry, and a consumption re-reads its exits, under their locks before committing, so some faults of such code are caught; S2 and an issuance without a bound hook do not re-read after their writes. The limit is that none of this is a guarantee against such code, and it is not a protection against external writes to the database either (those were never inside the guarantee).
- **Known limit of the recovery reads:** `salesAwaitingBalance()` and `salesIncoherent()` load every invoice with a `sale_claim_id` and diagnose each with its own queries — correct, unpaginated and not one consistent snapshot. Fine for the volumes the first consumer has; a large installation should page them.
- **Out of this release, identified (AID-1825 scope decisions of 2026-11-01):** the targeted advance deduction, guard 1(d) and the annulment of an advance already deducted (AID-1815); D7, the whole-entry rule on `linkAdvanceInvoice()` — a partly consumed entry can still be linked to an advance and issued for its original gross, **not solved** (AID-1815 or a specific fix); the reverse-charge rule not re-checked at `issue()` (own ticket); `SinRegistroPrevio` cancellation in `lara-verifactu` v1.5.0 (ticket in that package); controlled receipts, refund states and operations, remainder policy, the abandon of an issued unbacked sale, the express application of an old receipt to a new proforma.

## [9.1.0] - 2026-10-29

### Added

- **`CustomerCredit::breakdown()` (`@api`, AID-1817) — the live balance split by the origin of each entry:** on a bound instance (`CustomerCredit::for($customer, $currency)`) it returns a `CreditBreakdown` (`@api`) with `consumable` (entries with no advance invoice — spendable with `apply()`), `advanceBacked` (entries with `advance_invoice_id` set — their VAT was already declared on the advance, so they are consumed as a deduction line, AID-1815, never applied as a payment) and `entries`, a FIFO-ordered list of `CreditEntryRemainder` (`@api`: movement id, remainder, advance invoice id) for the entries with a positive remainder. Each entry counts its remainder after its ACTIVE exits, so an entry linked after a partial consumption counts only what is left, and refunds weigh exactly as `refund()` placed them FIFO. **`consumable + advanceBacked` equals `balance()`.** An entry linked to an advance that is still a DRAFT counts as advance-backed. Two plain reads, no lock, no write. Additive: no existing signature or behaviour changes.

## [9.0.0] - 2026-10-27

> **⚠️ BREAKING major — read [UPGRADE-9.0.md](UPGRADE-9.0.md) before upgrading.** **Platform:** PHP `^8.4` and Laravel 13 only (AID-1778 T5d, L14/L15; the stack-wide line policy is tracked in AID-1793). **Ships migrations: yes** — `2026_10_26_000001_add_band_start_to_credit_movements` (054) adds the nullable `credit_movements.band_start` column and reconstructs the bands of 8.3.0 exits under a CONSERVATIVE RECONSTRUCTION CRITERION — **not** a proof of the historical order (L12); entries whose stored history is ambiguous stay NULL and are declared unresolvable, never guessed (§5.7 of the spec). Upgrade: `composer update aichadigital/larabill` + `php artisan larabill:install` (idempotent — publishes migration 054) + `php artisan migrate`. **`migrate:fresh` is never part of the path.** The 7.0 shim layer is retired (ADR-015 Enmienda 2) except the `BillingFrequency` family, which is deprecated to 10.0 (L16/L17).

### Added

- **`AdvanceInvoiceBuilder` (`@api`, AID-1778) — advance invoices from collected credit (art. 75.Dos LIVA):** `forCreditEntry(CreditMovement $entry, ?string $series, string $description, ?int $taxGroupId, bool $isRoiTaxed)` builds an **unnumbered DRAFT** through `InvoiceService::createInvoice()` with ONE frozen line and no article. The reverse base rule is larabill's own and exact: `base = HalfUp(gross / (1 + rate))` on `Brick\Math\BigDecimal` and `tax = gross − base` as the exact residual, so `base + tax === gross` and `total_amount === $entry->amount` to the cent. The **reverse-inclusive cent is settled** against the forward rule (J6): on the pinned case 100,00 € @ 21 % the advance carries 82,64 + 17,36 — the forward figure on the same base (8.264 × 21 % → 17,35) is a different operation this design does not adopt; its one-cent consequence is accepted and measured against the AEAT sandbox by T6 (passed, see Notes). A multi-rate tax group is refused loud (`InvalidAdvanceInvoiceException::multiRateTaxGroup`); a NULL/unresolvable group (`taxes_applied: []`) and an explicit zero-rate group (one zero entry) are **different fiscal statements**, pinned separately. `is_roi_taxed` with a real-VAT group refuses BEFORE any write (`ReverseChargeWithTaxException::forTaxGroup`). The builder is deliberately NOT idempotent (O5): duplicate drafts are valid artifacts — the one-to-one `linkAdvanceInvoice()` boundary governs, and the cleanup of orphan drafts is the consumer's. It never issues and never links; the documented consumer sequence is **build → link → issue** (§5.6).
- **`AdvanceInvoiceBuilder::deductionLine(CreditMovement $exit)` / `::rectificativeLines(CreditMovement $exit)` (`@api`, AID-1778) — the positional pro-rata serving both exits:** the frozen lines of an APPLIED exit (deduction line on the later invoice, `deducts_invoice_id` set) or of a REFUNDED exit (partial rectificative through `SettlementService::rectify()`) are computed from the exit's **STORED band** and the advance's frozen totals — `tax = f(b) − f(a)`, `base = (b − a) − tax`, with `f(c) = HalfUp(c·T/G)` on exact arithmetic and `f(G) = T`; the last exit of an entry absorbs the cent, so every exit's lines sum to the advance exactly. Bands are assigned at exit-creation time under the existing source-payment lock, **lowest free gap first**; a take spanning several free gaps is split into ONE exit row per gap.
- **`SettlementService::rectify()` gained an additive optional parameter `?array $items = null`:** when supplied, the items are used verbatim as the frozen rectificative lines (a rate the original never carried is refused — never an invented distribution) and `$amount` must be null; unkeyed, items-less calls are byte-for-byte 8.3.0.
- **`credit_movements.band_start` (base-100, nullable) + migration 054 (AID-1778):** the cent offset at which an exit's band starts on its entry's tape; NULL on entries, on rows the backfill did not fill, and on exits of unresolvable entries. **The 8.3.0 backfill applies a CONSERVATIVE RECONSTRUCTION CRITERION — not proof of the historical order (operator L12):** an entry is backfilled only when no reversed exit exists, `created_at` is strictly increasing along `id` order, and any existing advance artifact agrees with the computed bands; every other entry keeps NULL, which IS the declaration «unresolvable» — the pro-rata helper refuses it loud with `InvalidAdvanceInvoiceException::unresolvedEntryPosition` instead of inventing a split. New exits on an unresolvable entry propagate NULL; the ledger arithmetic never reads `band_start`. The migration is idempotent and resumable (DDL `hasColumn`-guarded, backfill per entry in its own transaction).
- **`InvalidAdvanceInvoiceException` (`@api`, AID-1778)** — named constructors `multiRateTaxGroup`, `multiRateTaxGroupFromSnapshot`, `notTheAdvanceEntry`, `unresolvedEntryPosition`, `brokenAdvanceSnapshot`, `itemsDoNotSumToExit`, `advanceNotAnInvoice`, `advanceNotDraft`, `cannotPlaceExit`. New named constructors on existing `@api` exceptions: `InvalidCreditMovementException::reversed`, `GroupedPaymentValidationException::creditCurrencyMismatch`, `ReverseChargeWithTaxException::forTaxGroup`, `CreditMovementAlreadyLinkedException::forAdvance`, `InvalidRectificationAmountException::itemsWithAmount`.
- **`Article::getAvailableIntervals()` (`@api`, AID-1778):** the interval-native read of an article's available cadences (a NULL element is the one-time cadence); it replaces the frequency-shaped `getAvailableFrequencies()` below.

### Changed

- **⚠️ BREAKING — `GroupedPaymentService::register()` now accepts `PARTIALLY_PAID` invoices, allocating exactly each invoice's `amountOutstanding()` under the lock (AID-1778, S6):** `amount` must equal the sum of those outstandings read under the lock — a mismatch fails with the SAME `GroupedPaymentValidationException::amountMismatch` a total mismatch raises today; the `alreadyActivelyPaid` guard is re-scoped to fire only on non-partial statuses (a partially-paid invoice holds active allocations by definition). **Legacy replay and derived keys are byte-for-byte 8.3.0 for wholly unpaid invoices** (`outstanding === total` there); a same-key replay returns the original payment verbatim regardless of outstanding drift. **Race failure modes (J3):** a partial `receive()` landing between `register()`'s two transactions now surfaces **`AllocationExceedsInvoiceException`** (the declared change of the race's failure mode), while a fully-settling one keeps the status refusal `notPayableStatus`, byte-for-byte today's.
- **⚠️ BREAKING — `CreditMovement::linkAdvanceInvoice()` links only an unnumbered DRAFT advance of kind `INVOICE`, one-to-one in BOTH directions (AID-1778):** a proforma advance → `InvalidAdvanceInvoiceException::advanceNotAnInvoice`; a non-draft advance (issued, converting, cancelled) → `::advanceNotDraft`; an advance already linked to another entry → `CreditMovementAlreadyLinkedException::forAdvance` naming the winning entry, thrown BEFORE any UPDATE so the refused entry's row stays NULL (J1). **Qualified STABILITY exception:** the narrowing ships without prior deprecation — the imperative is the measured data-integrity defect H4 (two callers could issue two advances for one entry before either linked, breaking the pro-rata); recorded in STABILITY.md and the majors registry. **Caller contract (K1):** call it as the OUTERMOST transaction, or inside a wrapper that has made NO prior read — an earlier plain read fixes the REPEATABLE READ snapshot and can stale the conflict check. **larabill does NOT prevent issuing an unlinked draft** — «only the linked one is issued» is the consumer's documented contract (L12); orphan drafts issue as ordinary invoices and their cleanup is the consumer's.
- **`CustomerCredit::refund()` may return SEVERAL REFUNDED exit rows per consumed entry (AID-1778, J5):** when the take spans several free gaps on the entry's tape, the split rule inserts one row per gap (all sharing `consumes_movement_id`), and the collection returns all of them; 8.3.0 documented one row per entry. The APPLIED path's return shape is unchanged (`apply()` returns allocations — every row of a split shares the same `allocation_id`).
- **`grouped_payment_invoice.refund_unused`, `cancellation_type`, `cancellation_requested_at` and `cancellation_effective_at` (on `article_service_status`) are no longer WRITTEN by the package (AID-1778):** the `cancel()` shims were their only writers and are removed below; `refund_unused` is still read by the indicative `calculateRefund()`. Existing values are untouched data.

### Deprecated

- **`BillingFrequency` and the frequency-shaped reads — removal in 10.0 (AID-1778, operator L17):** the `BillingFrequency` enum, `BillingInterval::toLegacyFrequency()` and `Article::getAvailableFrequencies()` are `@deprecated since 9.0.0, removal in 10.0` in favour of the interval domain (`BillingInterval`, `Article::getAvailableIntervals()`). They were left alive and undocumented by 7.0; deprecating now opens the one-full-major window STABILITY.md requires. `BillingInterval::fromLegacyFrequency()` stays alive (shipped migrations call it).
- **`RecurringBillingService`'s constructor parameters `$invoiceNumbering` and `$seriesResolver` are now formally `@deprecated` (AID-1778):** deprecated in prose since 6.10.0 (AID-836); the docblock tags now say **removal in 10.0**. No runtime notice, no behaviour change — pass only the first parameter.
- **The 8.3.0 deprecations move to removal in 10.0 (AID-1778, operator L16):** `Invoice::markAsPaidViaGroupedPayment()` / `::restoreStateViaGroupedPaymentReversal()` and the pivot columns `previous_status` / `previous_paid_at` / `active_invoice_id` were labelled «removal in 9.0»; a deprecation from 8.3 does not complete a full STABILITY.md major window at 9.0, so the labels read **removal in 10.0**.

### Removed

- **⚠️ BREAKING — the 7.0 shim layer is retired (AID-1778, ADR-015 Enmienda 2; deprecations alive through the whole 8.x):** `ServiceStatus` → `AgreementStatus`; `CancellationType` → the `agreement_causes` vocabulary + `ArticleServiceStatus::close()`/`suspend()`; `ServiceCancelled` → `ServiceClosed`/`ServiceSuspended` (the scheduled-closure materialiser no longer re-dispatches the legacy event); the two `ArticleServiceStatus::cancel()` and `ServiceLifecycleService::cancel()`/`calculateCancellationEffectiveDate()`/`processPendingCancellations()` shims → the close/suspend API and `processScheduledClosures()`; `ArticleServiceStatus::calculateNextBillingDate()`/`shouldBeBilled()` → `BillingInterval::addToDate()` via `::billingInterval()` and the state + interval gate; `Article::isRecurring()`/`scopeRecurring()` → the modality-based derivation; `Article::getPriceFor()`/`getEffectivePriceFor()`/`getBillingDaysInAdvanceFor()` and `ArticleOverride::getDiscountAmount()`/`getDiscountPercentage()` → the interval-keyed reads; `PricingService::getEffectivePrice()`/`createPricingDetails()` → `getEffectivePriceForInterval()`/`createPricingDetailsForInterval()`; `ArticlePriceService::setPrice()` → `setIntervalPrice()`. **Exception (operator L17):** the `BillingFrequency` family stays, deprecated to 10.0 (see above). Full mapping and call-site work in [UPGRADE-9.0.md](UPGRADE-9.0.md).
- **⚠️ BREAKING — PHP 8.3 and Laravel 12 are no longer supported (AID-1778):** `composer.json` requires `php ^8.4` and `illuminate/* ^13.0`; the CI matrix runs PHP 8.4 × Laravel 13 only. Consumers on PHP 8.3 or Laravel 12 stay on the 8.x line, which receives security fixes only until its Laravel security EOL (stack policy tracked in AID-1793).

### Fixed

- **`GroupedPaymentValidationException::notPayableStatus` message text now matches the widened Legacy list (AID-1778):** it said «only SENT/OVERDUE/PENDING invoices are payable», stale since `register()` also accepts `PARTIALLY_PAID`; it now reads SENT/OVERDUE/PENDING/PARTIALLY_PAID.

### Notes

- **The AEAT sandbox measurement (spec §6, task T6) PASSED on 2026-10-26** against candidate `ba6c240`, through the consumer's production path (`forCreditEntry()` → `linkAdvanceInvoice()` → `InvoiceService::issue()` → `lara-verifactu` 1.5.0 `register(submitToAeat: true)`, sandbox): the advance F1 with the reverse-inclusive breakdown (82,64 + 17,36 on 100,00 € @ 21 %) and an F1 whose 21 % breakdown goes NEGATIVE (−32,64 / −6,86, total −39,50; also with a positive 10 % rate alongside, total 70,50) all came back **Correcto**. Limits: the sandbox validates format and agency rules, not fiscal correctness; the APPLIED exit was hand-built from a stored band. The agency also accepts an F1 with a negative total — whether to emit one or cap the deduction at the invoice total is the consumer's decision. Detail: spec §6.1.

## [8.3.0] - 2026-10-25

> **Ships migrations: yes (AID-962)** — `2026_10_24_000001_add_allocations_and_credit_movements` turns a received payment into an amount allocated to invoices in parts, with the unallocated rest kept as customer credit. Upgrade: `composer update aichadigital/larabill` + `php artisan larabill:install` (idempotent — publishes migration 053) + `php artisan migrate`. **Additive except the relaxation of the two `grouped_payment_invoice` UNIQUEs** (`(grouped_payment_id, invoice_id)` and `active_invoice_id` become plain indexes — the relaxation rejects no row and transforms no data): **no maintenance window.** Every DDL step is guarded by introspection, so an interrupted run repeats cleanly. **Backfill in the same migration:** 8.x `reverse()` kept the pivot rows and only set `active_invoice_id = NULL`; every pivot row with `active_invoice_id IS NULL` now becomes `status = REVERSED` (copying `reversed_at`/`reversed_by`/`reverse_reason` from its parent payment when the parent is REVERSED; any residual row under a POSTED parent — a state with no known writer — gets `reversed_at = COALESCE(updated_at, created_at, CURRENT_TIMESTAMP)` and `reverse_reason = 'backfill-8.3'`, so the anomaly stays visible), otherwise an already-reversed allocation would resurrect as ACTIVE and count as paid. **Deploy window:** between `migrate` and the code switch, a card reversal by 8.2 code leaves an ACTIVE row under a REVERSED payment (the invoice reads as still paid); after the switch run `php artisan larabill:backfill-allocation-status` (re-applies the same two idempotent UPDATEs and prints how many rows each fixed). Verification query: `SELECT COUNT(*) FROM grouped_payment_invoice WHERE status = 0 AND active_invoice_id IS NULL` must return 0. `down()` re-creates both UNIQUEs and **fails loud** when 8.3 rows (two live allocations of one invoice, or a re-allocated pair) violate them — the honest rollback of a relaxation is the previous version's backup, never a silent dedup. **`migrate:fresh` is never part of the path.**

### Added

- **`PaymentService` (`@api`, AID-962) — money received, its allocations, and their reversal:** `receive()` records a payment from one customer (amount, currency, `receivedAt`, `PaymentMethod`, reference, recorder) and allocates it to 1..N issued invoices of that customer in full or in part (`Allocation[]`); whatever is not allocated becomes ONE credit entry of the `creditKind` the caller passes (`SURPLUS` by default; `TOP_UP` is the caller's choice for a payment with no allocations). Idempotent: an explicit or derived key (payer, currency, amount, `receivedAt`, method, reference, credit kind, the allocation map) replays the existing payment only when the FULL immutable payload matches — otherwise `IdempotencyConflictException::forKey`; a key spent by a reversal → `keySpentByReversal`. `allocate()` funds a new allocation from one POSTED payment's credit, FIFO over its entries; `reverse()` voids a whole payment (its active allocations and credit entries, every touched invoice recomputed; refused with `InsufficientCreditException::entryHasActiveExits` while credit born from it is applied or refunded); `reverseAllocation()` voids ONE allocation and sends the money back where it came from (credit-funded → its APPLIED exits are reversed; directly funded → ONE `SURPLUS` entry of `applied_amount`, dated at the payment's `paid_at`). Payable invoice = issued (document axis), not proforma, collection status in {SENT, OVERDUE, PENDING, PARTIALLY_PAID}, `total_amount > 0`, same customer, same fiscal currency; an allocation never exceeds `amountOutstanding()` read under the invoice row lock. `process()` and `replayMatches()` are method-level `@internal` (shared with `register()`); `Services\Payments\Ledger`, `ReceiveRequest` and `ReplayPolicy` are `@internal`.
- **`CustomerCredit` (`@api`, AID-962) — the customer's credit balance per currency:** read face `CustomerCredit::for($billableUserId, $currency)` → `movements()`, `balance()` (Σ of the active movements; no stored accumulator), `outstanding()` (Σ `amountOutstanding()` of the customer's open invoices in that currency, rectificatives included with their sign) and `position()` (`balance() − outstanding()`); write face `apply()` (credit → one issued invoice, FIFO by the date the money arrived across all of the customer's payments, one allocation per payment spent) and `refund()` (records credit leaving as REFUNDED exits with method/reference — the package records the money that leaves, it does not move it). Debt is never a movement: it lives in `Invoice::amountOutstanding()`.
- **Models `PaymentAllocation` and `CreditMovement` (`@api`, AID-962):** `PaymentAllocation` is the `Pivot` over `grouped_payment_invoice` — now a first-class allocation row (`status` cast `AllocationStatus`, `applied_amount`, `applied_at`, reversal audit; `payment()`, `invoice()`, `creditMovements()` (every movement pointing at the allocation: its APPLIED exits and the SURPLUS entry born of its reversal), `isActive()`, scope `active()`). `CreditMovement` (`credit_movements`, UUID v7) is the append-only credit ledger: entries (SURPLUS, TOP_UP, amount > 0) and exits (APPLIED, REFUNDED, amount < 0, `consumes_movement_id` → the entry they consume); `remaining()`, `isEntry()`/`isExit()`/`isReversed()`, scopes `active()`/`entries()`, and `linkAdvanceInvoice()` — the single, atomic, once-only setter of `advance_invoice_id` (a second link → `CreditMovementAlreadyLinkedException`; on an exit → `InvalidCreditMovementException::notAnEntry`). Reversal is a state change, never an edit or a delete: allocations flip `status` to `REVERSED` (with `reversed_at`/`reversed_by`/`reverse_reason`), while credit movements — which have no `status` column — reverse through `reversed_at` only. `GroupedPayment` gains `method` (cast `PaymentMethod`), `recorded_by`, `allocations()`, `creditMovements()`, `unallocatedAmount()` and `availableCredit()`. `CreditMovementFactory` (`@internal`).
- **Enums (`@api`, AID-962):** `PaymentMethod` (`BankTransfer 0`, `Card 1`, `Cash 2`, `Other 3`), `AllocationStatus` (`ACTIVE 0`, `REVERSED 1`), `CreditMovementKind` (`SURPLUS 0`, `TOP_UP 1`, `APPLIED 2`, `REFUNDED 3`, with `isEntry()`/`isExit()`), and **`InvoiceStatus::PARTIALLY_PAID = 8`** (labels in `en`/`es`; included in `toArray()`). `PARTIALLY_PAID` is a pure function of the active allocations: it is never a birth status (`createInvoice()` rejects it like `CANCELLED`/`CONVERTED`) and it does not enter `canBeEdited()`. **Consumers that filter by status or `match` over `InvoiceStatus` must handle the ninth case.**
- **`ValueObjects\Allocation` (`@api`, `readonly`):** `invoiceId` + `amount`; rejects a non-positive amount (`InvalidAllocationException::nonPositive`) and any amount not exact to the cent (`::subCentAmount` — `FixedDecimalCast:2` would round on persist). The same scale rule applies to every input amount of `receive()`, `allocate()`, `apply()` and `refund()`.
- **Exceptions (`@api`, AID-962):** `AllocationExceedsPaymentException::forPayment`, `AllocationExceedsInvoiceException::forInvoice`, `InsufficientCreditException` (`forBalance`, `noCreditForCustomer`, `currencyAmbiguous`, `entryHasActiveExits`), `InvalidAllocationException` (`nonPositive`, `subCentAmount`), `CreditMovementAlreadyLinkedException::forMovement`, `InvalidCreditMovementException::notAnEntry`, `PaymentOutsideTransactionRequiredException::forMethod` (the transaction-level guard, see «Concurrency contract»). New named constructors on existing exceptions: `GroupedPaymentValidationException::notIssued`, `::notPayableAmount`, `::nonPositiveAmount`, `::subCentAmount`, `::creditKindNotAnEntry`, and `InvoiceNotAnnullableException::hasActiveAllocations`.
- **`Invoice` collection surface over first-class allocations (`@api`, AID-962):** `allocations()` (`HasMany<PaymentAllocation>` — every row of `grouped_payment_invoice`, active and reversed alike), `amountPaid()` (fresh SUM of the ACTIVE allocations' `applied_amount`, never the loaded relation), `amountOutstanding()` (`total_amount − amountPaid()`; negative on rectificatives by design) and `isPartiallyPaid()` (0 < paid < total, read from the allocations, not from `status`). `recomputeCollectionState()` (`@internal`) becomes the single in-package writer of collection-state TRANSITIONS of `status`/`paid_at` (the birth status and `SettlementService::annul()`'s `CANCELLED` are written elsewhere): it runs only on the instance re-read under lock, and is a no-op on an unissued invoice, on DRAFT/CANCELLED/CONVERTED/CONVERTING, and on an invoice with no allocation rows at all (a legacy PAID invoice stays PAID).
- **PDF collection block (ADR-011, AID-962):** the six templates (`fiscal`, `fiscal-minimal`, `fiscal-modern`, `exempt`, `reverse-charge`, `proforma`) render a «Collection» block **below** the totals, in its own `collection-section`, when the invoice has active allocations: credit applied, amount paid, amount due — from ONE read of the allocations (strings `larabill::pdf.collection.*`, new `resources/lang/{en,es}/pdf.php`). The fiscal totals and `FiscalContentValidator` are untouched. **A proforma carries the block unfed:** it is not payable, so in 8.3 its collection data is always `null`; no parameter opens on `Invoice::generatePDF()` until the consumer defines how to feed it (owner decision, spec §12.1).
- **`invoice_items.deducts_invoice_id` + `InvoiceItem::deductsInvoice()` (`@api`, DECISION 4):** nullable FK to `invoices` (`nullOnDelete`, indexed) — the line → advance-invoice reference, a column and not metadata JSON so «which lines deduct advance X?» is queryable. `InvoiceService::createInvoiceItem()` persists it on both paths when present in the item data.
- **`larabill:backfill-allocation-status` (`@api`, AID-962):** re-runs the migration's allocation-status backfill (shared `@api` `Support\AllocationStatusBackfill`, whose name and `run()` signature are permanent because published migration stubs call it) for the deploy window described in the header; idempotent, exit code 0, prints the two counts.
- **`grouped_payments.method` and `grouped_payments.recorded_by`:** `method` defaults to `1` (`PaymentMethod::Card`) — every existing row was born on the card path (AID-961), documented by the default with no backfill; `recorded_by` is a nullable UUID column without a hard FK, like `reversed_by`.

### Changed

- **`GroupedPaymentService::register()` delegates to `PaymentService::process()` with the Legacy replay policy:** same signature, return type, derived key and legacy replay comparison (payer, currency, amount, distinct invoice ids of the payment's direct allocations), resolved before delegating as in 8.2; it creates one full allocation per invoice with `method = Card` and no recorder. **It now rejects a `PARTIALLY_PAID` invoice with `notPayableStatus`** (the card path settles whole invoices; for the rest use `receive()`) — including one made `PARTIALLY_PAID` by a concurrent `receive()` between its eligibility check and its write: `process()` re-checks register()'s status list under the invoice lock, so the race never surfaces as `AllocationExceedsInvoiceException`. **It also rejects an invoice whose `total_amount` is not positive with `GroupedPaymentValidationException::notPayableAmount`** (checked before any `Allocation` is built) — 8.2 had no floor and registered a zero-amount payment that marked the invoice PAID; in the allocation model a zero allocation is invalid (`Allocation` is positive by invariant, and `receive()` applies the same rule), so this is a declared behaviour narrowing of a pre-8.3 `@api` method (STABILITY.md; measured against `clientes`, whose `PayableInvoicesTest` pinned the old behaviour).
- **`GroupedPaymentService::reverse()` delegates to `PaymentService::reverse()`:** same signature and return type, but (a) it throws `ModelNotFoundException` when the payment row does not exist (an unsaved instance) instead of silently using the passed instance; (b) it returns the payment with `allocations` and `creditMovements` loaded in addition to `invoices`; (c) **it refuses with `InsufficientCreditException::entryHasActiveExits`** when credit born from one of the payment's allocations (via `reverseAllocation()`) has since been applied or refunded — undo that first. (d) **because it delegates to `PaymentService::reverse()`, it now throws `PaymentOutsideTransactionRequiredException` when called inside a caller transaction above the configured base level** (`larabill.payments.base_transaction_level`, see the concurrency bullet below) — a behaviour narrowing of a pre-8.3 `@api` method, declared here for STABILITY.md; previously the same call inside a wrapper silently risked a stale REPEATABLE READ snapshot.
- **`SettlementService::annul()` runs in a transaction with `lockForUpdate()` and refuses an invoice with active allocations** (`InvoiceNotAnnullableException::hasActiveAllocations` — reverse the allocations first; the money goes back to credit). It evaluates its guards on, writes `CANCELLED` to, and **returns the locked instance — it no longer mutates the caller's instance.**
- **«An active pivot row» no longer means «fully paid».** With partial payments an invoice may hold several active allocations from several payments, or one active allocation that covers part of it; `active_invoice_id` is still written (= `invoice_id` while ACTIVE, `NULL` once reversed) but is no longer a uniqueness guarantee — the invariant «Σ active allocations ≤ total» is held by the invoice row lock. Read `Invoice::amountPaid()` / `amountOutstanding()` / `isPartiallyPaid()`.
- **`GroupedPayment::invoices()` and `Invoice::groupedPayments()` are one row per allocation:** both signatures are unchanged, but since the payment/invoice pair is no longer unique, an invoice re-allocated after a reversal appears twice, each with its pivot. `GroupedPayment::invoices()` adds the new columns to `withPivot`; `Invoice::groupedPayments()` still lists only the 8.x pivot columns (`applied_amount`, `previous_status`, `previous_paid_at`, `active_invoice_id`). The canonical 8.3 relations are `allocations()` on both models; the card path never produces duplicates.
- **Consumer release dependency — `clientes`:** `app/Services/InvoicePayment/PayableInvoices.php:66-70,98-111` filters by {SENT, PENDING, OVERDUE} and excludes every invoice with an active pivot row (`active_invoice_id`). Until the consumer adapts it, an invoice paid **in part** through the new API disappears from the payment screen without showing its outstanding — the safe side (never charged twice). Production behaviour is unchanged (nothing in `clientes` calls the new API, and `GroupedPaymentService::reverse()` has no production call site), but its **test suite** runs under `LazilyRefreshDatabase` and calls `GroupedPaymentService::reverse()` in three tests (`CapturedUnappliedTest` ×2, `PayableInvoicesTest` ×1), which now throw `PaymentOutsideTransactionRequiredException` until the consumer sets `larabill.payments.base_transaction_level` to `1` in its test bootstrap (a `config()` call or a `phpunit.xml` env entry, the consumer's choice). **That one-line consumer change must land BEFORE the consumer updates to 8.3.0.** The conformance gate against `clientes` `origin/main` (candidate `d07866a`: 7 failed / 4248 passed; the same five files pass 57/57 on 8.2.0) measured three more consumer-side adaptations, all caused by new surface: `StatusPresentationTest` needs a label for `InvoiceStatus::PARTIALLY_PAID` (its exhaustiveness guard), `ConcurrencyInventoryTest` and `InvoiceEditConcurrencyTest` derive the `invoice_items` columns from the live schema and need `deducts_invoice_id` in the `InvoiceEdit` projection and in the hidden-column value map, and `PayableInvoicesTest` pinned "register() has no floor on the amount", which the `notPayableAmount` rule above retires. None of the four changes runtime behaviour in `clientes`: two are test changes and two add an entry to a declarative map under `app/` (`StatusPresentation`, `ConcurrencyInventory`) that its exhaustiveness and inventory tests consume. **Consumer acceptance ritual on the merged candidate `5426577`** (CONSTITUTION §14): with the four adaptations on the never-merged evidence branch `conformance/aid-962-larabill-8.3.0-5426577` (`8948cc7`), the `clientes` suite runs 0 failed / 4339 passed and its conformance suite 153 passed on MySQL 8.4 and MariaDB 11.4; without them, exactly the seven reds above.
- **Concurrency contract of the new write methods (spec §13.10 rows 40–44):**
  - Every writing method opens its transaction with its locking read and makes no plain read before it: under REPEATABLE READ the first consistent read fixes the snapshot, so a plain read first would make every later sum stale. Lock order: `grouped_payments` rows by id, then `invoices` rows by id.
  - `receive()` and `allocate()` tolerate a caller transaction that has not read anything before. **A same-key race of `receive()` (or `register()`) inside such a wrapper surfaces as `IdempotencyConflictException::forKey` instead of a replay** (fail-safe: no duplicate money); `allocate()` takes no idempotency key, so the caveat does not apply to it.
  - `PaymentService::reverse()`, `reverseAllocation()`, `GroupedPaymentService::reverse()`, `CustomerCredit::apply()` and `CustomerCredit::refund()` **must NOT run inside any caller transaction** (with or without a prior read): they read the ids to lock before opening their own transaction, and inside a wrapper that read would pin the snapshot before the locks (for `apply()`/`refund()`, two wrapped runs could consume the same remainder twice). **Guarded:** the four `PaymentService::reverse()`, `reverseAllocation()`, `CustomerCredit::apply()` and `refund()` (and `GroupedPaymentService::reverse()`, which delegates) throw `PaymentOutsideTransactionRequiredException` (a `LogicException`) before reading anything when `DB::transactionLevel()` exceeds the new config key `larabill.payments.base_transaction_level` (default `0`). **Consumer test suites that use `RefreshDatabase` (every test wrapped in a transaction) set the key to `1`**, the level the harness itself opens — never higher. `receive()`/`allocate()` stay unguarded.
  - `CustomerCredit::apply()` takes the currency from the invoice's fiscal config; without one it infers it only when the customer holds a positive balance in exactly one currency — none → `InsufficientCreditException::noCreditForCustomer`, several → `::currencyAmbiguous`. A currency mismatch between credit and invoice surfaces as insufficient credit in the invoice's currency.
  - Under concurrent full payments of one invoice the losers get `notPayableStatus` (the winner already made it PAID), not `AllocationExceedsInvoiceException`, which only appears between partial payments. Under a same-key `register()` race a loser may receive `notPayableStatus` (or `alreadyActivelyPaid`) instead of the replay — the pre-existing 8.2 behaviour, now documented; exactly one payment is still created and no `forKey` is raised.
- **Mutation testing:** new `mutates()` scopes on the `PaymentService` and `CustomerCredit` suites; the whole-suite score is 70.90 % locally at the release candidate after the final-review fix wave (xdebug coverage driver; 71.19 % before it, 70.96 % when the scopes landed); the CI gate `--min=68` is unchanged.

### Deprecated

- **`Invoice::markAsPaidViaGroupedPayment()` and `Invoice::restoreStateViaGroupedPaymentReversal()`:** they keep working unchanged but are `@deprecated` in favour of the recomputation (removal in 9.0); no service in `src/` calls them any more. An arch test pins the single-writer rule by the written VALUES, not by the two method names: outside `Invoice` and the factories, nothing under `src/` may assign `InvoiceStatus::PAID`, `PARTIALLY_PAID` or `OVERDUE` to a status, and `paid_at` writes are pinned per file as an expected count (today: the `GroupedPayment` cast and the payment's own `paid_at` in `PaymentService::process()`), so a new write site anywhere goes red — and so does removing a legitimate one, which the failure shows as a changed count rather than a named line. Blind spots (the rule reads literal tokens): dynamic property names, `fill()`/`forceFill()`/`update()` with a variable array, statuses chosen through a ternary or variable, and dynamic calls to the two deprecated writers. Measured on an ephemeral copy: a direct assignment, an `update([...])`, a `forceFill([...])->save()` and a `DB::table('invoices')->update(['paid_at' => …])` all go red; the ternary form slips, as documented. A consumer calling them overwrites the derived collection state under its own responsibility.
- **Pivot columns `grouped_payment_invoice.previous_status`, `previous_paid_at` and `active_invoice_id`:** all three are still WRITTEN for every new allocation, for compatibility (the `previous_*` pair with the locked invoice's state just before the operation's recomputation; `active_invoice_id` = `invoice_id` while ACTIVE, `NULL` once reversed). `previous_*` are no longer read by the package; `active_invoice_id` is still read by `register()`'s `alreadyActivelyPaid` guard and by the 8.x consumer reader (`clientes`), but is no longer a uniqueness guarantee. Removal of all three in 9.0.

### Fixed

- **`reverse()` recomputes the collection state instead of restoring a snapshot** (STABILITY rule 5): `previous_status` was wrong as soon as two payments touched one invoice. After a reversal an invoice reads from the allocations that remain — an invoice another live payment still covers stays `PARTIALLY_PAID`, and one with none left becomes `SENT`, or `OVERDUE` when its `due_date` has passed. **A legacy `PENDING` invoice that is paid and then reversed returns to `SENT`/`OVERDUE`, not `PENDING`.**
- **Legacy reversed allocations no longer read as active:** the 8.x reversal left pivot rows with `active_invoice_id = NULL` and no status; the migration backfills them to `REVERSED` (see the header), so `amountPaid()` does not count them.

### Notes

- **Advance deduction on an F1 is NOT an ADR-014 credit line (DECISION 4, spec §7).** An ordinary F1 accepts a negative «advance deduction» line through `InvoiceService::createInvoice()`. On the **frozen path** (the line carries `total_amount`, `taxable_amount`, `total_tax_amount` and `taxes_applied` copied from the advance with the sign inverted) the deducted VAT is exactly the advance's — the path a consumer must use under `liva_strict`, because the advance's VAT accrued at the advance's rate (art. 75.Dos LIVA). On the recalculation path the VAT comes out at the article's **current** rate, which is ADR-014's rule for a credit line («the credit line is taxed at the emission of the credit») — a declared departure: ADR-014 neither contemplates nor forbids the deduction, and the package only guarantees that the frozen path exists and persists `deducts_invoice_id`. `VerifactuAdapter` maps the document as F1 (no `rectifies_invoice_id`) and `hasRealTax()` accepts a negative VAT. **Not verified: that the AEAT sandbox accepts an F1 whose per-rate breakdown goes negative** when the deduction exceeds that rate's new charges — a declared limit, to be measured by the consumer against the sandbox.

## [8.2.0] - 2026-10-18

> **Ships migrations: yes (AID-1527)** — `2026_10_18_000001_convert_money_columns_to_bigint` widens every money/quantity column to signed bigint and adds the AEAT domain CHECKs. **The rebuild is per table (COPY): stop workers and put the site in maintenance (the recurring-emission cron included), then `composer update aichadigital/larabill` + `php artisan larabill:install` (idempotent — publishes migration 052) + `php artisan migrate`.** Time scales with row count per table; recovery = re-run (resumable by introspection). The LOUD preflight aborts with per-column counts if any existing row exceeds the ±99,999,999,999,999-cent domain (standard schemas cannot hold one in the old int columns; the already-bigint payment pivot could — repair path in the message). **`migrate:fresh` is never part of the path.** Not a breaking major: additive surface + documented behavior fix (writes above the domain now fail loud instead of silently clipping — see the Fixed entries below).


- **`MoneyDomain` (`@api`) + `AichaMoneyCast` (`@api`) + `MoneyDomainOverflowException` (`@api`) — the AEAT numeric domain lands in the package (AID-1527):** the valid money domain is derived from the AEAT importe limit (12 integer digits + 2 decimals = ±99,999,999,999,999 cents), NOT from the column type; symmetric (rectificatives/credit lines carry negatives), zero is valid (AID-956). `AichaMoneyCast` composes over lara100's `FixedDecimalCast` (it is `final`), validates the NORMALIZED scale-2 storage cents on every Eloquent assignment, and disables object caching so a legacy over-domain row still reads and serializes (only writes are guarded). Applied to the fiscal-document AEAT columns; accumulators (`eu_sales_thresholds.*`), the aggregate (`grouped_payments.amount`) and `quantity` keep `FixedDecimalCast:2` — a per-document bound is not an aggregate bound. **Behavioral note (Fixed):** a write that previously silently clipped (non-strict engines) or died at the int ceiling (strict) now throws `MoneyDomainOverflowException` on assignment paths and the engine CHECK's `QueryException` on bypass paths (`where()->update()`, `upsert()`, raw SQL, pivots). No config escape.
- **⚠️ Ships migrations: `2026_10_18_000001_convert_money_columns_to_bigint` (AID-1527)** — every money/quantity column widens from signed `int` to `bigint` (18 columns / 9 tables; ceiling 21,474,836.47 € → the AEAT domain), via hand-written grouped `ALTER TABLE` per table (Laravel compiles per-column statements; the rebuild is per table and time scales with rows — maintenance ritual as in UPGRADE-8.0). Named CHECK constraints (`larabill_money_domain_*`, ±99,999,999,999,999) land on the 15 widened fiscal-document columns PLUS the already-bigint pivot `grouped_payment_invoice.applied_amount` (CHECK-only: the pivot insert path bypasses every cast). The migration is resumable at postcondition level (per-column/per-CHECK introspection — re-running `migrate` is idempotent), runs a LOUD preflight (read-only per-column counts of over-domain rows, aborting with counts + repair path — `applied_amount` explicitly covered), and `down()` throws loud (no silent rollback). **SQLite: deliberate no-op** (INTEGER is already 64-bit; the application enforcer is the only guard there — bulk/SQL writes on SQLite remain outside the guarantee).
- **Exact money arithmetic at the widened magnitudes (AID-1527 §3-bis):** `VatCalculationStrategy`, `SettlementService::differenceItems()` and `SettlementArithmetic` no longer compute tax through float `round()` or overflow-prone `intdiv` — exact `BigDecimal` arithmetic with signed half-away-from-zero (lara100 `RoundingMode::HalfUp`), the public float contract preserved, and non-finite / beyond-float-exact inputs rejected loud instead of silently wrapping to zero. The old float path was exact only below the old int ceiling; the widened range would have exposed off-by-one-cent and silent-wrap defects.

## [8.1.0] - 2026-10-17

> **Ships migrations: no** — additive surface (two `@api` predicates, one `@api` exception, factory states/defaults) plus the fiscal-snapshot unification already on main. Upgrade: `composer update aichadigital/larabill`, nothing else. One behavior change to note: PDF generation of an unissued fiscal document now fails closed with a typed exception instead of dying inside the Blade.

- **`Invoice::isIssued()` / `isUnissued()` (`@api`, AID-1687):** document-axis predicates over `invoice_document_status` (ADR-016 §5.2) — the two axes diverge by design (`issue()` leaves the collection status at `DRAFT`, so a numbered invoice is still `isDraft()` until the consumer stamps it). `isDraft()` is NOT renamed; its docblock now names its axis and the divergence, and tests pin the divergence (issued + billing `DRAFT` is still `isDraft()`) and the proforma caveat (absent axis is never issued).
- **`InvoiceNotIssuedException` (`@api`, AID-1686) and a fail-closed PDF guard:** `DomPDFService::generatePDF()` rejects BEFORE rendering with the typed exception whenever the serie is fiscal and the document is not issued — since 8.0 an unissued fiscal draft carries NULL on all five issuance fields (§8.2 C4) and every fiscal template read `invoice_date->format()` unguarded (fatal inside the Blade; found from the clientes consumer AID-1670, MR !347). **Behavioral note:** a call that previously died with `format() on null` now throws the typed exception from `DomPDFService` and surfaces as `success: false` + the message through the `PDFService` frontier (AID-508 translator). Proformas are excluded by the serie (§8.2 C2/C3). A draft-preview template remains a separate, unrequested product decision.
- **`InvoiceFactory`: deterministic `status` default + the three document-axis states (AID-1688):** the definition no longer rolls `status` across DRAFT/SENT/PAID/OVERDUE on an ISSUED row (AID-581 class — the factory deciding for the test); the default is deterministically `SENT`. New states (`@internal` factory surface): `unissuedDraft()` (§7.1 phase 1), `prepared(Invoice $proforma)` (conversion-born, §5.2) and `cancelledBeforeIssue()` (CANCELLED axis + instant, actor NULL per S4-r). The package test creates each state through `create()`, so the §8.2 `saving` enforcer runs on every shape.
- **ONE fiscal-context snapshot generator (AID-1649 root cause, gate by clientes):** `Invoice::generateFiscalContextSnapshot()` (`@internal public`) is the single generator — the creating hook, the service's row builder and `issue()`'s regeneration all call it, and it now carries the unified key set (`tax_rules_applied` moved in; `currency` from the config; `is_intra_community`, `issuer_is_oss`, `customer_is_vat_reg`, `company_fiscal_config_id`, `user_tax_profile_id` present on EVERY issued document). **Behavioral note:** the service-path generator's narrower key set is gone — `InvoiceService::generateFiscalSnapshot()`/`aggregateTaxRules()` were absorbed (no public contract). An issued document's snapshot key set no longer depends on its birth path.
- **`issue()` regenerates ALL THREE fiscal-context snapshots (AID-1649, gate round 3):** `issuer_snapshot` and `customer_snapshot` regenerate alongside `fiscal_snapshot` from the row's referenced config/profile (`withTrashed()` — soft-deleted rows are retained fiscal history), read at the issuance instant. The birth-era snapshots died at issuance: a stale issuer/customer context next to a fresh fiscal snapshot would contradict the row. The generators `Invoice::generateIssuerSnapshot()` / `generateBillableUserSnapshot()` are now `@internal public` (named writers).
- **Issuance provenance is counter-checked (gate round 3):** a DRAFT/PREPARED → ISSUED transition through any public write must claim a series_number the series control has actually allocated — a forged coherent ISSUED shape claiming an unallocated number throws. Bulk/external SQL remains outside the guarantee; the R4 gap report is the detective control.
- **`issue()` regenerates the fiscal snapshot from the issuance instant (AID-1649):** the birth snapshot froze the DRAFT's context (null number, draft fiscal year/date); the ISSUED row now owns a snapshot consistent with itself — regenerated with the same generator the birth used, from the same instant that governs the correlative. `fiscal_snapshot` joins the issuance write set.
- **The five number/issuance `@property` annotations are nullable (AID-1650):** `fiscal_number`, `series_number`, `fiscal_year`, `invoice_date` and `issued_at` read `string|null` / `int|null` / `Carbon|null` — they are NULL on DRAFT/PREPARED/CANCELLED fiscal rows (§8.2 C4). **Behavioral note for static analysis consumers:** nullsafe access on these properties is now correctly required.
- **`Invoice::withIssuanceAuthorization()` (`@internal`, implementation-gate round 2):** the DRAFT/PREPARED → ISSUED transition through the public Eloquent API now requires the named writer's authorization — `issue()` is the only caller. A hand-built coherent ISSUED shape (forged number, counter never advanced) throws instead of persisting. **Behavioral note:** writes bypassing model events (bulk/query-builder/external SQL) remain outside the guarantee, as documented in ADR-016 §6.5.
## [8.0.0] - 2026-10-13

> **Ships migrations: yes (ADR-016 PR-1, AID-1627)** — upgrade with the documented ritual in `UPGRADE-8.0.md`: stop workers and put the site in maintenance (the recurring-emission cron included), then `composer update aichadigital/larabill` + `php artisan larabill:install` (idempotent, publishes the THREE new migrations 049-051) + `php artisan migrate`. The preflight is read-only and fails loud before any DDL; the backfill is idempotent by construction and only ADDS column values (no row is rejected, no data is removed). **`migrate:fresh` is never part of the path.** **⚠️ 8.0.0 is a BREAKING major:** PR-2 (below) rewires the numbering lifecycle — read `UPGRADE-8.0.md` before upgrading, and re-run `larabill:install` + `migrate` as documented there; PR-2 itself ships NO new migrations.

### Added (PR-2 — the ADR-016 lifecycle, breaking)

- **`InvoiceService::issue(Invoice $invoice): Invoice` (`@api`)** — the new issuance operation (§6): locks proforma-first (§6.3), returns an already-`ISSUED` document unchanged (idempotency BEFORE eligibility, round 3 S3), validates fiscal coherence, re-runs `FiscalChangeDetector` on conversion-born documents, captures ONE issuance instant through the new ambient-transaction numbering path, stamps the five number/issuance fields from that instant (`fiscal_year` is the CONFIGURED fiscal year via `RegionalContext`, round 1 V4 — never the calendar year) and the config-derived submission stamp (`NOT_REQUIRED`, the PR-1 finding; the audited decision operation ships with R2), leaves the collection axis at `DRAFT` (§5.2) and moves a conversion-born proforma `CONVERTING → CONVERTED`. Whole-unit deadlock retry owned at the OUTERMOST boundary only (round 2 B2). Domain-invalid states fail typed: **`InvoiceNotIssuableException` (`@api`)**.
- **`InvoiceService::cancelPreparedInvoice(Invoice $invoice, string $actor): Invoice` (`@api`)** — the audited release (§10): conversion-born `PREPARED` only; the document goes `CANCELLED` retaining `proforma_id`, `document_cancelled_at/by` stamped with the actor, and the proforma returns to `DRAFT` — `is_immutable` reverted, the conversion mirror cleared, re-conversion possible. Refusals typed: **`InvoiceNotCancellableException` (`@api`)**.
- **`InvoiceService::convertAndIssue(Invoice $proforma, array $options = []): ProformaConversionResult` (`@api`)** — the §3.3 compatibility vehicle: two sequential transactions (conversion commits first, issuance second), resumable idempotently on every outcome — never a second invoice. **`ProformaConversionResult` (`@api` DTO, `src/DTO/`)** carries the document plus the `warnings` channel (the old `on_changes: warn` array), replacing the dead `Invoice|array` union.
- **`InvoiceNumberingService::generateNumber()` gained an optional trailing issuance-instant parameter** (`?Carbon $issuedAt`, additive) and **`generateNumberInTransaction()` (`@internal`)** — the transaction-less path that assumes the AMBIENT transaction (round 1 S1) and refuses to run outside one. The instant governs the counter lookup/creation, the STORED fiscal-year range INCLUDING first use (round 3 B1-residual: the measured `:247` hole) and the `{{TIMESTAMP}}` placeholder (round 2 B1).
- **`Invoice::scopeStalledPreparations()` and the `larabill:stalled-preparations` command (`@api`)** (§11.3): the stalled `CONVERTING`+`PREPARED` aggregates of `convertAndIssue()` are queryable and reportable (table + `--json`), read-only.
- **`SettlementService::settleUnconsumed()` gained an optional trailing `?string $settlementOperationKey`** (additive, §7.3): keyed routes now carry the adoption-resume promise — an existing document born from the same claim is adopted verbatim and a durable unnumbered DRAFT is resumed by `issue()` instead of minting a second artifact. `rectify()` gains the same branch. Unkeyed routes carry NO resume promise (round 2 B3, documented).
- **Service-signature contract snapshots** (§12, V5): `InvoiceService` and `InvoiceNumberingService` join the golden-master machinery (`bin/sync-contract-snapshots` regenerates them with the same CHANGELOG gate).

### Changed (PR-2 — the ADR-016 lifecycle, breaking)

- **⚠️ BREAKING — `createInvoice()` is now two-phase for FISCAL types (§7):** phase 1 commits a durable **UNNUMBERED DRAFT** (no correlative, the five number/issuance fields `NULL`, document axis `DRAFT`, submission axis `NULL` — the PR-1 transitional stamping is DEAD); phase 2 is `issue()` as a second transaction. The serie-type branch runs FIRST (round 11 V16): **the PROFORMA path keeps the v6 behavior verbatim** — numbered at birth on its own serie, document axis `NULL`, no issuance (§3.1). Result compatibility: the normal path still returns an `ISSUED`, numbered, immutable-as-before document; failure modes change (a phase-2 failure leaves a durable unnumbered DRAFT — resumable by `issue()` or cancellable; the recurring path stays deliberately all-or-nothing, round 1 V2). **The durability scoping per route is documented in `UPGRADE-8.0.md`.**
- **⚠️ BREAKING — `status` input re-scoped (§7.2, rounds 9/10 V14/V15):** `PENDING`, `CONVERTED`, `CANCELLED` and `CONVERTING` as caller inputs are rejected with `InvalidInvoiceStatusException` — on the NORMALIZED state, both string and integer forms (lifecycle outcomes are never birth states). `status: draft` explicitly requested skips phase 2 (returns the unnumbered DRAFT — the AID-1628 seam); collection statuses (`SENT`/`PAID`/`OVERDUE`) are stamped POST-issuance.
- **⚠️ BREAKING — `convertProformaToInvoice()` returns a TYPED result and NO LONGER issues (§9, the breaking change of this major):** the `Invoice|array` union died — the method returns **`ProformaConversionResult`** (`$result->invoice`, `$result->warnings`); the created document is **`PREPARED`** — verbatim contractual clone retained (AID-555/556/559/576/929), `prefix` stamped, **NO correlative consumed**, five fields `NULL`, submission `NULL`. The proforma freezes at conversion with the NEW case **`InvoiceStatus::CONVERTING`** (value 7, plus its `converting` translation keys) + `is_immutable` + the mirror written at conversion; the `CONVERTED` stamp moves to `issue()`. `verify_fiscally` on the conversion now defers to the issuance (verification requires the correlative) — it runs in `convertAndIssue()`; the plain `PREPARED` return does not verify.
- **⚠️ BREAKING — fiscal immutability hardening (§6.5, closing D8 and the §1.1.2 deletion hole):** a fiscally protected row (persisted `is_immutable` OR persisted document status `ISSUED`) rejects fiscal-content mutation through the attribute-assignment + `save()` bypass (new `updating` guard reading PERSISTED state); its LINES are closed to creation/update/deletion through any public operation (new `InvoiceItem` `saving`/`deleting` guards, v7 §7.2); and `Invoice` rows whose document status is `ISSUED` or `PREPARED` can never be `delete()`d (new `deleting` guard — `DRAFT`/`CANCELLED` stay deletable). The grouped-payment collection path is preserved explicitly (collection state is not fiscal content); bulk/query-builder and external SQL remain documented outside the guarantee (v7 §10 limit, verbatim). **Corollary:** `regenerateEncryptedSnapshots()` on an `ISSUED` row now throws.
- **`convertAndIssue()` issuance failure leaves `CONVERTING` + `PREPARED` — legal and resumable** (§11): retry `issue()`/`convertAndIssue()` or cancel; `Invoice::stalledPreparations()` + the artisan report make abandoned aggregates visible.
- **`Invoice::update()` on immutable rows now accepts conversion-field-ONLY updates without the mirror keys** (the exception condition requires any-of-the-conversion-fields instead of a non-null mirror value) — needed by `issue()`'s `CONVERTING → CONVERTED` stamp and `cancelPreparedInvoice()`'s mirror clearing on an immutable proforma.

### Deprecated

- **`InvoiceStatus::PENDING` for new rows** (§5.2): its meaning ("converted → issued in one step") dies with the collapse it encoded; the case stays in the enum for backward-compatible reads, and it is now a REJECTED birth input on top.
- **The `warnings` array channel of conversion** (§9): the `Invoice|array{invoice, warnings}` union is gone — read `$result->warnings` on the typed `ProformaConversionResult`.

### Added (PR-1 — schema foundations)

- **The invoice document axis (ADR-016 §5.1, PR-1 of the numbering lifecycle):** new enum `InvoiceDocumentStatus` (`DRAFT`/`PREPARED`/`ISSUED`/`CANCELLED`) and a NULLABLE `invoice_document_status` column on `invoices` — the axis exists only for fiscal rows; proforma rows stay NULL on it (round 1, V1). Ships together with the fiscal submission axis: enum `FiscalSubmissionStatus` (`NOT_REQUIRED`/`PENDING`/`REGISTERED`/`ACTION_REQUIRED`/`CONTENT_REJECTED`/`LEGACY_UNKNOWN`, §5.3) and its NULLABLE column.
- **The §8.2 document-axis coherence clause set, enforced TWICE (ADR-016 §8.2):** a named MySQL CHECK (`larabill_invoice_document_axis_coherence`, added by migration 051 over already-backfilled data — SQLite cannot ALTER-add a CHECK) plus an application enforcer (`Invoice` saving guard) evaluating the same NULL-safe clause set on EVERY engine — the enforcer is the only SQLite enforcement. **Behavioral note:** a malformed shape — a fiscal row without a document status, a proforma carrying lifecycle metadata, an actor without a cancellation instant, a cancellation instant on a non-CANCELLED row, mixed nullity of the five number/issuance fields on any document status, or any out-of-domain `serie`/document/submission value — **now throws `InvoiceDocumentCoherenceException` on save** (and is rejected by the database on MySQL). Bulk/query-builder and external SQL writes remain outside the guarantee (§6.5 / v7 §10 limit).
- **`document_cancelled_at` / `document_cancelled_by`** on `invoices` (§8.1): the minimal audit trail for document-axis cancellations. Written by PR-2's transitions; PR-1 only ships the columns.

### Changed (PR-1 — schema foundations)

- **The five number/issuance fields are now NULLABLE and `issued_at` lost its `DEFAULT CURRENT_TIMESTAMP`** (ADR-016 §8.1): `fiscal_number`, `series_number`, `fiscal_year`, `invoice_date` and `issued_at` exist only on ISSUED rows (PR-2 stamps them in `issue()`). **Behavioral note for PR-1 (superseded by PR-2):** the PR-1 transitional stamping — every new numbered birth stamped `invoice_document_status = ISSUED` + `fiscal_submission_status = NOT_REQUIRED` — is DEAD as of PR-2: fiscal births are unnumbered DRAFTs and the correlative moves to `issue()`. **A consumer writing a fiscal row through `Invoice::create` by hand must stamp the document axis coherently** — an unnumbered fiscal row reads `invoice_document_status = DRAFT` with the five fields NULL; the enforcer still rejects incoherent shapes.
- **Backfill classification (§8.3):** every legacy numbered fiscal row → `invoice_document_status = ISSUED` + `fiscal_submission_status = LEGACY_UNKNOWN`; legacy `status = PENDING` fiscal rows additionally remap their collection status to `DRAFT` (round 2, B5 — PENDING encoded the collapsed conversion/issuance lifecycle that dies with 8.0; the case stays in the enum for backward-compatible reads); proforma rows are untouched; legacy `status = CANCELLED` keeps the collection status while the document axis records the historical truth (the number WAS consumed) as ISSUED — with no cancellation metadata written.

### Upgrade

- **Read `UPGRADE-8.0.md` before migrating.** The preflight (migration 049) reports the operator-visible populations — numbered fiscal rows with legacy status CANCELLED / DRAFT / PENDING — and fails loud if any unnumbered fiscal row or out-of-domain `serie` exists (nothing the backfill can heal). The chain is resumable: every DDL operation is introspection-guarded and the backfill re-classifies from observable state.

## [7.1.0] - 2026-10-12

> **Ships migrations: yes** — upgrade with the standard ritual: `composer update aichadigital/larabill` + `php artisan larabill:install` (idempotent, publishes only the ONE new migration 048) + `php artisan migrate`. **`migrate:fresh` is never part of the path.** The migration is provably data-safe DDL (AID-398): it only relaxes a constraint — no row is rejected, no data is transformed, no backfill or preflight applies.

### Changed

- **Contract snapshots normalise `self`/`parent`/`static` return types (AID-1616).** **Old:** the golden-master serializer recorded `ReflectionNamedType::getName()` verbatim, and PHP ≥ 8.5 resolves `self` to the declaring class name while PHP ≤ 8.4 returns the bare keyword — the same code produced different snapshots per PHP runtime (a local PHP 8.5 checkout went red with ZERO surface change; CI 8.3/8.4 stayed green). **New:** `ModelContractSerializer::typeToString()` resolves the keywords to the declaring class name in every version, so the snapshot pins the declaration, not the runtime that serialises it. Regenerated snapshots differ ONLY in `self`/`?self` → the resolved FQCN on `CompanyFiscalConfig`, `EuSalesThreshold`, `Invoice`, `UserTaxProfile` — no surface change, tests/ is export-ignored, no consumer impact.
- **The instance identifier is a label, not an identity (AID-1611).** **Old:** `article_service_status` enforced `customer_article_instance_unique` on `(customer_id, article_id, instance_identifier)` across the agreement's WHOLE lifetime — and since `CLOSED` is terminal (ADR-015 §3.1), a closed agreement permanently blocked re-contracting the same resource: a re-hire, a rescue after the low, the plan change A → B → A (`PlanChangeService::createSuccessor()` re-contracts the same instance name) and the WHMCS import (which must bring several same-named services, even live at once). **New:** the UNIQUE constraint is DROPPED (migration 048) and a PLAIN composite index (`customer_article_instance_index`, same columns) keeps the lookups fast. A contract's identity is its row id — and, for imported agreements, the UNIQUE `origin_key` (migration 047), the importer's real idempotency key. **Behaviour note:** a consumer that relied on the duplicate `QueryException` as a duplicate detector stops seeing it — enforcing "one live contract per resource" is the vertical's/consumer's rule, not the package's (operator decision 2026-10-11, option A). No config default is touched; `origin_key`, the terminal `CLOSED` state and the plain `instance_identifier` index are untouched.

## [7.0.0] - 2026-10-11

> ⚠️ **BREAKING RELEASE — read [UPGRADE-7.0.md](UPGRADE-7.0.md) before upgrading.** This major reshapes the agreement model (ADR-015): cadence becomes a unit + quantity model, service states become a five-state lifecycle with a table-backed cause vocabulary, agreements gain modality/renewal/accounting attributes, and the package gains a guarantee refund window, a configurable plan-change policy and import-support columns. Your 6.x application code keeps working through the deprecated shim layer documented below and in UPGRADE-7.0.md — the shims are removed in **8.0**.

**Ships migrations: yes** — upgrade with the standard ritual: `composer update aichadigital/larabill` + `php artisan larabill:install` (idempotent, publishes only the eight new migrations 040–047) + `php artisan migrate`. **`migrate:fresh` is never part of the path.** The data migrations are preflighted and **loud-abort** — leaving every table byte-identical — when they find data they refuse to interpret (weekly/biweekly cadences, `CANCELLED` rows without `cancellation_type`, any raw value outside the legacy domains); remediate as each error text instructs and re-run `php artisan migrate`. **Qualified STABILITY §3 exception:** the `BillingFrequency` cases `WEEKLY` and `BIWEEKLY` are the ONE narrowing inside the 7.0 shim layer — their shim inputs emit `E_USER_DEPRECATED` and throw `LegacyCadenceUnsupportedException` instead of forwarding (zero instances in the migration corpus, AID-895 survey 2026-08-12; the cadence domain is months 1–12 / years 1–10 by design; the migration preflight loud-aborts any weekly/biweekly row, so no 7.0 installation can hold such data). **No other shim narrows.** The data mappings the migrations perform (cadence table, status program with the deferred-closure branch and the cause-NULL stance, renewal backfill) and the deferred-closure race note are documented row by row in **UPGRADE-7.0.md**.

### Breaking Changes

- **Cadence is a model, not an enum (AID-952).** **Old:** a closed int column `billing_frequency` (`BillingFrequency`, raw values 0–9 including `WEEKLY`/`BIWEEKLY`) on both `article_prices` and `article_service_status`. **New:** `billing_unit` (`varchar(8)` — `month` | `year`, nullable) + `billing_quantity` (`unsigned tinyint` — 1–12 for months, 1–10 for years, nullable); a NULL cadence IS a one-time cadence (real, persisted, queryable data — the old `ONE_TIME = 0` rows). `BillingFrequency` is deprecated → `BillingInterval` (value object, overflow semantics pinned to the old `addToDate()` math so schedules do not shift). The `article_prices` unique index is re-keyed from `(article_id, billing_frequency, valid_from)` to `(article_id, billing_unit, billing_quantity, valid_from)`; the ADR-012 no-overlap guarantee stays application-level (`ArticlePrice::scopeOverlapping()` re-keyed + the locked write path, now `ArticlePriceService::setIntervalPrice()`).
- **Lifecycle with causes (AID-949).** **Old:** `status` as `char(1)` int (`ServiceStatus` 0–4) plus `cancellation_type` (0–2) driven by two `cancel()` implementations with two different notice-metadata routes. **New:** `status` widens to `varchar(16)` string-backed — `pending` | `active` | `suspended` | `guarantee` | `closed` (`ServiceStatus` deprecated → `AgreementStatus`); `cancellation_type` is **DROPPED** and subsumed by the `agreement_causes` vocabulary (table-backed, `closed`/`suspended` scopes, seeds incl. the shim cause `legacy_cancellation`; cause is OPTIONAL on closed agreements) and the ONE close/suspend API — `ArticleServiceStatus::close(?AgreementCause $cause = null, ?string $note = null, ?Carbon $effectiveAt = null)` / `::suspend(AgreementCause $cause, ?string $note = null)` / `::cancelScheduledClose(?string $note = null)` — dispatching `ServiceClosed` / `ServiceSuspended` (and `ServiceReinstated` on the `suspended → active` reinstatement edge, in addition to the pre-existing `ServiceActivated`). Deferred 6.x cancellations are carried over: a row still `ACTIVE` with a future `cancellation_effective_at` stays `active` with `close_scheduled_at` = the stored date (the scheduler materialises it there, cause NULL, and the emission gate never bills a period reaching beyond it); a date today or past closes now. Expiry closes with cause `fulfilment` — the retired `EXPIRED` state is gone. **Causes land NULL wherever legacy data cannot establish them** (only `EXPIRED` → `fulfilment` maps a cause; the package never invents one). `cancellation_requested_at` / `cancellation_effective_at` / `refund_unused` keep their columns until the AID-971 close-path rewrite.
- **Modality, renewal and the accounting axis (AID-953).** New columns on `article_service_status`: `modality` (`recurring` | `one_time` | `non_billable`, backfilled from the cadence — NULL cadence → `one_time`, else `recurring`; `non_billable` is never derived from legacy data), `renewal` (`auto` | `closed_term`, backfilled from `expires_at`: NULL → `auto`, non-null → `closed_term` — a dated agreement must not silently become auto-renewing) and `account_status` (`up_to_date` | `overdue`, default `up_to_date` — the accounting axis, independent of the service state). Engine semantics: only `active` agreements with a non-null `next_billing_date` bill; `non_billable` never emits; `one_time` emits exactly once at contracting; no period is ever emitted across a scheduled close or a closed term's end.
- **Guarantee (AID-953) — additive, part of the model:** `articles.guarantee_days` (product capability — **no backfill**: every existing product keeps NULL = no window until you decide otherwise), `article_service_status.guarantee_days` (the snapshot frozen at contracting — no backfill, and later product changes never move an existing window), the `article_guarantee_operations` registry (`pending_slot` nullable-sentinel UNIQUE makes two concurrent pendings for one agreement impossible) and `invoices.settlement_operation_key` (UNIQUE — the serialisation point that makes two fiscal corrections for one claim impossible). Registry only: larabill records; the consumer decides client policy.
- **Import support (AID-895 side) — additive:** `invoices.is_historical` (`bool`, default `false`) on every imported document, and `article_service_status.origin_key` (`varchar(64)`, nullable, UNIQUE — format `whmcs:<source_table>:<source_id>`) so a re-import UPDATES the matched row instead of duplicating. The existing nullable unindexed `external_reference` is untouched and is NOT an idempotency key.
- **Plan change (AID-953) — one new config key:** `larabill.agreements.plan_change.policy` = `restart` (default) | `align_end` (`align_end` requires a closed-term predecessor; only `active` agreements without a scheduled close are eligible). The effective default lives at the READ POINT (`PlanChangeService::resolvePolicy()`), so a consumer whose published config predates this key still gets `restart`; any other value throws `PlanChangeNotAllowedException` loud. No other config default is touched.

### Deprecated

- **The ADR-015 shim layer — every retired public symbol ships through 7.0 as a `@deprecated` compatibility surface with its named replacement, delegating to the new model; removed in 8.0 (one full major, STABILITY.md §3).** Each delegating public path emits `E_USER_DEPRECATED` naming its replacement. **Old:** `ServiceStatus` (0–4), `BillingFrequency` (incl. `ONE_TIME`), `CancellationType`, `ArticleServiceStatus::cancel()`, `ServiceLifecycleService::cancel()` / `calculateCancellationEffectiveDate()` / `processPendingCancellations()` / `calculateNextBillingDate()` / `shouldBeBilled()`, `Article::isRecurring()` / `scopeRecurring()` / `getPriceFor()` / `getEffectivePriceFor()` / `getBillingDaysInAdvanceFor()`, `ArticlePriceService::setPrice()`, `PricingService::getEffectivePrice()` / `createPricingDetails()`, `ArticleOverride::getDiscountAmount()` / `getDiscountPercentage()`. **New:** the replacements named in the shim → replacement contract table of **UPGRADE-7.0.md** (verbatim, the binding mapping) — `AgreementStatus`, `BillingInterval`, the cause vocabulary + close/suspend API, `setIntervalPrice()`, `getEffectivePriceForInterval()` / `createPricingDetailsForInterval()` / `getPriceForInterval()` / `getBillingDaysInAdvanceForInterval()`, modality-based derivation. The `cancel()` shims forward with the seeded `legacy_cancellation` cause, preserve the original type in the closure metadata, keep their OWN legacy notice computation (the two metadata routes are deliberately not abstracted) and keep dispatching the legacy `@api` `ServiceCancelled` event (including on deferred materialisation) so existing listeners keep working. **The one narrowing:** `WEEKLY`/`BIWEEKLY` shim inputs throw `LegacyCadenceUnsupportedException` (extends `InvalidBillingIntervalException`, so existing catch-sites keep working) — the qualified STABILITY §3 exception, and the only case where the deprecated surface narrows instead of forwarding. Shims are a compatibility surface, NOT a second engine: internal code and the WHMCS import use the new model only.

### Added

- **`SettlementService` (`@api`) issues the corrective artifacts of ADR-014 (AID-971) — the package now KNOWS how to express each artifact, and still has no opinion on which one applies.** The artifact is discriminated by `rectifies_invoice_id`, never by the sign of the amounts (ADR-014 §3). All three issue through the canonical `InvoiceService::createInvoice()` path and are born sealed (`SENT` + immutable) with the three encrypted snapshots.

  - **`rectify(Invoice $original, ?int $amount = null)`** issues a linked rectificative ("por diferencias", AEAT `R1` + `ClaveTipoRectificativaType I` via `VerifactuAdapter`) in its own RECT series correlative. `null` rectifies the FULL original (lines cloned verbatim, sign-flipped, one line per rate); an explicit strictly-negative base-100 amount issues a single difference line. The rectificative reaches the original's FROZEN fiscal context: rates come from the original lines' immutable `taxes_applied` snapshot (never the live catalogue — AID-956 doctrine) and the RECIPIENT is the original's frozen `customer_snapshot` reused verbatim (a profile changed since emission does not alter who the R1 corrects; the issuer side is resolved live). A multi-rate original refuses an explicit amount rather than inventing a rate distribution (AID-589 doctrine), `is_roi_taxed` propagates from the original, and annulled originals are refused (annulment and rectification are mutually exclusive).
  - **`annul(Invoice $original)`** annuls an invoice that should never have existed: the ONLY state change is `status → CANCELLED` (written through `save()` with the `markAsPaidViaGroupedPayment()` precedent — lifecycle state is not fiscal content). No document is created and larabill never registers to the AEAT: the `RegistroAnulacion` transport belongs to lara-verifactu (`RegistryManager::createCancellation`, one per invoice — AID-726) and the annulment reason belongs to the consumer's registration call. Refuses drafts, proformas, already-annulled invoices and invoices carrying rectificatives.
  - **`settleUnconsumed(Invoice $original, int $amount, array $items = [], bool $isRoiTaxed = false, ?int $creditArticleId = null)`** liquidates unconsumed value into a NEW ordinary invoice (`F1` — `rectifies_invoice_id` stays `NULL`; a credit line does not make it a rectificative). The credit line (always first, negative) is taxed with the CURRENT fiscal context of its own invoice — the live rate at emission, never the frozen one — and the provenance of what it settles travels in the LINE's metadata (`settles_invoice_id`, `settles_fiscal_number`), since a new invoice carries no FK. Additional `$items` append after the credit line (the cambio-de-plan case). The credit line's article is explicit (`$creditArticleId`, validated against the original's lines) whenever the original's articles resolve to more than one distinct current tax group; single-group originals keep the first-item default.
- **`SettlementArithmetic::unconsumedBase(InvoiceItem $line, DateTimeInterface $consumedUntil)` (`@api`)** — the proportional unconsumed-time base of an EMITTED line, the ONLY arithmetic larabill offers (ADR-014 eje 2). Pure calculator (no I/O; the services never call it): the base is the line's billed `taxable_amount` (ADR-013 — what was really billed, never the contract price or the catalogue), day counting is inclusive on both ends (`$consumedUntil` is the LAST consumed day), and the result rounds HALF-UP on the exact half with pure integer math (`intdiv(2·base·unconsumedDays + totalDays, 2·totalDays)`) so the base-100 invariant holds without float drift. Refuses missing/inverted service periods and negative (credit) lines; a zero base distributes nothing. The four amount sources of ADR-014 §3 all land on the same entry points: full (`null`), proportional (derived with this calculator), consumer-arbitrary (any explicit amount — flows through with no derivation) and art. 80.Cuatro LIVA (the consumer's amount under its own legal responsibility).
- **`InvoiceService::createInvoice()` gained additive inputs** (`@api` shape extended, non-breaking): the `'rectificative'` type (selects the `RECTIFICATIVE` fiscal type), `rectifies_invoice_id` (the ADR-014 artifact link), and the frozen-recipient pair `customer_snapshot` + `user_tax_profile_id` — when the snapshot is supplied the current profile is deliberately NOT resolved (`findOrFail` on the referenced profile, no silent fallback) and the snapshot travels verbatim inside the existing single transaction. Absent, every path is byte-for-byte unchanged.
- **Seven new `@api` exceptions** with named constructors, following the package's fail-loud doctrine: `InvoiceNotRectifiableException` (draft/proforma/annulled), `InvalidRectificationAmountException` (a "por diferencias" base is strictly negative), `UnresolvableRectificationRateException` (no invented rate distribution), `InvoiceNotAnnullableException` (draft/proforma/already annulled/has rectificatives), `UnsettleableInvoiceException` (draft/proforma/annulled/ambiguous credit article/foreign credit article), `InvalidSettlementAmountException` (an unconsumed value is strictly positive; zero is the "no artifact" case) and `NonProportionableLineException` (missing/inverted service period, negative base).

- **`BillingInterval` (`@api`) — the ADR-015 cadence domain (AID-952).** `readonly` value object (`unit` `month`|`year`, `quantity` 1–12 / 1–10 validated in the constructor) with `addToDate()` (overflow semantics pinned to the old `BillingFrequency::addToDate()` math — Jan 31 + 1 month → Mar 3 — so existing schedules do not shift), `subtractFromDate()` (`NoOverflow`, as before), `approximateDays()`, `label()` (`3 months`, `5 years`), `equals()`, plus the two bridges: `fromLegacyFrequency()` (the single source of the §4.1 migration mapping; `WEEKLY`/`BIWEEKLY` throw `LegacyCadenceUnsupportedException`, out-of-domain values the plain `InvalidBillingIntervalException`) and `toLegacyFrequency()` (the mirror bridge, refusing cadences without a legacy case).
- **Cadence re-key on `article_prices` and `article_service_status` (AID-952, migrations 040–041).** `billing_frequency` → `billing_unit` + `billing_quantity` with the deterministic §4.1 mapping (ONE_TIME → NULL cadence; MONTHLY→month/1 … TRIENNIAL→year/3), backfilled through `BillingInterval::fromLegacyFrequency()`; the `article_prices` unique re-keyed to `(article_id, billing_unit, billing_quantity, valid_from)` (mapping injective over the old key — the swap cannot collide) and `ArticlePrice::scopeOverlapping()` re-keyed with it. Both migrations preflight BEFORE any DDL and loud-abort (table byte-identical) on `WEEKLY`/`BIWEEKLY` rows (each reported independently) and on any raw value outside the legacy domain 0–9.
- **The cause vocabulary (AID-949 slice A, migration 042–043).** New table `agreement_causes` — `scope` (`closed` | `suspended`), `key` (unique), `label`, `is_active` — seeded idempotently by `key` with the closure causes `unpaid_termination`, `client_request`, `fulfilment`, `fraud`, `provider_rescission` and the shim cause `legacy_cancellation`, and the suspension causes `unpaid`, `hacking`, `other`. Grow-by-row: new causes need no code change. The scope invariant is APPLICATION-LEVEL (a FK proves existence, not scope; bulk `query()->update()` bypasses model events) — guarded by `AgreementCause::findActive()` and pinned by tests, deliberately not database-enforced. Retirement is `is_active = false`, never deletion. `closure_cause_id` FK lands on `article_service_status` (nullable — cause is optional on closed agreements).
- **The §4.2 status program + the close/suspend API, one atomic unit (AID-949 slice B, migration 044).** The status mapping by raw stored value (0 → `active`, 1 → `pending`, 2 → `suspended` cause NULL, 3 → `closed` cause NULL, 4 → `closed` + `fulfilment` — the only mapping the source data establishes), the deferred-closure branch (still-`ACTIVE` rows with a future `cancellation_effective_at` → `active` + `close_scheduled_at`; today-or-past → `closed` cause NULL), the `renewal` backfill on both `expires_at` branches, `account_status` added, `cancellation_type` dropped, and the preflight loud-aborts (importer-shadow `CANCELLED` rows without `cancellation_type`, out-of-domain `status`/`cancellation_type` values, a missing `fulfilment` seed). The API side: `ArticleServiceStatus::close()` / `::suspend()` / `::cancelScheduledClose()` under one lock/revalidation discipline, the state machine with `IllegalAgreementTransitionException` on illegal transitions, expiry rewired to close with `fulfilment`, and `ServiceLifecycleService::processScheduledClosures()` — the ONE locked materialiser handling `close_scheduled_at` and `expires_at` in the same pass (first wins; equal dates → the scheduled close wins).
- **Modality + renewal engine semantics (AID-953 slice 1, migration 045).** `modality` backfilled from the cadence domain (NULL cadence → `one_time`, else `recurring`; `non_billable` importer-only, never derived); the emission gate extended — `non_billable` never emits, `one_time` emits exactly once at contracting (and must carry `next_billing_date = NULL`), plus the scheduled-close and closed-term exclusions (`periodReachesBeyondScheduledClose()` / `periodReachesBeyondExpiry()`).
- **The guarantee feature (AID-953 slice 2, migration 046).** `GuaranteeService` (`@api`): `openOperation()` (registry `pending` via the `pending_slot` sentinel UNIQUE), `settle()` (two-phase collision-and-adoption: Phase 1 issues the rectificative stamped with the deterministic key `guarantee_ops:{registry_row_uuid}` in an independent transaction — a concurrent issuer collides on the `invoices.settlement_operation_key` UNIQUE index and adopts; Phase 2 completes the registry under `FOR UPDATE`), `confirmRefund()` (registry `refunded` + agreement `closed` + `client_request`), `guaranteeWindowEndsAt()` (anchor `started_at` + the FROZEN `guarantee_days` snapshot). `GUARANTEE` is transient: without a confirmed refund the agreement stays there — no automatic closure. Plus `GuaranteeOperationPendingException` and the `AgreementGuaranteeOperation` model (`@api`).
- **The plan-change policy (AID-953 slice 3).** `PlanChangeService::changePlan()` (`@api`): close current agreement with the ADR-014 proportion-of-unconsumed abono (an ordinary `F1` invoice with a negative line — `rectifies_invoice_id` stays NULL) + create the successor as a NEW contract (own `started_at`, own guarantee snapshot). Policies: `restart` (full term from the change date) | `align_end` (only until the previous end date — requires a `closed_term` predecessor, rejected otherwise, never reinterpreted). Eligibility enforced: only `active` agreements with no `close_scheduled_at`; the flow runs in one DB transaction holding `FOR UPDATE` on the agreement row with state revalidation inside the lock. Config `larabill.agreements.plan_change.policy` (see Breaking Changes). Plus `PlanChangeNotAllowedException`.
- **Import support (AID-895 side, migration 047).** `invoices.is_historical` (`bool`, default `false`) — the provenance marker the WHMCS importer sets on every migrated document; `article_service_status.origin_key` (`varchar(64)`, nullable, UNIQUE) — the idempotency key that makes a re-import UPDATE-instead-of-duplicate possible (the find-or-UPDATE flow itself belongs to the importer, repo `clientes`). Additive, no backfill, no preflight — nothing to map.

### Security

- **`FiscalIntegrityAlert` no longer serializes the fiscal exception — or the duplicated profiles' `tax_id`/`fiscal_name` — into the queue payload (AID-1464, found in `clientes`' inventory of AID-1429).** **Old:** the queued notification (`ShouldQueue`) carried the whole `FiscalIntegrityException`, whose `$duplicateConfigs` collection of `UserTaxProfile`/`CompanyFiscalConfig` models was serialized whole (`SerializesModels` only reduces models that are direct properties — a nested collection goes through `Model::__sleep` with every attribute), leaving the NIF and the fiscal name of the duplicated profiles in plaintext in the `jobs` — and, on failure, `failed_jobs` — payloads, with no retention deadline. Serializing the exception's stack trace could additionally abort the queued notification outright (`Serialization of 'Closure' is not allowed`). **New:** the notification is built from queue-safe scalars only (`severity`, `affected user id`, duplicate config ids, package-controlled message) via the new `FiscalIntegrityAlert::fromException()`; `FiscalIntegrityChecker::notifyAdmins()` delivers it through Laravel's on-demand notifiable (`Notification::route('mail', …)`, a named serializable class) — the previous PHP anonymous notifiable was **unserializable** (PHP never serializes anonymous classes), so the alert could never reach a real queue connection, and its missing `routeNotificationFor()` would have crashed the database channel with an `Error` that masked the intended `FiscalIntegrityException` on the sync path. The on-demand recipient is mail-only (the framework skips the database channel for it); a persistent admin inbox needs a decided recipient identity and is tracked separately. A delivery failure is now logged with a sanitised reason and the fiscal context, and never masks the fiscal exception the caller intends to throw. The `database` channel payload shape (`toArray()`) keeps its keys; `duplicate_config_ids` values are unchanged (int for the package's own tables).

### Fixed

- **A price is now valid through its ENTIRE last day of validity (AID-1592 — pre-existing in 6.x, fixed in 7.0).** **Old:** `ArticlePrice::scopeCurrentlyValid()` compared the `valid_to` DATE column against `now()` with a time component, so a price valid until today was excluded from "currently valid" from the first second of that day — queries and default-price resolution dropped it one day early. **New:** the comparison is day-granular (against today's date), so a price stays valid through the whole last day its `valid_to` names; the parameterised `scopeValidAt($date)` is unchanged. The same date-vs-datetime comparison also exists inline in `Article::activePrices()` (hence `getDefaultPrice()`/`getPriceForInterval()`), which is NOT touched by this fix — tracked separately.
- **Scheduling a close from a non-active state is refused typed and loud (AID-1593).** **Old:** `ArticleServiceStatus::close(cause, note, effectiveAt)` with a future `$effectiveAt` planted `close_scheduled_at` without checking the starting state — from `suspended`/`pending`/`guarantee` the schedule sat on a row the materialiser (ACTIVE-only) never processes: a zombie close that never fires. **New:** a scheduled close requires the agreement to be ACTIVE, judged on the FRESH state under the transition lock; otherwise `IllegalAgreementTransitionException::scheduledCloseFromNonActive()` throws, naming the current state and the two remedies (reinstate first, or close immediately — which keeps working from every state the §3.1 transition map allows).
- **A cause retired between scheduling and materialisation no longer fails the closure forever (AID-1594).** **Old:** the materialiser resolved the stored cause through `AgreementCause::findActive()`; a cause retired (`is_active = false`) in the window between scheduling and the due date made that row fail EVERY run (now visible via `failedServiceIds`, AID-1590) and the agreement stayed open indefinitely. **New:** on materialisation an unresolvable stored cause (retired, wrong scope, or missing) closes the agreement with cause NULL — the §2.2 cause-optional principle — and records the original cause key and the situation in the closure metadata (`materialised_cause_key`, `materialised_cause_situation`: `retired` | `wrong_scope` | `missing`). `failedServiceIds` stays for genuinely unexpected failures.
- **A 6.x one_time agreement with a persisted `next_billing_date` no longer aborts the whole recurrent run (AID-1595).** **Old:** the emission gate threw the global `RuntimeException` the moment a `one_time`/NULL-cadence row with a non-null `next_billing_date` entered the window — the "impossible by design" premise that real 6.x data disproves (the date is a legacy-engine artifact; a one-time agreement never bills again). **New:** the (unreleased, `in_base: false`) modality migration 045 clears the artifact — after the modality backfill, one_time rows get `next_billing_date = NULL` — and the upgrade-path test pins it; the loud gate STAYS as defense in depth for rows written against the data contract after the migration (its comment says so). UPGRADE-7.0.md documents that a pre-upgrade count of these rows is informational for auditing, not a gate.
- **`bin/tag-release` runs its contract preflight and manifest sync through the `LARABILL_PHP_BIN` PHP binary (default `php`).** **Old:** the preflight invoked `vendor/bin/pest` via its shebang and `bin/sync-upgrade-manifest` via bare `php` — both resolving to the machine's default interpreter, which can differ from the binary the package's flow runs on and fail the contract suite spuriously (measured on release day: same commit, 1/7 failed under the default `php` 8.5, 7/7 passed under `php83`). **New:** both invocations go through `LARABILL_PHP_BIN` (documented in the script header), the preflight announces which binary it is using, and a failed preflight now prints the exact re-run command (`LARABILL_PHP_BIN=php83 bin/tag-release <version>`) when the wrong binary is the likely cause.
- **`bin/sync-contract-snapshots` runs its pest invocation through the `LARABILL_PHP_BIN` PHP binary (default `php`) — the same override `bin/tag-release` already honours.** **Old:** the snapshot regeneration invoked bare `vendor/bin/pest` (its shebang), resolving to the machine's default interpreter — under the default `php` 8.5 the regenerated snapshots produced spurious `self`→FQCN drift measured in the same conditions as AID-1460. **New:** the invocation goes through `LARABILL_PHP_BIN` (documented in the script header; `LARABILL_PHP_BIN=php83 bin/sync-contract-snapshots`) and the regeneration announces which binary it is using. The CHANGELOG `[Unreleased]` gate is unchanged.
- **Documented the queue-plaintext risk of `VerifyVatNumber::dispatch()` (AID-1464 comment).** Because of `AsAction`, the action's inherited `::dispatch()` wraps it in a `JobDecorator` that serializes its arguments verbatim: the VAT/NIF number would travel unencrypted into `jobs`/`failed_jobs` payloads if a consumer enqueues the action. The docblock states the risk, recommends the direct `::run()` call, and warns that `ShouldBeEncrypted` on the action is **not** sufficient — Laravel inspects the queued `JobDecorator`, not the wrapped action. This is a documentation-only change (the action stays `@api` with `AsAction`); protecting the async path (payload encryption or argument minimisation) is evaluated in its own follow-up ticket, and AID-1464 must not be read as "all queue exposure eliminated".

## [6.14.2] - 2026-09-27

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`. **Identical code to v6.14.1** — this release exists because Packagist permanently blocks re-tagged versions: the v6.14.1 tag had to be moved right after its release (its prepare commit missed the upgrade-manifest re-stamp), and Packagist keeps serving v6.14.1 a stale dist (missing the 2-line `release-migration-manifest.json` stamp) with an "Upstream re-tag blocked" warning. **Install v6.14.2, not v6.14.1**, on any channel — GitLab, the GitHub mirror and Packagist all serve it from a fresh, never-moved tag.

### Fixed

- **`tests/Contract/release-migration-manifest.json` reads `release: 6.14.2`, `upgrade_base: 6.14.1`.** Pure release metadata — no `src/`, `config/` or `database/` change since v6.14.1, verified by the full CI matrix and the contract preflight.

## [6.14.1] - 2026-09-27

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`. **Security release: read Fixed before upgrading** — database failure messages no longer carry raw SQL, binding values or stack traces through the recurring-billing and PDF failure paths. **Do not install v6.14.1 from Packagist**: its dist predates the manifest-stamp fix below (Packagist blocks re-tagged versions) — install v6.14.2 instead.

### Fixed

- **`RecurringBillingService` no longer leaks query data through its failure reporting (AID-1442 follow-up).** **Old:** when a service's emission failed with a database exception, `processRecurringBilling()` returned the exception's raw message in `results['errors'][*]['error']` and logged it — with the SQL and the interpolated binding values, the same leak AID-1442 closed at the PDF frontier — and its log line additionally carried the full stack trace. A throwing `RecurringBillingFailed`/`RecurringBillingCompleted` listener was logged the same way, and the package's own default-registered `AlertBillingFailure` listener logged the raw `Throwable::getMessage()` — the `QueryException` SQL with interpolated binding values — plus the full stack trace from the `RecurringBillingFailed` event into the error log of every installation. **New:** all four sites report the sanitised payload (`<caught class>: query failed (SQLSTATE ..., driver code ...)` for a `QueryException` anywhere in the chain, `<caught class>: database driver failure (SQLSTATE ..., driver code ...)` for a bare `PDOException`, own message otherwise) via the shared `DatabaseFailureSanitiser` (`@internal`) — the three `RecurringBillingService` sites and the package's own `AlertBillingFailure` listener, whose docblock now states the sanitisation contract — and the raw stack trace no longer rides any of the four log lines. The full `Throwable` still travels on `RecurringBillingFailed` for consumer triage (a consumer listener may log or forward it at its own discretion). The `errors` array's shape is unchanged (`error` is still a string).
- **`PDFService` no longer leaks query data through the failure contract (AID-1442).** **Old:** when PDF generation failed with a database exception in the chain, `generatePDF()` returned the exception's raw message in `result['error']` and logged it — and a `QueryException`'s message contains the SQL **with the binding values interpolated** (plus the driver's own message from the wrapped `PDOException`). The consumer copies that string into its own log and into the operations mail, so query values were leaving the package. **New:** database failures are sanitised at the frontier in both places (the `exception` key of the log context and the returned `error`): a `QueryException` anywhere in the exception chain yields `<caught class>: query failed (SQLSTATE ..., driver code ...)` — with priority over the whole chain, so a `PDOException` wrapping a `QueryException` reports the query's metadata too, not the driver failure's useless SQLSTATE 0 —, and a bare `PDOException` (no `QueryException` anywhere underneath) yields `<caught class>: database driver failure (SQLSTATE ..., driver code ...)` — never the message, the raw SQL, the bindings or `errorInfo[2]`. Non-database exceptions (`FiscalContentMissingException`, render failures, raw `Error`s) keep their own message, exactly as before. The `@api` result shape of `Invoice::generatePDF()` is unchanged (`error` is still a string; no keys added or removed), and consumers forwarding `result['error']` to logs or mail no longer receive query values.

### Changed

- **`composer.json` now declares the supported database engines in `extra.requirements`: `mysql >=8.4 <9.0` and `mariadb 10.11.* || 11.4.*` (AID-1319).** Informational — Composer does not enforce it — but it states the operator's engine freeze where consumers and tooling can read it. MySQL 9.x and MariaDB 11.8/12.x are outside it even though they are LTS releases: many hosting panels do not handle them natively.
- The package's own CI now tests MySQL against **8.4** instead of `mysql:9`, which it had been running since June 2026, and fails the job if the server that answers is outside the freeze. No runtime change: the MySQL 9 results recorded in earlier entries (for example v6.9.1) remain what was measured at the time.

## [6.14.0] - 2026-09-15

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`. **Read Fixed before upgrading: quoted prices can change, and saving an override that overlaps an active one now throws.** Run the impact queries below **before** updating.

### Added

- `Article::resolveOverrideFor(int|string $customerId, Carbon $at)`: resolves the customer override in force at a given instant, with deterministic ordering. Public on an `@api` class, like its siblings `getActiveOverrideFor()` and `hasActiveOverrideFor()`; it carries no method-level `@api` tag, which in this package marks a closed list of eight amber-band operations. `getActiveOverrideFor()` keeps its exact signature and delegates to it with `now()`. `$at` is the ordinary `Carbon\Carbon` — the type the scopes and `ArticleOverrideService::setOverride()` already take, and which `Illuminate\Support\Carbon` satisfies.
- **`ArticleOverrideService` (`@api`) — the guaranteed write path for customer overrides (AID-974).** `setOverride(Article $article, int|string $customerId, FixedDecimal $customPrice, ?Carbon $validFrom = null, ?Carbon $validTo = null, ?string $reason = null): ArticleOverride`. Sister of `ArticlePriceService` (AID-601/ADR-012) and locked the same way: it locks the parent `articles` row, not the overrides. `FOR UPDATE` only locks rows the `WHERE` clause matches, and the *first* override of a customer/article pair matches none — so locking "the overrides of this pair" would not serialise two concurrent first writes at all, and each would validate against a table the other has not written to yet. Use it wherever concurrent writes are real; the model hook described under Fixed is a net, not a guarantee. It also rejects an inverted range (`valid_from` after `valid_to`) with `InvalidArgumentException`.

  Two deliberate boundaries, so they are not discovered by trial and error: `setOverride()` is **create-only and always active** — `is_active` is not a parameter and there is no service path to seed an inactive override — and an overlapping range is **rejected, not absorbed**, because silently retiring a live override would be deciding the consumer's price.

- `OverlappingArticleOverrideException` (`@api`), extending `RuntimeException`. Its message names the candidate range, the customer and article, and the id and range of every conflicting override.
- `ArticleOverride::scopeOverlapping()`: the single definition of "these two overrides are in force at the same time", shared by the model hook and the service. `NULL` is an open end on either side.

### Fixed

- **Quoting no longer applies overrides that are outside their validity window (AID-974).** **Old:** `PricingService::getActiveOverride()` filtered on `is_active` alone and never looked at `valid_from`/`valid_to`, so an override that expired in 2020 — or one dated to start in 2099 — was applied to every quote as if it were in force. **New:** it delegates to `Article::getActiveOverrideFor()`, which applies the window. All six public entry points of the service funnel through that one read and inherit the correction: `getActiveOverride()`, `hasActiveOverride()`, `getEffectivePrice()`, `getEffectivePriceForService()`, `createPricingDetails()` and `createPricingDetailsForService()`. **Any quote that was being priced by an out-of-window override now returns to the catalogue price.**

  `createPricingDetailsForContract()` is deliberately untouched: since v6.13.0 (AID-956/ADR-013) recurring emission bills the agreement's stored `effective_price` and consults neither catalogue nor overrides, so **already-issued invoices and the recurring run are unaffected by this item**. What changes is quoting, and any contract revision the consumer performs from here on.

- **An override whose last day is today is now in force all day (AID-974).** `valid_from`/`valid_to` are `date` columns, and the reads compared them against a full instant — a `now()` carrying a time of day. **Old:** an override with `valid_to` = today was widened to midnight and dropped from the very first second of its own last day; and the two engines did not even agree on the edge — measured with `valid_to = 2026-08-19` against `2026-08-19 00:00:00`, MySQL said *in force* and SQLite said *expired* (at any later hour both said *expired*). **New:** the window is inclusive and day-grain, normalised in exactly one place (`ArticleOverride::scopeValidAt()`), and every PHP predicate reaches the scope's verdict for the same data: `isValidAt()`, `isCurrentlyValid()` — which delegates to it — and `isExpired()`, which keeps its own implementation and is now compared on the same grain. `isExpired()` is worth naming because it moved last: while it still compared a full instant, a row the resolver was applying answered *currently valid* and *expired* at the same time. `daysUntilExpiration()` follows it and counts whole calendar days, so a row whose last day is today answers **0** instead of `null`, and one expiring ten days out answers **10** where it used to answer 9 — the old value truncated the partial day, which also made 0 ambiguous between “expires tonight” and “expires tomorrow”. Both halves are pinned against a real engine in `tests/Integration/Mysql/`, because this is a class of defect SQLite cannot judge.

- **With several overrides in force, the winner no longer depends on the index (AID-974).** **Old:** the read had no `ORDER BY`, so which of two valid overrides priced a line was decided by the engine's traversal — the same query could return either row, and there is no record of which one it did return. **New:** the order is `valid_from DESC, id DESC` — most recent start wins, id breaks ties. `NULL` sorts lowest in both MySQL and SQLite, so a dated override beats a legacy open-start one. This buys predictability, not intent-guessing: **the real fix is not having the duplicate**, which is what the write path above guarantees. `ArticleServiceStatus::updateEffectivePrice()` inherits the same order, so a contract revision now freezes a determined winner.

- **Which readers inherit what.** The validity correction of the first item was specific to `PricingService`, whose read had no window at all. The **day-grain** and **ordering** corrections reach every reader that resolves an override, because they all route through `Article::getActiveOverrideFor()`: the six `PricingService` entry points, the `@api` model methods `Article::getEffectivePriceFor()` and `Article::hasActiveOverrideFor()`, and `ArticleServiceStatus::updateEffectivePrice()`.

- **Saving an override that overlaps an active one now throws instead of persisting silently (AID-974).** This is the only item that can break a call you already make. **Old:** two active overrides for the same customer and article, in force on the same dates, were accepted without a word — and then one of them priced the line, unpredictably (previous item). **New:** the model's `saving` hook rejects it with `OverlappingArticleOverrideException`. Being on `saving`, it reaches every **model write that dispatches `saving`** — `create()`, `save()`, `update()` on a model instance, factories — not just the new service. It does **not** reach the query builder: `ArticleOverride::query()->update()`, `insert()` and `upsert()` dispatch no model events at all, and neither does `withoutEvents()`. If you retire or move overrides with a bulk `query()->update()`, there is no net under that call. Precise scope, so nobody has to find out by experiment:

  - It only fires when the row being saved is **active**, and only an explicit `is_active => false` counts as inactive. Deactivating an override, or saving an already-inactive one, is never rejected. `ArticleOverride` now also declares `is_active` as a model default, matching the `->default(true)` the schema always carried: a write that omits the key reads back `true` in memory instead of `null`, which is what let it slip past the check before the database stamped it active.
  - On update the row **excludes itself**, so editing an existing override still works.
  - It does **not** fire for `ArticleOverride::withoutEvents(...)` or for the query builder (`insert()`, `update()`, `upsert()`). That is the escape hatch for a data migration that has to reproduce legacy state — and the reason a bulk import that bypasses it can still create the state the readers above are built to tolerate.

  Note that the existing unique index `(customer_id, article_id, valid_from)` already rejected **one** class of this — two active rows sharing the exact same non-null `valid_from` — but nothing when the dates merely differ, and `NULL` starts never deduplicate at all. An index cannot express "no two active ranges intersect", which is why the invariant lives in the application layer, exactly as decided for article prices in ADR-012.

- **A new tax profile now relinks every user of a closed profile of its owner, not just the users of one "previous" profile (AID-1301).** The class has always promised that *"all linked users are updated to point to the new profile"*; the `created` hook kept that promise only when there was no tie. **Old:** it picked a single previous profile ordering by `valid_until` alone. `valid_until` is a `date` stamped as `valid_from - 1 day`, taken from the **new** profile's `valid_from`, so two successive creations whose new profiles take effect on the **same date** close their respective predecessors with the same `valid_until`; the engine broke the tie, and — measured on SQLite and MariaDB 11.4 with both drivers — it picked the older one: users linked to the owner's profile were left pointing at a **closed** profile. The owner's own pointer was only right where the consumer wrote it by hand, as the reference consumer's customer edit screen does. **New:** one mass update moves every user whose `current_tax_profile_id` points at **any** closed (`valid_until` not null) profile of the owner to the new one. With a single closed profile, old and new behave identically.

  Precise scope, so nobody has to find out by experiment:

  - **Wider than the tie, on purpose.** A user stranded on an *older* closed profile of the owner — for instance by this very defect — is moved to the active profile on the owner's next profile change. A closed profile is, by definition, one nobody should still be using.
  - **Soft-deleted profiles stay out.** A user pointing at a closed profile that was later soft-deleted is not relinked, exactly as before.
  - **No user model events.** The relink is still a single query-builder `update()`: your user model's `saving`/`updating`/`updated` do not fire for it, as before.
  - **The owner's first link is not made here.** With no closed profile, nobody is relinked and the users table is not queried at all, exactly as before — so creating a first profile still works on a users table without `current_tax_profile_id`. Linking the owner on its first profile is AID-967, tracked separately.
  - **Declared ceiling: the number of closed profiles of one owner.** The closed ids are read first and bound one placeholder each, so the relink needs one parameter per closed profile of that owner, plus two. Engines cap parameters per statement: 32,766 measured through this hook on SQLite 3.45, and 65,535 in the prepared-statement code of MySQL 8.4 and MariaDB 11.4 (read in their sources, not executed); past that, creating the owner's next profile fails with a database error. An owner accumulates one closed profile per fiscal data change, so real counts sit in the units or tens.
  - **The creation as a whole is still not atomic**, and this release does not change that. `UserTaxProfile::createForOwner()` calls `create()` without opening a transaction, so closing the previous active profile, inserting the new one and this relink are three separate writes. A failure between them can leave the owner with no active profile, or the users still on the closed one; two concurrent creations for the same owner can leave two active profiles. Wrap the call in your own transaction if that matters to you.

### Impact queries — run them BEFORE updating

Raw SQL on purpose: there is **no** `larabill:diagnose-*` command for overrides and there will not be one. Unlike ADR-012, where real consumer databases held legacy duplicates, the measurement here returned zero rows, and a command would be `@api` surface to maintain forever with nothing to diagnose. A pre-upgrade gate shipped *inside* the release it polices cannot be run before the upgrade, so these two queries are the substitute — they need nothing installed.

**1. Overlapping active overrides.** Every row is a customer/article pair that will start **rejecting writes** once you update:

```sql
SELECT a.customer_id,
       a.article_id,
       a.id         AS override_id,
       a.valid_from AS override_from,
       a.valid_to   AS override_to,
       b.id         AS conflicting_id,
       b.valid_from AS conflicting_from,
       b.valid_to   AS conflicting_to
FROM article_overrides a
JOIN article_overrides b
  ON  b.customer_id = a.customer_id
  AND b.article_id  = a.article_id
  AND b.id          > a.id
  AND b.is_active   = 1
  AND (a.valid_to   IS NULL OR b.valid_from IS NULL OR b.valid_from <= a.valid_to)
  AND (a.valid_from IS NULL OR b.valid_to   IS NULL OR b.valid_to   >= a.valid_from)
WHERE a.is_active = 1
ORDER BY a.customer_id, a.article_id, a.id;
```

**2. Active overrides whose validity window changes the resolved price.** Every row is an override that was being quoted when it should not have been, or the reverse:

```sql
SELECT o.id,
       o.customer_id,
       o.article_id,
       o.valid_from,
       o.valid_to,
       o.custom_price AS custom_price_base100,
       CASE
           WHEN o.valid_to   IS NOT NULL AND o.valid_to   <  CURDATE()
               THEN 'EXPIRED - was still being quoted'
           WHEN o.valid_from IS NOT NULL AND o.valid_from >  CURDATE()
               THEN 'NOT YET IN FORCE - was already being quoted'
           WHEN o.valid_to   IS NOT NULL AND o.valid_to   =  CURDATE()
               THEN 'LAST DAY IS TODAY - was ignored all day, now applies'
       END AS impact
FROM article_overrides o
WHERE o.is_active = 1
  AND (   (o.valid_to   IS NOT NULL AND o.valid_to   <= CURDATE())
       OR (o.valid_from IS NOT NULL AND o.valid_from >  CURDATE()) )
ORDER BY o.customer_id, o.article_id, o.id;
```

**What these queries do NOT reproduce.** There is no equivalent of "what the old resolver would have quoted". It applied no ordering, so among two overlapping candidates the row it returned was whatever the engine handed back first; that choice was never recorded and cannot be reconstructed after the fact. Query 1 tells you where the ambiguity is, not how it was resolved. Deciding which override of a conflicting pair survives is the consumer's act — the package repairs nothing, because choosing one is choosing a price.

### Users left on a closed tax profile — optional diagnosis and repair (AID-1301)

Nothing to run before updating: the fix does not touch persisted data, and it repairs a stranded user on the owner's next profile change. If you want to find — and, if you choose, repair — users stuck on a closed profile **now**, this recipe does it with Eloquent and the user model your installation resolves. **Publishing it is not a recommendation to execute it:** read the diagnosis first.

Three rules govern it. It **only repairs when the destination is unambiguous** — the owner has exactly one active profile. An owner with **zero** active profiles, or with **two or more** (data seeded around `createForOwner()`, or the concurrent creations described above), has no single right answer, so those users are reported as anomalies and **left untouched**. At write time it **checks the destination again**: if the owner's single active profile is no longer the one diagnosed — deleted, replaced, or joined by another — that user is skipped. And each pointer is rewritten **only if it is still the closed profile that was diagnosed**; if something changed it in between, that user is skipped.

Those checks narrow the window, they do not close it: the re-check and the write are two statements, so a profile change landing exactly between them is not seen. Run the repair when nobody is editing fiscal data, or inside your own transaction with the locking your application needs.

It reads users through the user model your installation resolves and fiscal profiles through `UserTaxProfile`, **never in the same statement**, so it works when the two live on different connections. The price is one profile lookup per user with a pointer, which is fine for a one-off maintenance run. Like the hook, it skips soft-deleted profiles and fires no user model events.

```php
use AichaDigital\Larabill\Models\UserTaxProfile;

$userModel = config('larabill.models.user');
$userModel = is_string($userModel) && class_exists($userModel)
    ? $userModel
    : config('larabill.user_model');

$repairable = [];
$anomalies  = [];

$userModel::query()
    ->whereNotNull('current_tax_profile_id')
    ->lazyById()
    ->each(function ($user) use (&$repairable, &$anomalies): void {
        $closedProfile = UserTaxProfile::query()
            ->whereKey($user->current_tax_profile_id)
            ->whereNotNull('valid_until')
            ->first();

        if ($closedProfile === null) {
            return;
        }

        $active = UserTaxProfile::query()
            ->active()
            ->forOwner($closedProfile->owner_user_id)
            ->limit(2)
            ->pluck('id');

        $row = [$user->getKey(), $closedProfile->getKey(), $closedProfile->owner_user_id, $active->all()];

        if ($active->count() === 1) {
            $repairable[] = $row;
        } else {
            $anomalies[] = $row;
        }
    });

// Diagnosis: inspect $repairable and $anomalies before deciding anything.

// Optional repair — unambiguous destinations only, re-checked at write time,
// and only if the pointer is still the one diagnosed. Anomalies are never touched.
foreach ($repairable as [$userId, $closedId, $ownerId, [$activeId]]) {
    $active = UserTaxProfile::query()
        ->active()
        ->forOwner($ownerId)
        ->limit(2)
        ->pluck('id');

    if ($active->all() !== [$activeId]) {
        continue;
    }

    $userModel::query()
        ->whereKey($userId)
        ->where('current_tax_profile_id', $closedId)
        ->update(['current_tax_profile_id' => $activeId]);
}
```

This exact code is executed by the package's test suite (`tests/Unit/Models/UserTaxProfileRelinkTest.php`) against a repairable user, an owner with no active profile, an owner with two, a pointer changed between diagnosis and repair, a destination deleted, replaced or joined by a second active profile between diagnosis and repair, and a user model on a different connection than the fiscal tables. A test also fails if the recipe printed here and the one it executes drift apart.

### Changed

- Every save of an **active** `ArticleOverride` now costs one extra `SELECT` (the overlap check of the `saving` hook). Irrelevant per row, worth knowing for a bulk import: seed such loads through `ArticleOverrideService::setOverride()` if the overlap must be enforced, or through `ArticleOverride::withoutEvents(...)` if you are deliberately reproducing legacy state.
- **PDF rendering now checks that the template view exists before rendering it, and the failure message always names the view as requested (AID-1305).** The view name is runtime data — the template registry's `template_path` (ADR-011) — and static analysis (larastan 3.12) now requires proving it before rendering. A missing view still fails with an `InvalidArgumentException`, still propagated to the `PDFService` frontier, and `Invoice::generatePDF()` still returns `success => false`. What changes is the text in its `error` key, and only for namespaced names. **Old:** a missing `larabill::pdf.invoice.x` read `View [pdf.invoice.x] not found.` (namespace dropped), and an unknown namespace read `No hint path defined for [ns].` (view not named). **New:** both read `View [<the name you asked for>] not found.`, which is what a plain name already produced. Only relevant if you match on that message.

## [6.13.0] - 2026-08-19

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`. **Read Fixed before upgrading: recurring invoice amounts can change.** Run the impact query below **before** updating, and pause the recurring run while you do.

### Added

- `PricingService::createPricingDetailsForContract(ArticleServiceStatus $service)` (`@api`): builds the pricing payload from the agreement itself, consulting neither the catalogue nor overrides. `createPricingDetailsForService()` is untouched and keeps quoting at current catalogue prices.
- `MissingContractPriceException` (`@api`), thrown when an agreement reaches the pricing path with no contractual price, and when a contract revision finds no candidate. It extends `RuntimeException`.

### Fixed

- **The recurring engine now bills `effective_price`, the price stored on the agreement (AID-956).** **Old:** the amount was re-derived from `ArticlePrice`/`ArticleOverride` at emission time, so a contract imported or negotiated at an agreed price was invoiced at whatever the catalogue said that day, and a catalogue edit repriced live agreements on the next run. **New:** the agreement's own price is billed, which is what ADR-004 has promised since 2025-12-09. **For any consumer whose `effective_price` differs from its catalogue price, the invoiced amount changes** — towards the agreed one. See `docs/ADR-013`.

- **An agreement whose frequency has no catalogue price no longer invoices ZERO (AID-956).** **Old:** `PricingService` fell back to `?? 0.0` and issued an invoice for nothing, silently. **New:** it fails loud with `MissingContractPriceException`; the service is counted as `failed`, nothing is persisted and no fiscal number is consumed (the atomic boundary of AID-836).

- **Settling unconsumed time now measures on the emitted invoice line, not on today's contract price (AID-956).** A contract revision is a legitimate act and only affects periods not yet emitted — a promise that was false while `calculateRefund()` read the live price. **Old:** invoice a month at 24.00, revise the contract to 99.00, and a cancellation inside that same month refunded a share of 99.00 — money the customer never paid; a revision downwards kept money that was theirs. **New:** the base is the line actually invoiced for that period. With no line covering it (a service imported from a previous system), it falls back to the contract price and does not throw: this is an indicative figure, not a fiscal document. Which artefact documents a refund, and whether there is one at all, remains outside larabill — see `docs/ADR-014`.

- **A failed contract revision no longer blanks the stored price (AID-956).** `ArticleServiceStatus::updateEffectivePrice()` computes the candidate first and throws before writing when neither an active override nor a catalogue price yields one. **Old:** it wrote `null` and the NOT NULL column rejected it with a raw database error, after the fact. **New:** `MissingContractPriceException`, with the previous price intact.

  Note that a contract price of **zero is valid** and is billed as zero. "Absent" means `null`, and only `null`.

### Impact query — run it BEFORE updating

Lists every active agreement, its contractual price, the catalogue price for its frequency and the active override candidates. It does **not** reproduce what the old engine would have billed, and it is not called drift: the previous resolver picked among candidates with no ordering and without applying `valid_from`/`valid_to`, so no query can be exactly equivalent. Two cases are flagged separately because they are the genuinely ambiguous ones.

```sql
SELECT s.id                                  AS service_id,
       s.instance_identifier,
       s.effective_price                     AS contract_price_base100,
       MIN(p.price)                          AS catalogue_price_base100,
       COUNT(DISTINCT o.id)                  AS active_override_candidates,
       GROUP_CONCAT(DISTINCT o.custom_price) AS override_prices_base100,
       CASE
           WHEN MIN(p.price) IS NULL          THEN 'NO CATALOGUE PRICE - this agreement was billing ZERO'
           WHEN COUNT(DISTINCT o.id) > 1      THEN 'AMBIGUOUS - several active overrides matched'
           WHEN COUNT(DISTINCT o.id) = 1
                AND s.effective_price <> MIN(o.custom_price) THEN 'AMOUNT CHANGES - was billing the override'
           WHEN COUNT(DISTINCT o.id) = 0
                AND s.effective_price <> MIN(p.price)        THEN 'AMOUNT CHANGES - was billing the catalogue'
           ELSE 'unchanged'
       END                                   AS impact
FROM article_service_status s
LEFT JOIN article_prices p
       ON p.article_id = s.article_id
      AND p.billing_frequency = s.billing_frequency
      AND p.is_active = 1
LEFT JOIN article_overrides o
       ON o.article_id = s.article_id
      AND o.customer_id = s.customer_id
      AND o.is_active = 1
WHERE s.status = 0            -- ServiceStatus::ACTIVE
GROUP BY s.id, s.instance_identifier, s.effective_price
ORDER BY impact, s.id;
```

Rows reported as `AMOUNT CHANGES` are agreements whose invoiced amount moves to the contractual price. Reconciling them — deciding whether the stored price is the right one, and revising it with `updateEffectivePrice()` if not — is the consumer's act: the package does not backfill anything, because rewriting those values is precisely what this fix exists to prevent.

### Changed

- Temporary overrides with a `valid_to` no longer return the service to its base price when they expire. This follows directly from billing the contract, and is documented as the explicit trade-off in `docs/ADR-013`. If that behaviour is needed, it should be modelled as a scheduled price revision, not by making every contract's price float again.

## [6.12.0] - 2026-08-11

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`. Read Fixed before upgrading if you pass `status` to `createInvoice()`/`createProforma()` as a string: values that used to be accepted silently are now rejected.

### Added

- New `InvalidInvoiceStatusException` (`@api`), thrown when the `status` input of an invoice-issuing call is not an `InvoiceStatus`. It extends `InvalidArgumentException`, so consumers already catching that keep working.

### Fixed

- **An unknown `status` string no longer produces a draft invoice nobody asked for (AID-838).** The mapping behind the documented `status?: string|int` input accepted four of the seven enum cases and sent everything else — `'sent'`, `'overdue'`, `'converted'` and every typo — through a `default` that returned `DRAFT`. **Old:** `createInvoice([... 'status' => 'sent'])` issued a DRAFT, silently discarding the caller's intent. **New:** the accepted names are derived from `InvoiceStatus` itself (case-insensitive, so all seven cases work, including the three that were missing), and anything else throws `InvalidInvoiceStatusException` naming the offending value and the accepted ones.

  The accepted list is now *derived* rather than hand-written on purpose: a parallel list is what drifted out of sync with the enum in the first place, so a case added later can never silently become a fallback again. Note that `InvoiceStatus::label()` is NOT the source — it returns a translation, which would make the mapping locale-dependent.

- **An out-of-range integer `status` now fails with a domain error instead of a raw `ValueError` (AID-838).** The integer branch returned whatever it was given without checking it was a real case. **Old:** `'status' => 99` travelled until Eloquent's enum cast blew up with PHP's `ValueError: 99 is not a valid backing value for enum InvoiceStatus`, which names neither the input nor the fix. **New:** the same `InvalidInvoiceStatusException` as the string branch — one contract for one mistake, whichever type it arrives in.

## [6.11.0] - 2026-08-11

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`. Read Fixed before upgrading: issuing a document that declares reverse charge while its lines carry tax is now refused. Pre-upgrade check, runnable **before** updating, lists the proformas that would stop converting:

```sql
SELECT i.id, i.fiscal_number, i.total_tax_amount
FROM invoices i
WHERE i.serie = 0 AND i.is_roi_taxed = 1 AND i.converted_invoice_id IS NULL
  AND ( i.total_tax_amount <> 0
     OR EXISTS (SELECT 1 FROM invoice_items it
                WHERE it.invoice_id = i.id AND it.total_tax_amount <> 0)
     OR EXISTS (SELECT 1 FROM invoice_items it2,
                JSON_TABLE(it2.taxes_applied, '$[*]' COLUMNS (amount INT PATH '$.amount')) jt
                WHERE it2.invoice_id = i.id AND jt.amount <> 0) );
```

Every row returned is a proforma whose qualification and tax contradict each other; decide which of the two is wrong before upgrading.

### Added

- **`is_roi_taxed` is now part of the documented input of `InvoiceService::createInvoice()` and `createProforma()` (AID-929).** The consumer declares the reverse-charge qualification of the operation and the package consumes it (AID-309 doctrine — never a live VIES lookup). Absent key means `false`, so callers that ignore it are unaffected.
- New `ReverseChargeWithTaxException` (`@api`), thrown when a document declares reverse charge while carrying real tax. See Fixed.
- New `Invoice::hasRealTax(): bool`: single owner of "does this document carry tax", asked both by the issuance guard and by `VerifactuAdapter`'s rule-1237 check. Public surface of an `@api` model, frozen in the contract snapshot.

### Fixed

- **The proforma→invoice conversion silently dropped `is_roi_taxed` (AID-929).** A proforma frozen with the flag on produced an invoice with it off — the header datum that qualifies the operation was discarded. **Old:** the converted invoice always carried `false`, so the fail-loud check for an incomplete intra-EU recipient never ran, the flag reached the AEAT as `false` in the submission metadata, the sale counted towards the distance-sales threshold it must stay out of, and the PDF used the ordinary template instead of the reverse-charge one. **New:** the flag travels verbatim, exactly like `service_date`. Nothing is inferred and nothing is recalculated. **No backfill:** already-issued invoices are sealed documents and are not rewritten — correcting one is a rectificative invoice, a consumer decision.

  Note that the fix was not reachable by simply cloning the key: `createInvoice()` builds the row from an explicit key list, so an unknown key in `$invoiceData` was ignored. Until this release **no canonical path could issue with the flag on at all**, in any of the three issuing paths.

- **Issuing with reverse charge AND real tax is now refused (AID-929).** `TaxCalculationService` never reads the qualification, so a proforma can legitimately hold the flag and a VAT amount at the same time; propagating the flag would have sealed that contradiction into an invoice. **Old:** such a document was created and sealed, and only `VerifactuAdapter` refused it later at registration time (AEAT rule 1237), with the fiscal number already consumed — and only for operations that reach the N2 branch. **New:** `ReverseChargeWithTaxException` is thrown during issuance, after the lines are known and before any snapshot is frozen, inside the transaction: no invoice row, no lines and no consumed fiscal number survive. It applies to proformas too, which is where the mismatch can still be corrected at no fiscal cost. The package does not zero the tax for you: line amounts are frozen fiscal content (ADR-001). Effects triggered by a consumer's own model observers on `creating`/`created` are NOT rolled back — bind those with `afterCommit`.

- **An N2 breakdown carrying NEGATIVE tax was accepted (AID-929).** The predicate behind rule 1237 tested the header total for `> 0`. **Old:** a credit line with negative tax and no `taxes_applied` breakdown passed as a clean N2. **New:** the test is `!== 0`, so negative tax is refused like positive tax.

- **The canonical `fiscal_snapshot` did not freeze the reverse-charge qualification (AID-929).** The package has two generators of that snapshot and their schemas had drifted: the model's carried `is_roi_applied`, the service's — the one the canonical issuing path uses — did not. **Old:** the frozen fiscal context omitted the datum that decides PDF template, OSS treatment and Verifactu qualification. **New:** `InvoiceService::generateFiscalSnapshot()` freezes `is_roi_applied`, reusing the other generator's key name. Documents issued before this release keep their original snapshot; sealed snapshots are not rewritten.

**Not fixed here:** the recurring flow still issues with `is_roi_taxed = false`. `RecurringBillingService` builds the `createInvoice()` input itself and the v6.10.0 emission hook receives the invoice already sealed, so widening the input shape gives the consumer nowhere to declare the qualification. Deciding where it comes from in unattended issuance is tracked separately (AID-931). `notes` is likewise still dropped by the conversion, deliberately (AID-930).

## [6.10.0] - 2026-08-06

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`; no `larabill:install` re-run or `migrate` needed. If you use the recurring flow, read the Changed section: emission now REQUIRES an active `CompanyFiscalConfig`, a configured fiscal series and a receiver `UserTaxProfile` with a non-empty `tax_id`. Pre-upgrade check, runnable before updating: `SELECT COUNT(*) FROM article_service_status s LEFT JOIN user_tax_profiles p ON p.owner_user_id = s.customer_id AND p.valid_from <= CURDATE() AND (p.valid_until IS NULL OR p.valid_until >= CURDATE()) AND p.tax_id IS NOT NULL AND p.tax_id != '' WHERE s.status = '0' AND p.id IS NULL;` (`0` = `ServiceStatus::ACTIVE`) — every row counted is an active service whose receiver would fail recurring emission after the upgrade.

### Added

- **In-boundary consumer integration point for recurring emission (AID-836).** New `Contracts\Services\RecurringEmissionHookContract` (`afterEmission(Invoice $invoice, ArticleServiceStatus $service): void`): bind it to run fiscal registration (e.g. `InvoiceVerifactuService::registerInvoice()`), OSS accumulation, or any bookkeeping that must succeed-or-reject *together* with the emission. It runs inside the atomic emission boundary, after the invoice is sealed — a throwing hook rolls back everything, including the consumed fiscal number. A post-commit listener on `RecurringInvoiceGenerated` cannot provide this (the number is already consumed and the service already advanced). Contract rules in the interface docblock: DB-only, same connection, retry-aware.
- New opt-in gate `larabill.recurring_billing.require_emission_hook` (env `LARABILL_REQUIRE_EMISSION_HOOK`, default `false`): when enabled and no hook is bound, `processRecurringBilling()` throws the new `MissingRecurringEmissionHookException` **before issuing anything**. Dry runs are exempt.
- New `MissingUserTaxProfileException`, thrown per-service when the receiver lacks a valid tax profile or its `tax_id` is empty (see Changed).
- Fork-based concurrency proof `tests/Concurrency/RecurringBillingConcurrencyTest.php`: N processes billing the same service/period converge on exactly one invoice, one advance, one hook execution (calibrated floor/ceiling in its docblock).

### Changed

- **The recurring flow now emits through the canonical emission contract (AID-836).** `RecurringBillingService::createInvoiceForService()` delegates to `InvoiceService::createInvoice()` instead of a raw `Invoice::create()`. Behaviour changes for every recurring invoice:
  - **`user_id` is the ISSUER and `billable_user_id` the receiver (ADR-003).** Previously `user_id` held the billed customer and `billable_user_id` was never set — which silently skipped the ADR-001 receiver snapshot (`customer_snapshot`/`user_tax_profile_id` were null) and misattributed OSS thresholds.
  - **Taxes are calculated** via `TaxCalculationService` (previously `total_tax_amount` was 0 and the line carried no `taxes_applied`).
  - **Recurring invoices are born sealed** (`is_immutable = true`, `immutable_at`/`issued_at` populated) — what the AID-352 changelog already assumed and the code never did.
  - **Emission requires an active `CompanyFiscalConfig`, a configured fiscal series AND a valid `UserTaxProfile` with a non-empty `tax_id`** for the receiver; each failure is loud (service counted as `failed`, nothing persisted, no number consumed). Unattended emission no longer degrades silently into a fiscally unidentified (simplified/F2) invoice.
  - **`invoice_date`, `issued_at` and `due_date` anchor to the real emission instant.** The `$date` argument of `processRecurringBilling()` decides *eligibility only*; previously `invoice_date` took the processing date, which on backdated runs produced documents whose date contradicted their numbering year, snapshots and Verifactu `issue_datetime`. The billed period lives, as always, in the line's `service_date_from`/`service_date_to`.
  - **The emission is an atomic per-service boundary** (`DB::transaction(..., 3)` at the outermost level, AID-570): creation, numbering, sealing, the `next_billing_date` advance and the hook commit or roll back together. The service row is re-read under `lockForUpdate()` and the selected period plus the selection criteria are revalidated — an overlapping run or a concurrent suspension makes the run stand down (`skipped`) instead of emitting the next period early or billing a suspended service.
  - **The idempotency check is bounded to real recurring emissions** (`source_reference.type = 'article_service'` and a non-proforma invoice), so a proforma or a manual line carrying similar metadata no longer masks the emission.
- **Recurring events are best-effort, at-most-once notifications (AID-836).** `RecurringInvoiceGenerated` is dispatched post-commit, only when an invoice was actually CREATED (previously it re-fired on the idempotent path), and with the updated service instance. All three recurring events (`Generated`/`Failed`/`Completed`) are isolated: a throwing listener is logged and never alters the run's fiscal result. A crash between commit and dispatch loses the event — the reliable integration point is the hook; durable delivery would need an outbox (out of scope for 6.x). The processing loop now catches `\Throwable` (a `TypeError` in consumer code no longer aborts the whole run).
- **Legacy recurring invoices (pre-AID-836) found by the idempotency check are returned as-is:** the hook does not re-run for them and they are not retro-sealed or registered — that backfill belongs to the consumer.
- `RecurringBillingService`'s constructor gained optional `?InvoiceService` and `?RecurringEmissionHookContract` parameters (BC — existing `new RecurringBillingService($pricing)` calls keep working). Its `$invoiceNumbering`/`$seriesResolver` parameters are **deprecated** (the canonical path owns numbering and series now) and will be removed in the next major.

- **The UUID identity contract is stated where the software actually decides it (AID-708).** Larabill declares identity columns with Blueprint's `uuid()` / `foreignUuid()`, and the *physical* representation is Laravel's decision for the configured connection: `MySqlGrammar` emits `char(36)` always, while `MariaDbGrammar` emits MariaDB's native `uuid` type on servers >= 10.7 and `char(36)` below that. Both hold a UUID v7 and both are supported — the package does not couple its schema to an engine's choice.

  Nothing changed in the migrations, the DDL or your database. What changed is everything that *described* that behaviour one layer too low: `MigrationHelper`'s docblock claimed to emit `char(36)`, `ADR-006` and `SCHEMA_REQUIREMENTS.md` stated `char(36)` as the contract, and `larabill:install` reported the requirement more narrowly than the check it actually runs (the preflight already accepted native `uuid`/`guid`, `char`/`varchar(36)` and SQLite strings).

  If you install under the `mariadb` driver against MariaDB >= 10.7 you will get native `uuid` columns, and that is a valid, supported installation. **Operational note:** do not migrate one database with different drivers over its lifetime — mixing `char(36)` and native `uuid` across tables can cost you an index on a JOIN.

### Fixed

- **The calculated branch of `InvoiceService::createInvoiceItem()` silently dropped `item_type`, `internal_code`, `unit_measure_id`, `service_date_from`, `service_date_to` and `metadata` (AID-836)** even though the documented `InvoiceItemData` shape promises them. They are now persisted.

- **Two MySQL integration tests asserted a grammar detail as if it were the contract (AID-708).** `FreshInstallTest` and `GroupedPaymentConstraintsTest` pinned `DATA_TYPE = 'char'` and length 36, so they failed against a perfectly valid schema installed with the `mariadb` driver. They now assert UUID *compatibility* — the same criterion the installer's preflight applies — via the new `assertUuidCompatibleColumn()` helper on `MysqlIntegrationTestCase`.

## [6.9.1] - 2026-07-30

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`; no `larabill:install` re-run or `migrate` needed.

### Fixed

- **First use of a fiscal series no longer deadlocks under concurrency (AID-700).** `InvoiceNumberingService` opened the numbering transaction with a locked read (`lockForUpdate()`) over a range that, on first use, matches no row. In InnoDB that does not lock a record — it takes a **gap lock** on the empty range, and gap locks are mutually compatible, so every concurrent caller acquired one and then needed a mutually *incompatible* insert-intention lock to `INSERT` the control row. That is a lock cycle by construction, not bad luck, and `DB::transaction(..., 3)` cannot retry its way out of it. The existence probe is now unlocked and the row is created before the lock is taken, so `lockForUpdate()` always lands on a real record. Correctness still rests where it always did — on the unique index plus the `UniqueConstraintViolationException` recovery — but losers of the creation race now merely *wait* for the winner to commit instead of forming a cycle.

  **Measured**, first use with N concurrent processes released on a synchronised barrier: on MariaDB 11.4.12 the previous code left **1 survivor out of 32** (and 23 of 24, deterministically across rounds); on MySQL 9.7.2 it survived 48 but collapsed at 64. So the defect was in the pattern and affected **both** engines — MariaDB merely has a threshold roughly three times lower (it breaks from ~20 processes, MySQL from ~64). After the fix: 64 of 64 converge on both engines, one control row, strict correlative sequence, no gaps or duplicates.

  **Who was exposed:** the window is the first invoice of a `(series, fiscal year)` — for example a year-start batch issuing the first invoices of a new series concurrently. Losing processes raised an uncaught `QueryException` (SQLSTATE 40001), i.e. invoices that were never issued. Steady-state numbering was never affected.

### Changed

- **The integration and concurrency gates now run against MySQL *and* MariaDB (AID-700).** They only ever spoke to MySQL, which is why the divergence above went undetected: the hardened first-use test fails on MariaDB and passes on MySQL **against the same broken code**. A single-engine gate can only calibrate against one reality. `MysqlIntegrationTestCase` accepts `LARABILL_TEST_MYSQL_DRIVER` (default `mysql`, unchanged) so the harness can also target Laravel's native `mariadb` driver.
- **The concurrency test actually exercises concurrency now (AID-700).** It forked 6 children in a sequential loop, so on a fast host the first could commit before the last was born — it went green on both engines *with the deadlock present*. Children are now released on an absolute-time barrier at a fork count with measured discriminating power, and a failing child records its real exception instead of a mute `exit(1)`.

## [6.9.0] - 2026-07-23

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`; no `larabill:install` re-run or `migrate` needed.

**Before upgrading**, check whether your installation relies on a fiscal series it never configured. This runs on the version you already have, so you can decide before touching `composer.lock`:

```bash
php artisan tinker --execute="dump(config('larabill.invoice_numbering.series'), config('larabill.invoice_numbering.invoice_prefix'), config('larabill.invoice_numbering.proforma_prefix'));"
```

For every fiscal type you actually issue, the value must come from **your** configuration (your published `config/larabill.php` or a `LARABILL_SERIES_*` env var), not from the package default. If a type you issue shows `FAC`/`PRO`/`TIK`/`RECT` and you never chose that literal, set it explicitly now — after the upgrade an unconfigured type throws instead of resolving silently.

### Added

- **`MissingFiscalSeriesException` (AID-589).** New `@api` exception thrown by `InvoiceSeriesResolver::resolve()` when no explicit per-call series, no `larabill.invoice_numbering.series.{type}` config, and no legacy prefix key resolve a fiscal series for the requested type.

### Fixed

- **`InvoiceSeriesResolver` no longer invents a fiscal series when none is configured (AID-589).** The resolver's cascade had a fourth, undocumented step: an unresolved type fell through to `InvoiceSerieType::defaultPrefix()` (`FAC`/`PRO`/`TIK`/`RECT`) — and the shipped `config/larabill.php` carried those same strings as literal defaults, so a fresh install that never touched the config still emitted an invented fiscal series with no warning. RD 1619/2012 art. 6 makes the series a business decision (one installation runs `FAC`, another runs per-tenant series like `CASTRIS`/`AAICHA` — AID-289); the package cannot make that decision silently on the consumer's behalf. **Behaviour change:** `config/larabill.php` now ships `series.*`, `invoice_prefix` and `proforma_prefix` as `null` (previously `'FAC'`/`'PRO'`/`'RECT'`/`'TIK'`), and an unresolved type throws `MissingFiscalSeriesException` instead of silently resolving to a hardcoded default. Installations that already configure a series explicitly (per call, via config, or via the legacy keys) are unaffected. `InvoiceSerieType::defaultPrefix()` is unchanged and still `@api` — it is simply no longer consulted implicitly by the resolver.

## [6.8.0] - 2026-07-22

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`; no `larabill:install` re-run or `migrate` needed. If your database predates this release, run `php artisan larabill:diagnose-price-overlaps` first: writes that overlap are now rejected, and existing overlaps must be resolved by you (see below).

### Added

- **Article prices can no longer overlap in time for the same article and billing frequency (AID-601, ADR-012).** `article_prices` promises in its index comment a guarantee the index does not give: `valid_from` is nullable, and MySQL allows duplicate NULLs in a unique index, so two prices of the same `(article, billing frequency)` could be active at once. Reading resolves a single value (`Article::getPriceFor()` → `PricingService` → invoice lines), so one of them silently won and reached billed money. The invariant is now enforced on write: `ArticlePrice::scopeOverlapping()` is the single definition of a collision, a `saving` hook raises the new `OverlappingArticlePriceException` on every Eloquent path, and the new `ArticlePriceService::setPrice()` is the guaranteed path — it locks the parent `articles` row before validating, which the hook alone cannot do (with six concurrent processes and the lock removed, five or six of them wrote). **Behaviour change:** writes that were silently accepted before now fail loudly; legitimate price history (disjoint ranges) and inactive rows are unaffected. **No schema change** — MySQL has no exclusion constraints, so the guarantee lives in the application layer.
- **`larabill:diagnose-price-overlaps` lists article prices that are active at the same time (AID-601).** Read-only, exits `1` when any pair exists, so it can be wired as a **pre-upgrade gate**: a database written before this invariant may already hold overlaps, and those writes will now fail. It deliberately does not repair anything — deciding which of two prices survives is a pricing decision that belongs to the consumer, not to the package.

### Fixed

- **`Article::getPriceFor()` resolves deterministically when a database still holds overlapping prices (AID-601).** It reads a single value out of a set that may hold several rows and did so with no `ORDER BY`, so which price reached the invoice line depended on the index walk — billed money decided by chance. Ordering is now explicit: most recent start wins, `id` breaks the tie (`NULL` sorts lowest in MySQL and SQLite, so a dated row beats an open-start legacy one). This is predictability, not a repair: the fix is removing the duplicate, which `larabill:diagnose-price-overlaps` locates.

- **Invoice line quantities are written on the base-100 scale (AID-352).** Two call sites wrote the integer `1` where one whole unit was meant; since `invoice_items.quantity` is a scale-2 `FixedDecimal` (100 = 1.00 unit, as documented in the README and `TaxCalculationService`), those lines were persisted as **0.01 units**. Affected: every line produced by `RecurringBillingService` (wrong quantity printed on the invoice PDF — a mandatory fiscal datum, RD 1619/2012 art. 6 — and a `getTaxableAmount()` off by a factor of 100), and `InvoiceService::createInvoice()` whenever a caller **omitted** `quantity`, whose default also under-scaled the line and the tax base computed from it. **Behaviour change:** callers that omit `quantity` now get 1.00 unit instead of 0.01; callers that pass `quantity` explicitly are unaffected, since the input contract was already base-100. **The fix is forward-only:** lines on already-issued invoices are immutable (ADR-001) and are not rewritten — consumers holding recurring invoices with a `0.01` quantity must handle them through the ordinary fiscal correction path.

## [6.7.0] - 2026-07-19

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`; no `larabill:install` re-run or `migrate` needed.

### Added

- **The proforma→invoice conversion accepts a per-call fiscal series (AID-576).** `InvoiceService::convertProformaToInvoice()` now takes a `series` option and forwards it into the invoice it builds for `createInvoice()`, which `InvoiceSeriesResolver` already resolves. A consumer running multiple series for the same fiscal type (RD 1619/2012 art. 6 — e.g. Castris's `AAICHA`) can govern the final invoice's series at conversion, so it can delegate to the canonical conversion instead of maintaining a manual proforma→invoice rebuild. **No behaviour change on the default path:** an omitted or `null` option resolves the installation default exactly as before. Additive `@api` surface on an `@api` method (semver-minor).

## [6.6.0] - 2026-07-18

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`; no `larabill:install` re-run or `migrate` needed.

### Added

- **A consumer template can no longer silently drop mandatory fiscal content (AID-502, ADR-011).** After rendering a fiscal invoice, larabill now asserts that every non-empty mandatory fiscal datum handed to the template (number, expedition/operation dates, party identification, per-line description and unit price, per-rate breakdown figures, totals — RD 1619/2012 arts. 6/7) appears in the output; a template that drops one fails explicitly (`FiscalContentMissingException` translated at the frontier, single log line) instead of emitting a plausible non-compliant PDF. The package's own six templates pass by construction; simplified invoices do not require recipient identification; proformas are never validated. **Behaviour change:** installations with restyled override templates that dropped mandatory content now get an explicit failure — fix the template, or consciously assume the risk via `larabill.pdf.validate_fiscal_content` (default `true`, env `LARABILL_PDF_VALIDATE_FISCAL_CONTENT`). The guard checks render fidelity, not data completeness: a datum empty in the data layer is an emission concern and is skipped.
- **`Invoice::generatePDF()` is now supported public surface (AID-502, ADR-011).** Promoted to method-level `@api` (amber band, gate `SurfaceTaxonomyTest`) with its result shape documented as the contract — success: `success`/`pdf_path`/`pdf_url` (always `null`; delivery is the consumer's, AID-508)/`qr_data`/`connector_used`/`generated_at`; failure: `success=false`/`error`/`connector_used`/`generated_at`. The services behind it stay `@internal`; the subsystem's public surface is this method, `PDFConnectorInterface` and the typed exceptions.

### Fixed

- **The template registry finally resolves for fiscal invoices (AID-502, ADR-011).** Lookups against `invoice_templates` passed the fiscal serie label (`invoice`, `simplified`, …) while the rows are typed with the presentation vocabulary (`fiscal`, `proforma`, `reverse-charge`, `exempt`), so no fiscal invoice ever resolved a registry row: `template_name` was silently ignored (warning + hardcoded fallback) and the seeded default settings never applied. The template type now has a single derivation (`TemplateInvoiceType`, exposed to rows via `registryKey()`), and the resolution chain is: requested `template_name` → the registry's default row for the type (which now governs the **view**, not just settings) → the package blade. **Behaviour change:** `template_name` and custom default rows on fiscal invoices are honoured for the first time, and notes/payment-terms/settings lookups for reverse-charge and exempt invoices now consult their own template type — the `REVERSE_CHARGE`/`EXEMPT` arms of the settings vocabulary were unreachable before (everything non-proforma resolved as `FISCAL`).

## [6.5.1] - 2026-07-18

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`; no `larabill:install` re-run or `migrate` needed.

### Removed

- **The stale `branch-alias` (`dev-main: 3.1.x-dev`) is gone from `composer.json` (AID-503).** On a v6.x package, a non-detached `dev-main` install resolved as `3.1.x-dev` — a garbage cardinal that could confuse constraint resolution, audit tooling and gate evidence. Removed instead of realigned: an alias rots at every major (this one proved it); consumers that test `dev-main` use an inline alias on their side (`dev-main as 6.x-dev`), which needs nothing from the package.

### Fixed

- **The frozen fiscal snapshot carries the tax rules actually applied (AID-534).** `fiscal_snapshot.tax_rules_applied` was designed in and persisted always `[]` behind a confessional TODO — the frozen evidence claimed a datum it never carried. It now aggregates the items' immutable `taxes_applied` entries (one entry per distinct rule: `source_rate_id`, `name`, `rate`, summed `base` and `amount`, rate descending) — same frozen lines, same instant, so the snapshot cannot drift from the lines by construction. Historical snapshots keep their `[]`; they are frozen evidence and are not rewritten.
- **The fiscal QR prints at 35mm and cannot smuggle external references (AID-537).** Two hardenings of the QR render: (1) inline SVG renders at its **intrinsic** size in dompdf — the template's 35mm wrapper never rescaled it, so the 300px QR lara-verifactu emits printed at ~79mm, **double** the AEAT 30–40mm band (QR spec v0.4.7 arts. 20-21); the SVG root is now normalized to the 35mm box (132px @ 96dpi, viewBox preserved or synthesized) before reaching the template. (2) A well-formed SVG carrying `href`/`xlink:href` to anything outside the document, or an external `url(...)` in styles, is now rejected by `FiscalQrImage::classify()` — the value is inlined raw and dompdf runs with `isRemoteEnabled` (defense-in-depth: reaching the column already requires DB write access); fragment (`#id`) and `data:` references stay accepted.
- **The PDF frontier catches `\Throwable` and is the subsystem's single logger (AID-535).** A raw `\Error`/`TypeError` from the engine escaped the "single translator" (`catch (\Exception)`) as an uncaught throwable; it now reaches the consumer as `['success' => false]` like any other failure. The render-level `Log::error` + rethrow is gone — one failure, one log line, at the frontier (enriched with the exception location); the failing view's name travels inside the exception itself. The template-fallback `Log::warning` stays: it is an operational signal, not duplication.

## [6.5.0] - 2026-07-18

**Ships migrations: yes** — upgrade is `composer update aichadigital/larabill`, then re-run `php artisan larabill:install` (idempotent: publishes only the new migration by name) and `php artisan migrate`. Installations auto-loading the package migrations (no published stubs) only need `composer update` + `php artisan migrate`.

### Fixed

- **The user model mapping can no longer resolve a tests-only class, and `larabill.user_model` is honoured as its fallback (AID-553).** `ModelMappingService::getModelClass('user')` silently defaulted to `AichaDigital\Larabill\Tests\Models\User` — an autoload-dev class that never autoloads in production — whenever `larabill.models.user` did not resolve, ignoring the documented `larabill.user_model` key. Resolution is now a chain: `larabill.models.user` (explicit override) → `larabill.user_model` → a loud `RuntimeException` naming the keys to set. **Behaviour change:** installs where neither key points to an existing class fail loudly instead of silently binding `Invoice::user()`/`billableUser()`/`UserTaxProfile` relations to a phantom model — the state that made the `creating` hook skip `customer_snapshot` generation in silence.
- **A proforma converts to a final invoice exactly once, also under concurrency (AID-554, D1).** `convertProformaToInvoice()` re-reads the proforma under `lockForUpdate()` before its idempotency check; it used to `refresh()` without a lock, so N concurrent conversions of the same proforma could all pass the check — minting duplicate final invoices on a warm series control, or crashing N−1 callers with a raw `DeadlockException` on the numbering first-use (the nested transaction voids the AID-390 retry). The winner creates; losers now receive the already-created invoice. Public signature intact. Fork-based proof in `tests/Concurrency/ProformaConversionConcurrencyTest.php`, both flavours demonstrated against the unlocked code.
- **A converted invoice can navigate back to its proforma (AID-555, D2).** `invoices.proforma_id` — the column the `proforma()` relation reads — was never written by any real flow; only the inverse mirror (`converted_invoice_id`) was persisted, so the invoice→proforma direction was born broken. `convertProformaToInvoice()` now writes the canonical link, and a **data migration** (`backfill_invoice_proforma_link`) completes it on already-converted pairs from the mirror, without touching consumer-written links. Upgrade: re-run `larabill:install` (publishes only the new migration) + `php artisan migrate`.
- **Converting a proforma carries the customer's accepted figures and the full line, verbatim (AID-557 D4 + AID-556 D3).** The conversion rebuilt each line from 4 fields and re-derived the amounts through `TaxCalculationService` against the LIVE tax catalog — a VAT change between the proforma and its conversion silently altered the final invoice (the persisted fiscal data, not just presentation: same live-vs-frozen family as AID-546/AID-328); `item_type`, `internal_code`, `unit_measure_id`, the service dates, `metadata` and the immutable `taxes_applied` snapshot were silently dropped. The line is now cloned verbatim: frozen amounts and tax breakdown copied from the proforma (ADR-001), never recalculated, and every line field preserved. Normal invoice creation keeps calculating as before.
- **Immutability now protects the lines, not only the header (AID-558, D8).** `Invoice::update()` guarded fiscal content on immutable invoices while `InvoiceItem` had no guard at all — a fiscally frozen invoice could have its lines rewritten freely. `InvoiceItem::update()` now throws on lines of an immutable invoice, same pattern as the header guard (`save()` remains the deliberate internal door). Declared limit, unchanged: raw SQL, query-builder mass updates and external writes stay outside this application-level guarantee (the DB-level half of D8 was cancelled in AID-468).
- **The operation date survives the proforma conversion, and can be set at creation (AID-559, D10).** `invoices.service_date` (RD 1619/2012 art. 6.1.f/i) existed as a column and the PDF already printed it conditionally (AID-442), but no service ever populated it — `createInvoice()`'s explicit whitelist silently dropped it even when passed. The conversion now carries the proforma's declared `service_date` verbatim, and `createInvoice()`/`createProforma()` accept it in `$invoiceData`. **Documented rule:** no source datum → `null` — a date is never invented (the PDF row simply does not print). This is not v7's materialized accrual engine.
- **Concurrent first use of a virgin series no longer crashes callers with a raw `DeadlockException` (AID-570).** The AID-390 numbering retry (`DB::transaction(..., 3)`) runs as a savepoint inside `createInvoice()`/`convertProformaToInvoice()`, and an InnoDB deadlock on the `invoice_series_control` first-use insert aborts the whole outer transaction — the inner retry could never save it, so N−1 concurrent callers died raw (e.g. every January 1st with annual reset). Both outer transactions now retry at the outermost boundary (`attempts: 3`), with the documented contract that their closures stay side-effect-free outside the database. Fork-proven: 6 concurrent `createInvoice()` on a virgin series → 5 raw deadlocks before, strict correlative 1..6 after.
- **The shipped config no longer lists `models.user`, `models.customer` or `models.customer_fiscal_data`.** The published `models.user => App\Models\User` entry shadowed `larabill.user_model`/`LARABILL_USER_MODEL` in real installs (the models-block key wins whenever its class exists); the two `customer*` entries referenced models removed by ADR-003. Already-published configs keep working — `models.user` is still honoured as an explicit override.

## [6.4.1] - 2026-07-18

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`; no `larabill:install` re-run or `migrate` needed.

### Fixed

- **The PDF prints the recipient frozen at issuance, never today's profile (AID-546).** `getClientData()` built the «FACTURAR A» block from the live `UserTaxProfile` relation — editing the client's profile after issuance rewrote the PDF of every historical invoice. It now reads the encrypted `customer_snapshot` (ADR-001), the customer half of the identity defect AID-508 fixed on the issuer side. Legacy invoices frozen before the snapshot existed fall back to the live profile, a documented best-effort limitation (mirror of the issuer path). **Behaviour change:** the VAT-exemption mention (`fiscal_data.exempt`) is frozen with the invoice too — it used to follow the live profile's `is_exempt_vat`.

## [6.4.0] - 2026-07-17

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`; no `larabill:install` re-run or `migrate` needed.

### Fixed

- **The invoice PDF is an invoice again (AID-508).** The PDF pipeline was never finished and shipped anyway: the number printed blank (`$invoice->number` does not exist, in all six templates), lines were a hardcoded stub (`Servicio 1`, quantity 1), the totals read columns that do not exist (`subtotal`/`tax_amount`/`total` → `null` → `0.00` on a €121.00 invoice), and the issuer was fantasy (`Mi Empresa`, `NIF: 12345678A`, `info@empresa.com`). Everything now comes from the real models and the frozen issuer snapshot.
- **The tax QR is no longer fabricated.** `DefaultPDFConnector` produced `QR:<hash>:<base64 of the JSON truncated to 100 bytes>` — plain text, not an image, unscannable. It is gone; the QR comes from the fiscal record (`fiscal_verification_qr`) or it is not printed. **Behaviour change:** a fiscal invoice without a fiscal record now renders **without a tax block** (before: with a fake one). Set `larabill.pdf.require_fiscal_verification_qr` to `true` to make that a hard failure instead.
- **The tax breakdown is real.** The totals block printed the first line's rate for the entire invoice with a hardcoded `21%` fallback, misreporting every mixed-rate invoice. It now prints one row per rate with its base and amount (RD 1619/2012 art. 6.1.g/h). **Behaviour change:** invoices with several rates show several rows; invoices with no taxes show none, instead of a fabricated 21 %.
- **Simplified invoices carry their QR.** `shouldIncludeQR()` excluded `SIMPLIFIED`; a simplified invoice is a fiscal document and carries its tax QR. It is now governed by document class and fiscal registration only — invoice status governs nothing.
- **The PDF stops being regenerated on every download.** The writer composed the filename from `$invoice->type` (a nonexistent column) and the reader from `getInvoiceType()`: they never matched, so `getPDFPath()` returned `null` on a file that existed.
- **The service can fail now.** Eleven guards and eight `catch` blocks turned every error into filler; a failed generation could even be retried with the fake-QR connector and reported as a success. Inner layers propagate, `PDFService` logs and translates to `['success' => false]`. **Behaviour change:** conditions that used to yield a plausible PDF now return an explicit failure.
- **Amounts no longer travel to the templates as numbers to divide there.** The service hands over exact strings; the blades do no arithmetic on money. **Behaviour change:** amounts print without a thousands separator (`1234.56`, previously `1,234.56`). Neither is the Spanish format; localisation belongs to AID-502.

### Removed

- **`getPDFUrl()` returns `null`; invoices are private.** `url('storage/invoices/<file>.pdf')` was an unauthorised public link that bypassed the consumer's policy. Delivery is the consumer's responsibility, via an authorised controller.
- **Invented contact details.** Phone, email and website did not exist in `CompanyFiscalConfig` and were invented by the stub; they no longer print.
- `larabill.pdf.fallback_to_local` (the config key and its behaviour).

### Added

- `larabill.pdf.require_fiscal_verification_qr` (default `false`) — declares whether this installation's invoices must carry the fiscal QR. It states the **document contract**, not a legal obligation: larabill does not know your taxpayer type, exclusions, elected mode or adoption date. Turn it on when you actually operate that flow. VeriFACTU calendar: 2027-01-01 (corporate income tax payers) and 2027-07-01 (rest of art. 3.1 obliged parties); the earlier period is a trial one.
- `MissingFiscalVerificationQrException` — thrown when the contract above is enabled and a fiscal invoice has no usable QR.
- `Invoice::pdfFilename()` — the single source of the PDF filename, shared by writer and reader.

### Note for consumers

`PDFConnectorInterface` remains intact and `@api`, but larabill's pipeline no longer invokes any connector: the tax QR is an effect of the fiscal record, not something the PDF fabricates. If you implemented a connector, it will no longer be called. The contradiction this exposes — a public extension point registered through an `@internal` service — is tracked separately.

## [6.3.1] - 2026-07-13

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`; no `larabill:install` re-run or `migrate` needed.

### Fixed
- **`FiscalChangeDetector` is no longer blind to in-place edits of the fiscal config rows: the frozen side of the comparison is now the persisted encrypted snapshot (ADR-001), never a live row (AID-328).** When the active `CompanyFiscalConfig`/`UserTaxProfile` row was edited in place between the proforma freeze and its conversion, the detector saw the same ID on both sides and answered "no changes" — the final invoice could silently be issued with a different fiscal identity (tax id, country code) than the frozen one, exactly the drift ADR-001 exists to block. The blindness had a second door: with a replaced row, the OLD side was read from the live (possibly edited) old row instead of the snapshot. Both detection paths now derive the frozen state from `issuer_snapshot`/`customer_snapshot`, falling back to the live rows only for a proforma frozen without snapshots — for which the same-ID answer stays "no changes" (nothing frozen to compare against; documented limitation). Return shape is unchanged; a same-ID in-place drift reports `changed = true` with `old_id === new_id` and the field-level diff against the snapshot values.

## [6.3.0] - 2026-07-12

**Ships migrations: yes** — upgrade with the standard ritual: `composer update aichadigital/larabill` + `php artisan larabill:install` (idempotent, publishes only the new migration) + `php artisan migrate`. The migration is a guarded one-way data cleanup (no schema change): it deletes only the phantom `proforma-simple` template row, and only when no override blade resolves for it.

### Added
- **COMPLIANCE — the six PDF templates print «Fecha de operación» when the operation date differs from the expedition date (AID-442).** RD 1619/2012 art. 6.1.f requires the invoice to show the date the documented operations were carried out (or the advance payment received) ONLY when it differs from the expedition date. The row prints the formatted `service_date` only when it is set and falls on a different day than `invoice_date` — with equal or missing dates every PDF renders exactly as before. The visibility rule lives in `DomPDFService::prepareTemplateData()` (new `operation_date` template key, `@internal` surface), keeping the blades dumb: no proforma special-casing in any template (the proforma date-alignment on conversion is a separate concern, tracked in AID-444). Regression dataset renders all six templates in the differing, equal-day and null scenarios.

### Fixed
- **`InvoiceTemplatesSeeder` no longer seeds the phantom «Plantilla Simple» proforma template, and a guarded data migration removes the row from existing databases (AID-450).** The seeder shipped an ACTIVE proforma template whose `template_path` (`larabill::pdf.invoice.proforma-simple`) never resolved to a blade anywhere in the package history, so any consumer selecting it crashed the render with `View [pdf.invoice.proforma-simple] not found`. The new `remove_phantom_proforma_simple_invoice_template` migration deletes that row from already-seeded databases — unless the consumer published an override blade at that path (the row is functional then, so it is kept). A new registry↔members consistency test iterates every seeded `template_path` and asserts it resolves via `View::exists()`, turning any future phantom entry into an immediate test failure (same spirit as `MigrationOrderConsistencyTest` for `$migrationOrder` ↔ stubs).

## [6.2.0] - 2026-07-12

**Ships migrations: no** — upgrade is a plain `composer update aichadigital/larabill`; no `larabill:install` re-run or `migrate` needed.

### Added
- **`MissingInvoiceOwnerException` (`@api`, AID-391)** — typed exception thrown by `EuSalesThresholdService` when an invoice reaches owner-scoped accounting without an owner (`user_id`), replacing the silent fabricated-owner fallback (see the Fixed entry below). New supported public surface: consumers can catch it explicitly; its `forInvoice()` factory carries the offending invoice's fiscal number in the message. This addition is what makes this release a minor instead of a patch.

### Fixed
- **COMPLIANCE — the six PDF templates now print `invoice_date` («Fecha de expedición»), never `created_at` (AID-439).** RD 1619/2012 art. 6.1.b (7.1.b for simplified invoices) requires the invoice to show its expedition date, which the package stores as `invoice_date` («Legal invoice date (appears on PDF)»); the templates printed `created_at`, a technical persistence timestamp that diverges on imports/restores/ahead-of-time creation. `issued_at` does not substitute either (reserved for technical chronological validation). Regression test renders every template with the three dates deliberately different and asserts only `invoice_date` appears. That test also surfaced and fixed a latent `ucfirst($invoice->status)` crash (enum cast) in `fiscal-minimal`/`fiscal-modern`/`proforma` — the same bug fixed in `fiscal.blade.php` on 2026-06-18 but never propagated to the sibling templates, which had never rendered with a real model until now. Adjacent `service_date` display (operation date when it differs) is tracked in AID-442, deliberately not bundled here.
- **The EU OSS sales threshold no longer attributes amounts to a fabricated owner nor to the wrong fiscal year (AID-391).** `EuSalesThresholdService` fell back to `config('larabill.company.id', '1')` — a key that does not exist and a value that is not a UUID — silently corrupting the threshold ledger whenever an invoice reached it without `user_id`; it now fails loud with the new typed `MissingInvoiceOwnerException`. The `fiscal_year` fallback used `date('Y')` (PHP TZ, natural year), ignoring `LARABILL_FISCAL_START_MONTH`; it now derives from `RegionalContext::getFiscalYear(now())` — the same source the numbering uses.

### Changed
- **PDF internals (AID-391):** the DomPDF rendering engine is now injectable into `PDFService` (third constructor argument; previously hard-wired, impossible to substitute in tests) and `DomPDFService::savePDF()` writes through the `File` facade (`ensureDirectoryExists` + `put`) instead of raw `mkdir`/`file_put_contents`. No behavior change; both `@internal`/additive.
- **Idiomatic cleanup (AID-391):** `uniqid()` replaced by `Str::uuid()`/`Str::random(16)` (`FakeFiscalVerification` fake ids, `CacheService` health-check key — low-entropy `uniqid()` collides); the 6 PDF templates' date fallback uses `now()->format()` instead of `date()`; `GroupedPaymentService` batches its two per-invoice queries (`Invoice::find()` per pivot row on reversal, `exists()` per invoice on registration) into single `whereIn` queries. No behavior change. The classic-accessor→`Attribute::make()` conversion listed in the ticket was deliberately REJECTED under STABILITY.md rule 1: it removes public methods from `@api` models for "cleaner API" alone, which does not qualify.

## [6.1.0] - 2026-07-11

**Ships migrations: yes** — upgrade with the standard ritual: `composer update aichadigital/larabill` + `php artisan larabill:install` (idempotent, publishes only the new migration) + `php artisan migrate`. The migration is data-safe by construction (columns only widen; no row is touched, no value can be truncated).

### Changed
- **The fiscal series width now matches the norm instead of an artificial cap (AID-429).** `invoices.prefix` and `invoice_series_control.prefix` widen from `varchar(10)` to `varchar(50)`, and `InvoiceSeriesResolver` validates against the same 50-char contract. The ceiling is derived, not invented: the AEAT VERI*FACTU schema types `NumSerieFactura` as `TextoIDFacturaType` `maxLength=60`, and larabill composes that field as `prefix . series_number` (raw unpadded correlative, worst case 10 digits), so the series literal may legitimately use up to 60 − 10 = 50 characters. The old 10-char cap rejected legitimate per-installation series names (e.g. `RECT-CASTRIS`). MySQL width proof added to the fresh-install integration test.
- **STABILITY.md rule 2 generalized:** the versioned upgrade ritual (idempotent `larabill:install` re-run + `migrate`, upgrade-path test, explicit CHANGELOG upgrade note) is now stated for EVERY release that ships migrations — major or minor — with the minor-eligibility criterion spelled out (additive or provably data-safe DDL only). This release is the first minor exercising that path under the stability contract.

## [6.0.0] - 2026-07-11

### Removed
- **BREAKING (AID-423) — `BillingService` removed.** The class was `@deprecated` since v4.1.0 (AID-390) and survived v5.0.0 only as an adapted caller. Migrate to `InvoiceService::createInvoice()` (fiscal snapshots, ADR-003 `billable_user_id`, `InvoiceNumberingService` numbering) — see **UPGRADE-6.0.md** for the 1:1 mapping. No schema or data change: this release ships **zero migrations**.
- **BREAKING (AID-423) — the `user_id` compatibility shims of `UserTaxProfile` removed** (deprecated aliases from the ADR-003→ADR-004 owner rename): `user()` relation (use `owner()`), `user_id` attribute accessor/mutator (use `owner_user_id`), `UserTaxProfile::getActiveForUser()` (use `getActiveForOwner()`), `UserTaxProfile::getValidForUserAt()` (use `getValidForOwnerAt()`), `UserTaxProfile::createForUser()` (use `createForOwner()`), and the `forUser()` scope (use `forOwner()`).
- **BREAKING (AID-423) — the deprecated aliases of `HasUserRelationships` removed:** `taxProfiles()` (use `ownedTaxProfiles()`), `activeTaxProfile()` (use the `currentTaxProfile()` relation) and the `withActiveTaxProfile()` scope (use `withCurrentTaxProfile()`).
- `UserTaxProfileFactory::forUser()` (use `forOwner()`; the factory is `@internal` surface).
- `RecurringBillingService::getServicesDueForBilling()` — dead `protected` method on a `final` class with zero callers (not consumer-reachable; listed for completeness).

### Added
- **`STABILITY.md` — the package's stability contract, effective from v6.0.0.** larabill is closed as a stable product: breaking changes only enter with a qualified, documented usage imperative; every future major must be auto-upgradeable from the previous one (data-aware migrations + idempotent `larabill:install` re-run + upgrade-path test, per AID-398); new deprecations live through at least one full major before removal. v6.0.0 removes the last known deprecated surface — after it the roadmap carries **no known breaking change**.

### Tests
- **`LarabillInstallCommandTest` no longer publishes stubs into the shared testbench skeleton `database_path` (AID-419).** The install test now redirects `database_path()` to a per-test temp dir (`app()->useDatabasePath()`), the same isolation the MySQL install path already uses (`InstallCommandMysqlTestCase`, AID-287). Fixes a pre-existing `pest --parallel` race: `larabill:install` published its stubs into the physically shared `vendor/orchestra/testbench-core/laravel/database/migrations/` dir and deleted them in teardown, so a concurrent worker running `RefreshDatabase` could `require()` a migration file mid-write/mid-delete and throw `FileNotFoundException` on a rotating victim test (~1 in 2-3 local `composer test-parallel` runs; CI unaffected — it runs `pest --ci` sequentially). No package surface, schema or runtime change.

## [5.0.0] - 2026-07-11

### Changed
- **BREAKING (AID-307) — invoice uniqueness now hangs from the real fiscal SERIES, not the fiscal type.** The `invoices` unique index moves from `(serie, series_number, fiscal_year)` to `(prefix, serie, series_number, fiscal_year)`. Before this release the `serie` column held the fiscal TYPE (`InvoiceSerieType`), so two real series of the same type collided (`FAC-2026-000001` and `ARB-2026-000001` both reduced to `serie='1'`). The real fiscal series lives in `prefix`, which now scopes uniqueness, the numbering counter's continuity seed, and the AEAT `NumSerieFactura` series component. See **UPGRADE-5.0.md** — the migration is DDL-only (superset key, no rows touched) and re-running `larabill:install` publishes only the new migration.
- **BREAKING (AID-307) — `VerifactuAdapter` sends the real series (`invoices.prefix`) as the AEAT series**, not the int-backed `InvoiceSerieType` value. The fiscal type still travels separately as `TipoFactura` (F1/F2/R1). Invoices emitted before the upgrade are immutable in AEAT and are not retro-altered; only future emissions carry the corrected series. The rectified-invoice reference in `FacturasRectificadas` uses the same real series.
- README schema-upgrade policy note rewritten (AID-398, «stable versions = respect for data»): in-place upgrades are supported and documented — `composer update` + idempotent `larabill:install` re-run (publishes only the NEW migrations, never overwrites the consumer's config) + `migrate`. The previous note recommending fresh installs / `migrate:fresh` across versions is retired; every schema-touching release ships a data-aware migration (see the AID-390 backfill as the canonical example).

### Added
- **`InvoiceSeriesResolver` (AID-307)** — the single source of truth for the fiscal series, resolving a type to its series through one cascade (explicit caller request → `config('larabill.invoice_numbering.series.{type}')` → legacy `invoice_prefix`/`proforma_prefix` → the enum default). A consumer runs multiple series for the same fiscal type (RD 1619/2012 art. 6) by passing `invoiceData['series']`. Backward compatible: a v4 consumer that upgrades without re-publishing its config keeps resolving `INVOICE→FAC` / `PROFORMA→PRO`. The additive `invoice_numbering.series` config map declares the per-type defaults. Mid-year series changes are supported and transparent to Verifactu — the AEAT hash chain is global per obligated party, never per series.
- **Full `@api`/`@internal` surface taxonomy (AID-413, boundary spec §3 / AID-407):** every classlike under `src/` (123) now declares its band with exactly one class-level tag — 84 `@api` (Models, Enums, Concerns, ValueObjects, Contracts, Exceptions, Events, Actions, DTOs, Console, Facade, 13 domain Services, `MigrationHelper`, `TaxRatesSeeder`) and 39 `@internal` (integrity/PDF/mapping/cache internals, listeners, notifications, provider, factories, remaining seeders). Enforced in CI by `SurfaceTaxonomyTest` (missing or conflicting tags fail; the seven amber method-level `@api` tags are asserted too). Criteria and the when-in-doubt-internal principle documented in `docs/api-surface.md`. The README no longer instructs seeding the non-existent `TaxCategoriesSeeder`.
- **Package-side contract enforcement (AID-412, consumer↔package boundary spec §4.2 / AID-407):** a golden-master snapshot of the public surface (table, columns, declared casts, relations, scopes, method signatures with `@api`/`@deprecated`/static flags) of the seven contract models (`Invoice`, `CompanyFiscalConfig`, `UserTaxProfile`, `Article`, `ArticlePrice`, `InvoiceSeriesControl`, `EuSalesThreshold`) now fails CI whenever the surface drifts from the committed snapshots. The only sanctioned regeneration path is `bin/sync-contract-snapshots`, which refuses to proceed while the CHANGELOG `[Unreleased]` section is empty; regeneration is forbidden in CI. The seven amber-band model operations (`Invoice::makeImmutable()`/`snapshotFiscalConfigs()`, `CompanyFiscalConfig::getValidAt()`/`createNew()`, `InvoiceSeriesControl::getNextNumber()`, `Article::getDefaultPrice()`, `UserTaxProfile::createForOwner()`) are tagged `@api`.
- **Shipped-migration immutability + upgrade-path tests (AID-398 "stable versions = respect for data"):** `tests/Contract/release-migration-manifest.json` records every migration shipped in the latest release (name + sha256, flagging which existed in the upgrade base). A file-level test fails CI if any shipped migration is renamed, edited or deleted, and a MySQL-gated test (`tests/Integration/UpgradePath/`) upgrades a populated previous-release database to HEAD, asserting zero data loss, numbering continuity and post-upgrade invoice issuance. `bin/tag-release` now runs the contract preflight and refreshes the manifest (via the new `bin/sync-upgrade-manifest`) before creating the tag.

## [4.1.0] - 2026-07-10

### Fixed
- **All live emission paths now derive their numbering from `InvoiceNumberingService`** (AID-390 PR2) — `fiscal_number`, `prefix`, `series_number` and `fiscal_year` come atomically from the SAME `InvoiceNumber`, on the global issuer scope. This retires two broken generators: `InvoiceService` produced `fiscal_number` with `rand(1, 9999)` (non-correlative, collision-prone, and inconsistent with its own `prefix` column), and `BillingService` used a non-atomic cache counter that reset on `cache:clear`. `RecurringBillingService` drops its private MAX+1 variant.
- Continuity seed: when a series control is created for the first time, its counter starts from the highest `series_number` already issued for that serie + fiscal year, so databases with invoices emitted by the legacy paths never reuse a number (a gap is acceptable; a duplicate never is).
- `InvoiceNumberingService` is now race-safe on the FIRST use of a series (AID-390 PR1): the creation of the `invoice_series_control` row recovers from the unique-constraint race (catch + locked re-read) and the numbering transaction retries on gap-lock deadlocks. Before, two concurrent first emitters could fork the correlative sequence.
- The issuer scope of a series is exact and never NULL: a `null` scope is normalized to the `InvoiceSeriesControl::GLOBAL_SCOPE` sentinel (`00000000-0000-0000-0000-000000000000`), so the `unique(prefix, serie, fiscal_year, user_id)` index always applies — NULL values never collide in MySQL/SQLite unique indexes. A new data migration collapses pre-existing duplicate NULL-scope controls (keeping the highest counter, so no issued number is ever reused) and backfills the sentinel.

### Deprecated
- `BillingService` as a whole (superseded by `InvoiceService` + `InvoiceNumberingService`; it now delegates its numbering but is removal-targeted for the AID-307 breaking major). The README quick-start now documents `InvoiceService`.

### Removed
- `BillingService::generateInvoiceNumber()` / `getSequenceNumber()` (cache-counter numbering, deprecated since 2026-02-15 with removal target v0.7.0), the duplicated `getTempSeriesNumber()` in `BillingService` and `InvoiceService`, and the dead float-typed `BillingService::calculateSubtotal()`.

### Changed
- **Behavior:** a user-scoped `generateNumber()` call no longer falls back to the global series control (`whereNull()->orWhere()` retired): global and user-scoped sequences are fully independent. The scope parameter is the ISSUER, never the billed customer (ADR-003).
- `InvoiceNumberingService` reads/writes `invoice_series_control` through the `InvoiceSeriesControl` model (casts and events restored) instead of raw `DB::table()`.

### Tests
- Fork-based concurrency proof (`tests/Concurrency/InvoiceNumberingConcurrencyTest.php`, gated `RUN_CONCURRENCY_IT=1` + MySQL): 6 OS processes on a non-existent series converge to ONE control and a strict 1..N sequence; steady-state increments continue without duplicates. Sensitivity verified: the test FAILS against the pre-hardening implementation.

## [4.0.2] - 2026-07-04

### Fixed
- `UPGRADE-4.0.md` reflects the hardened lararoi v1.0.4 preflight (AID-325): the legacy `vat_verifications` self-heal now demands DOUBLE proof (physical index fingerprint + larabill ledger row — a ledger row alone never costs a table), the abort path documents the operator escape hatch (`LARAROI_ASSUME_LEGACY_VAT_TABLE` / `lararoi.upgrade.assume_legacy_vat_table`, one deploy only, after verification), and a pre-migrate `mysqldump` export of the legacy cache is now an explicit step — its rows may hold residual evidence value (raw VIES responses) and the drop is one-way.

### Changed
- `aichadigital/lararoi` constraint raised to `^1.0.4` so the double-proof preflight is guaranteed.

## [4.0.1] - 2026-07-04

### Fixed
- `UPGRADE-4.0.md` now ships in the dist (AID-324): moved from `docs/` — which `.gitattributes` export-ignores — to the repo root, so consumers actually receive the upgrade guide the README and CHANGELOG point to.
- The guide gains an "Existing databases coming from 3.x" section: the legacy `vat_verifications` table self-heals through lararoi's ledger-proven preflight migration (>= 1.0.3); the inert `roi_queries` / `user_roi_verifications` leftovers get documented cleanup SQL.

### Changed
- `aichadigital/lararoi` constraint raised to `^1.0.3` so the upgrade preflight is guaranteed present.

## [4.0.0] - 2026-07-03

> ⚠️ **BREAKING RELEASE.** larabill no longer ships its own VAT/ROI verification
> layer — that domain now lives entirely in the `aichadigital/lararoi` package.
> If your app imported `VatVerificationService` / the `VatVerification` model, or
> read the `vat_verifications` / `roi_queries` / `user_roi_verifications` tables,
> you must migrate — see **[UPGRADE-4.0.md](UPGRADE-4.0.md)**. Consumers
> that bill through the `is_roi_taxed` flag (the normal path) are unaffected.

### Added

- **Thin VAT/NIF verification bridge (AID-309).** New `AichaDigital\Larabill\Actions\VerifyVatNumber`
  action exposes a single named seam — `VerifyVatNumber::run($vatNumber, $countryCode)` —
  that delegates verbatim to `lararoi`'s `VatVerificationServiceInterface` and returns
  its canonical result array unchanged. Pass the VAT number **without** the country
  prefix. No tracking, no input normalization, no output mapping. The bridge is **not**
  wired into invoice issuance: reverse charge is still decided by the `is_roi_taxed`
  flag, never by a live lookup.

### Changed

- **Activated the `aichadigital/lararoi` dependency (`^0.5` → `^1.0`) (AID-309).** The
  dependency was declared but never imported; larabill now consumes lararoi's stable
  v1.0 contract through the bridge above. lararoi is the single owner of the
  intra-community VAT/NIF verification domain; larabill is a consumer.
- **`lararoi` adds an `ext-soap` platform requirement** (its VIES SOAP provider). The
  consumer environment / CI must have the SOAP extension enabled.

### Removed

- **BREAKING: removed larabill's duplicated VAT/ROI verification layer (AID-309).**
  Deleted the models `VatVerification`, `RoiQuery`, `UserRoiVerification`; the services
  `VatVerificationService`, `RoiVerificationService`, `VatApiIntegrationService`; the
  tables `vat_verifications`, `roi_queries`, `user_roi_verifications` (migrations +
  stubs, with their `$migrationOrder` entries); the orphaned ROI cache surface in
  `CacheService`; and the unused `RoiVerificationService` injection in `BillingService`.
  This code duplicated the domain that now lives in `lararoi` and was never wired into
  billing. The `LARABILL_ABSTRACTAPI_KEY` / `LARABILL_APILAYER_KEY` /
  `LARABILL_VAT_PREFERRED_API` / `LARABILL_VAT_CACHE_DAYS` config keys are gone —
  provider/cache configuration now lives in lararoi (`lararoi-config`). Consumers that
  imported these classes or relied on the `vat_verifications` table must switch to the
  `VerifyVatNumber` bridge and lararoi's schema.

### Fixed

- **`isReverseCharge()` no longer returns `null` for an in-memory invoice with
  `is_roi_taxed` unset (AID-294).** Both `DomPDFService::isReverseCharge()` and
  `Invoice::isReverseCharge()` returned the `is_roi_taxed` column directly under a
  `: bool` return type. The column is `boolean default(false)` in the schema, but
  Eloquent skips the boolean cast on an absent key, so a fresh in-memory `Invoice`
  (never persisted, attribute unset) yielded `null` and raised
  `TypeError: Return value must be of type bool, null returned` — surfaced when
  generating a PDF for an invoice built without an explicit `is_roi_taxed`. Both
  methods now cast to `(bool)`, degrading a missing flag to a domestic (non-ROI)
  invoice and matching the sibling `isExemptInvoice()`. The robustness lives in
  the package; consumers no longer need to pre-fill the column.

## [3.1.3] - 2026-06-30

### Removed

- **Removed the dead `AeatInvoiceValidator` (AID-280).** The class was never wired
  (no service-provider registration, zero references in `src/` or tests), broken
  at the root (it dereferenced a non-existent `Invoice::taxProfile` relation, so
  `validate()` always returned invalid), and duplicated the live, wired
  `InvoiceVerifactuService::validateForVerifactu()`. **Internal cleanup, not a
  functional breaking change** — the class was unusable and undocumented. Also
  drops its two `phpstan.neon.dist` ignore paths and its `phpstan-baseline.neon`
  entry (no longer reachable).

## [3.1.2] - 2026-06-29

### Changed

- **PHPStan raised to level 8 — max meaningful level (AID-281).** Final step of
  the 6→7→8 climb. The 7→8 delta was 20 errors (`method.nonObject`,
  `return.type`, `argument.type`, `property.nonObject`) — the read-side
  nullsafety level. Fixed with real null guards, **no new ignores**: a
  non-nullable `FiscalChangeDetector` property in `InvoiceService` (was
  nullable-but-always-initialised); guards for nullable `next_billing_date` /
  `customer` (`RecurringBillingService`) and `effective_price` /
  `cancellation_type` (`ServiceLifecycleService`); `fresh() ?? $this` for fluent
  methods returning `static|null` (`CountryVatRate`, `InvoiceService`); a
  `Carbon::create()` null-assert helper in `RegionalContext` plus guards in
  `EuSalesThreshold` / `ArticleServiceStatus`; and an `items` `@param` shape
  aligned with `createInvoiceItem`. **larabill is now PHPStan level 8.**
- **PHPStan raised to level 7 (AID-279).** Second of three steps toward level 8.
  Fixed the 41-error delta with real type fixes rather than blanket ignores:
  `JSON_THROW_ON_ERROR` on `json_encode()` feeding `Crypt::encryptString()`
  (`Invoice`, `InvoiceService`, `DefaultPDFConnector`); `Closure`-typed cache
  callbacks in `CacheService`; narrowed `Model::find()` calls that widened to
  `Model|Collection` (`BillingService`, `GroupedPaymentService`,
  `TaxCalculationService`); a typed query-object shape in
  `InvoiceNumberingService` (plus a not-null guard so `createSeriesControl()`
  cannot return null); `wherePivot()` for a pivot-column filter; `->get()` before
  `pluck()` on aggregate aliases; explicit `string` casts for UUID ids and CLI
  options; and removed two phantom non-column keys (`tax_amount`, `metadata`)
  from `Invoice::create()` array literals. Two scoped, documented
  `@phpstan-ignore` remain: an Eloquent JSON-path `where()` (×2) and a
  pre-existing `AeatInvoiceValidator` debt (its `taxProfile` relation does not
  exist on `Invoice` — tracked as a follow-up).
- **PHPStan raised to level 6 (AID-277).** Added precise type annotations across
  `src/` — Eloquent relation generics (`HasMany<…, $this>`, `BelongsTo<…, $this>`),
  iterable value types, and missing return/parameter types — with no logic changes.
  First of three steps toward level 8 (6 → 7 → 8). One scoped, documented `ignoreError`
  covers a larastan limitation propagating the generic `CacheService` wrapper's type
  through `Cache::remember()`/`rememberForever()` (the public `callable` signature is
  kept; not a real type hole).

## [3.1.1] - 2026-06-28

### Changed

- **Grouped payments money columns are now `bigInteger` (AID-272).**
  `grouped_payments.amount` (the aggregate of N settled invoice totals) and
  `grouped_payment_invoice.applied_amount` move from `integer` to `bigInteger`.
  As a signed `integer` the aggregate capped at €21,474,836.47 (base-100); summing
  many invoices can plausibly approach that, so the aggregate columns get 64-bit
  headroom. Schema-only change applied in the create migrations (dev-main has no
  upgrade promise — fresh installs are born in `bigint`); the model API is
  unchanged (`FixedDecimalCast` works over the unscaled integer). `invoices.*`
  money columns stay `integer` — the cosmetic money-column unification remains out
  of scope (as noted for v2.0.0).

## [3.1.0] - 2026-06-28

### Added

- **Grouped payments (AID-30).** `GroupedPaymentService::register()` settles a set
  of issued invoices in one posted, idempotent payment; `reverse()` undoes it and
  restores each invoice's prior collection state. Idempotency (D2): replaying a key
  returns the same posted payment, while reusing a key with a different payload — or
  one already spent by a reversal — throws `IdempotencyConflictException`. Currency
  is validated (D3) against each invoice's effective fiscal config. New
  `grouped_payments` and `grouped_payment_invoice` tables (UUID v7 char(36) ids,
  base-100 integer money, `unique(grouped_payment_id, invoice_id)` and a
  NULL-permissive `unique(active_invoice_id)`). Settle and reverse are permitted on
  immutable invoices through dedicated collection-state methods (D1) without
  weakening the `Invoice::update()` immutability guard. Includes MySQL integration
  tests for the column types and unique constraints.

## [3.0.0] - 2026-06-26

**v3.0.0** — completes the "no decimals / no float in rate systems" program
(AID-237 → AID-240 → AID-242 → **AID-246**). The two large VAT rate models
(`VatCategory`, `CountryVatRate`) now expose `FixedDecimal` instead of their
legacy base-100 `int`/`float` API, the last blocker for the 3.0.0 tag. No schema
change: the columns were already `integer`/`json` base-100.

### Changed (BREAKING — VAT rate models, AID-246)

- `VatCategory::vat_rate` is now `FixedDecimal:2` (was a base-100 `int`). The
  statics `getVatRate()`, `getStandardRate()`, `getReducedRate()`,
  `getSuperReducedRate()` and the instance `getRate()` return `?FixedDecimal`.
  `findByRate(string, float)` takes the percentage and converts internally.
- `CountryVatRate::standard_rate` is now `FixedDecimal:2` (was a base-100 `int`).
  `reduced_rates` stays a raw base-100 integer JSON map; the semantic getters
  (`getRateForCategory()`, `getReducedRate()`, `getReducedRates()`,
  `getStandardRate()`, `getDefaultRateForCountry()`, `getAllRates()['standard']`)
  return `FixedDecimal`. `setReducedRate(string, FixedDecimal)` now takes a
  `FixedDecimal`.
- Removed the manual percentage/base-100 converters from both models
  (`percentageToBase100`, `base100ToPercentage`, `getVatRateAsPercentage`,
  `setVatRateFromPercentage`, `getStandardRateAsPercentage`,
  `setStandardRateFromPercentage`, `getRateForCategoryAsPercentage`,
  `getReducedRatesAsPercentages`, `getReducedRateAsPercentage`,
  `setReducedRateFromPercentage`): the `FixedDecimal:2` value already *is* the
  percentage.
- Range scopes/finders (`scopeByRate`, `findByStandardRateRange`,
  `findSimilarRates`) keep their `float` percentage signatures and convert
  internally to the stored base-100 integer for the WHERE.
- `VatCategory::isExempt()` now uses `vat_rate->isZero()` (fixing a latent
  `=== 0.0` comparison that never matched an integer column), and
  `DestinationVatService::getDestinationVatRate()` now returns the correct
  percentage on every branch (the `standard_rate`/`getRateForCategory` branches
  previously leaked the base-100 integer, e.g. `2100` instead of `21.0`).
- See `docs/upgrade-3.0-vat-rate-fixeddecimal.md`.

### Changed (BREAKING — Commission)

- `Commission::min_amount`/`max_amount` (renamed from `min_amount_base100`/
  `max_amount_base100`) are now `FixedDecimal:2` instead of plain base-100
  integers. `calculateAmount()` compares against them via `unscaledValue()`.
- Removed `Commission::rate_base100` (column + cast + fillable): it duplicated
  `rate`, which has been `FixedDecimal` since 2.0.0 and is the value
  `calculateAmount()` actually uses.

### Fixed (schema hygiene)

- Removed the orphan `tax_group_id` from `InvoiceItem::$fillable`: the table has
  no such column (it is a transient input resolved by `TaxCalculationService`),
  so a mass-assignment was silently dropped.

### Added

- `tests/Integration/Mysql/FillableSchemaConsistencyTest`: a MySQL guardrail that
  fails when a core model declares a `$fillable` column that does not exist in
  its table. Carries a documented allow-list of pre-existing `Invoice` orphans
  (`user_tax_info_encrypted`, `customer_data`, `fiscal_data`, `vat_verification`,
  residue of the ADR-003 refactor) tracked as a separate follow-up; the list may
  only shrink.

### Removed (BREAKING — AID-244)

- Removed the `CompanyConfig` model and its test: dead, table-less legacy of the
  ADR-001/003 refactor to `CompanyFiscalConfig`. It had no migration, no install
  order entry and zero consumers across the umbrella (including `larabill-filament`),
  so it was never functional. Consumers must use `CompanyFiscalConfig`.

### Fixed (latent fiscal/PDF bugs — AID-245)

- The four orphan `Invoice::$fillable` keys flagged by the AID-242 guardrail
  (`user_tax_info_encrypted`, `customer_data`, `fiscal_data`, `vat_verification`)
  were not just dead fillable: code read them, and because the columns never
  existed the reads always returned `null`. Removed them from `$fillable`/casts
  and fixed every reader to use the real ADR-003 sources:
  - **`EuSalesThresholdService::isEuSale()`** read `user_tax_info_encrypted` →
    always `null` → **every sale was treated as non-EU and the OSS/EU threshold
    never moved**. Now reads `Invoice::userTaxProfile->country_code`.
  - **`DomPDFService::isReverseCharge()`** read `fiscal_data['reverse_charge']` →
    always `false`. Now returns `Invoice::is_roi_taxed`.
  - **`DomPDFService::isExemptInvoice()`** read `fiscal_data['exempt']` → always
    `false`. Now reads `userTaxProfile->is_exempt_vat`.
  - **`DomPDFService::getClientData()`** returned hard-coded placeholder data
    behind a check on the always-null orphan. Now builds the client block from
    the `userTaxProfile` snapshot.
  - `DefaultPDFConnector` QR and `BillingService` no longer reference the orphans.
- The guardrail allow-list is now empty (a regression test covers the EU-threshold
  fix; the PDF flags are covered via reflection).
- **Reverse-charge / exempt PDF templates now render.** Fixing `isReverseCharge()`/
  `isExemptInvoice()` finally routes ROI / exempt invoices to
  `reverse-charge.blade.php` / `exempt.blade.php`, which had never rendered and
  still carried the `ucfirst($invoice->status)` enum bug (fixed in `fiscal.blade.php`
  back in 0.11.2) — now use `$invoice->status->label()`. Render-smoke tests added.

### Notes

- Still on the legacy base-100 API by design (deferred): `VatCategory.vat_rate`,
  `CountryVatRate.{standard_rate,reduced_rates}` (rate refactor — own PR, AID-246) and
  `TaxRate.rate` (base-10000 fiscal core — excluded).

## [2.0.0] - 2026-06-23

> **Note:** No `v2.0.0` git tag or GitHub release was ever cut. The work below
> shipped to Packagist under **[3.0.0]** (tags jump `v1.0.0` → `v3.0.0`); this
> section is retained for changelog continuity. Treat `[3.0.0]` as the release
> that delivered it.

Closes the **"no decimals in the database"** rule for the parallel money/rate
systems that 1.0.0 (`FixedDecimal` migration, AID-237) left untouched. Two real
`decimal` columns owned by the package are migrated to `integer` base-100 minor
units, and `EuSalesThreshold` moves from a `float` euro API to `FixedDecimal`.
This is a **breaking change** for `EuSalesThreshold` consumers. See
`docs/upgrade-2.0-eu-sales-thresholds.md`. Scope is deliberately limited to the
real violations (AID-240 plan, option C); the cosmetic unification of the
already-integer rate systems (`vat_categories`, `country_vat_rates`,
`commissions.*_base100`, `tax_rates`) is a separate follow-up.

### Changed (BREAKING — `EuSalesThreshold`)

- `total_amount` and `threshold_amount` now expose an immutable `FixedDecimal:2`
  instead of a `float`. Reading returns `FixedDecimal`; convert at the boundary
  with `->unscaledValue()` (base-100 cents), `->toDecimalString()`, or
  `->toFloat()` (lossy, display only).
- `breakdown_by_country` is now a JSON map of **integer cents per country**
  (`{"DE": 200000}` = €2,000.00), previously a map of euro floats. Per-country
  getters (`getSalesAmountByCountry()`, `getSalesForCountry()`) return
  `FixedDecimal`; the raw attribute stays integer cents.
- Mutators now require a `FixedDecimal`: `addAmount()`, `addSalesAmount()` and
  `addSalesForCountry()` take a `FixedDecimal` instead of a `float`.
- Aggregate getters expose `FixedDecimal`: `getThresholdStatistics()['total_sales_amount']`,
  `getTopCountriesBySales()[]['amount']`, `getSalesGrowthByCompany()` amounts,
  `getRemainingThresholdAmount()`, `calculateTotal()`,
  `EuSalesThresholdService::getThresholdStatus()['current_amount'|'threshold']`,
  and `EuSalesThresholdService::recalculateEuSales()`.
- Removed the float helper surface from `EuSalesThreshold`: `amountToBase100()`,
  `base100ToAmount()`, `getTotalAmountAsAmount()`, `getThresholdAmountAsAmount()`,
  `setTotalAmountFromAmount()`, `setThresholdAmountFromAmount()`.

### Changed (database — DB-only, no data migration)

- `commissions.rate`: `decimal(8,4)` → `integer`. The cast was already
  `FixedDecimalCast:2` (1.0.0); the column now matches it, removing the
  `9999.9999` overflow ceiling on fixed commissions above €99.99.
- `eu_sales_thresholds.total_amount` / `threshold_amount`: `decimal(15,2)` →
  `integer` base-100 minor units.
- `config('larabill.destination_vat.default_threshold')`: `10000.0` (euros) →
  `1000000` (base-100 minor units).

### Fixed

- **Euro-vs-cents threshold bug**: the legacy model fed `total_amount` in cents
  (from `taxable_amount->unscaledValue()`) but seeded `threshold_amount` from a
  euro-denominated config default, so ~€80 of sales falsely tripped a €10,000
  threshold. With both sides in base-100 minor units the comparison is correct;
  covered by a regression test.

### Verification

- MySQL integration test asserts `commissions.rate`,
  `eu_sales_thresholds.total_amount` and `threshold_amount` report `int`
  (`information_schema`), never `decimal`.

## [1.0.0] - 2026-06-22

Adopts lara100 v2.0.0's `FixedDecimal` value object for every monetary model
attribute. This is a **breaking change** for consumers and marks larabill's public
API as stable (1.0). See `docs/ADR-009-fixeddecimal-money-type.md` and
`docs/upgrade-1.0-fixeddecimal.md`.

### Changed (BREAKING)

- Monetary model attributes now expose an immutable `FixedDecimal` instead of a
  plain integer. Affected (8 models / 13 attributes): `Article::cost_price`,
  `ArticlePrice::price`, `ArticleOverride::custom_price`,
  `ArticleServiceStatus::effective_price`,
  `InvoiceItem::{quantity, unit_price, taxable_amount, total_tax_amount, total_amount}`,
  `Invoice::{taxable_amount, total_tax_amount, total_amount}`, `Commission::rate`,
  `TaxCategory::default_rate`.
- Reading one of these returns `FixedDecimal` (or `null`). Convert at the boundary:
  `->unscaledValue()` for the base-100 integer cents (the pre-1.0 value),
  `->toDecimalString()` for an exact decimal string, `->toFloat()` for a float
  (lossy — display only).
- Assigning one of these now requires a `FixedDecimal`; assigning a scalar throws
  `InvalidFixedDecimal`. Build with `FixedDecimal::ofUnscaled($cents, 2)`,
  `::ofDecimalString('12.34')`, or `::ofFloat(12.34, 2)`.
- Null semantics: `Base100Int` coerced `null → 0`; `FixedDecimalCast` preserves
  `null`. Only `Article::cost_price` is nullable among the migrated columns.
- **Database storage is unchanged**: columns remain `integer` storing the same
  base-100 cents. No column migration and no data migration are required.

### Fixed (EU/Spain rounding)

- The per-line taxable amount (`quantity × unit_price`) now settles to the cent
  with **HalfUp** (round half away from zero), per EU/Spain accounting rules,
  instead of truncating toward zero. This changes the computed amount by at most
  one cent on lines whose `quantity × unit_price` produced a fractional cent
  (e.g. 1.50 × €12.33 = €18.4950 → **€18.50**, previously €18.49). Tax amounts were
  already HalfUp and are unchanged.

### Dependencies

- `aichadigital/lara100`: `^1.2` → `^2.0`.

### Notes

- Out of scope (still raw base-100/base-10000 integers, by design): the parallel
  systems in `EuSalesThreshold`, `CompanyConfig`, `CountryVatRate`, `VatCategory`,
  and `Commission::{rate_base100, min_amount_base100, max_amount_base100}`.

## [0.12.1] - 2026-06-21

### Fixed

- `VerifactuAdapter::toVerifactuInvoice()` emitted `serie` as a raw int (from the
  int-backed `InvoiceSerieType` enum), which broke `VerifactuInvoice::getSerie()`
  (typed `?string`) with a `TypeError` during XML build — so no larabill invoice
  could be registered/submitted end-to-end. The serie is now cast to a string.
  Surfaced by the AID-136 consumer sandbox; same class of latent defect as the
  AID-129 recipient bug (the adapter → verifactu → XML path had never been
  exercised end-to-end).

### Documentation

- Backfilled release notes for two changes that shipped in **0.12.0** without an
  entry (the AID-136 work landed in the same tag and crowded them out):
  - **Legal retention contract (AID-221).** `Invoice` and `UserTaxProfile`
    implement `AichaDigital\LaraPrivacyCore\Contracts\LegallyRetainable`, exposing
    `retainedUntil(): ?DateTimeInterface` — the fiscal/accounting retention hold
    the privacy layer reads to block/restrict a record while it is legally kept.
    A fiscal invoice is held until the fiscal-year-end of its `invoice_date` plus
    `larabill.retention.fiscal_years` (default 6 — Código de Comercio art. 30); a
    proforma carries no hold. A `UserTaxProfile` is held for the latest hold among
    its invoices, computed even when the profile is soft-deleted. Adds the
    `aichadigital/lara-privacy-core: ^1.0` dependency.
  - **Immutable fiscal snapshots survive soft-delete (AID-222).**
    `Invoice::userTaxProfile()` and `Invoice::companyFiscalConfig()` now use
    `withTrashed()`, so soft-deleting a referenced `UserTaxProfile` /
    `CompanyFiscalConfig` no longer makes an already-issued invoice lose its
    historical fiscal identity — which had broken Verifactu validation with
    "Invoice must have a tax profile".

## [0.12.0] - 2026-06-21

### Added

- Intra-EU services support (AID-136). `VerifactuAdapter::toVerifactuBreakdowns()`
  now emits a single **N2** ("no sujeta por reglas de localización") breakdown for
  cross-border EU B2B service invoices to a VAT-registered customer, and
  `toVerifactuInvoice()` identifies foreign recipients through **IDOtro**
  (`recipient_nif = null`; `recipient_id_type` `02` for a valid NIF-IVA, `04`
  otherwise) instead of misemitting a foreign VAT as a Spanish `<NIF>` (AEAT rule
  1100). The N2 predicate is read solely from the immutable issuer/customer
  snapshots (both EU, issuer ≠ customer, customer VAT-registered), never from live
  `CompanyFiscalConfig::getActive()`.

### Changed

- Requires `aichadigital/lara-verifactu: ^1.0.0-rc2` (N2 + IDOtro emission,
  `InvoiceBreakdownContract::getCalificacion()`, `calificacion` column).
- `InvoiceVerifactuService::registerInvoice()` builds the full payload (invoice +
  breakdowns) and persists inside a transaction, so a guard rejection rolls back
  cleanly instead of leaving an orphan `VerifactuInvoice` row that would block the
  retry via `isRegistered()`.

### Removed

- `VerifactuAdapter` no longer emits the `operation_key` or `simplified` fields
  (both dropped from the lara-verifactu invoice model in 1.0); the
  `mapOperationKey()` helper was removed.

### Guards (fail-loud — out of scope for AID-136)

- Intra-EU **goods** (E5, art. 25), **OSS/IOSS** (régimen 17) B2C sales, N2 lines
  carrying real VAT (rule 1237), and incomplete reverse-charge invoices are
  rejected with a `ValidationException` rather than silently mapped to S1/E1.

## [0.11.2] - 2026-06-18

### Fixed

- Fiscal PDF: the Veri*Factu QR emitted by lara-verifactu as an `<svg>` root
  preceded by an XML declaration (`<?xml …?>`) was misclassified — neither the
  bare `<svg` nor the PNG data-URI branch matched — and dumped as **escaped
  text** instead of an image. A leading XML declaration is now stripped before
  SVG detection, so the persisted QR renders inline.
- `DomPDFService::renderTemplate()` swallowed any view render error and returned
  a plausible **mock invoice** (`TEST-001`), masking real failures. It now
  returns the mock only when no view layer is booted (pure-unit context); a
  genuine render failure is logged with invoice context and rethrown.
- `PDFService::generatePDF()` now throws instead of reporting `success: true`
  when the underlying render failed.

### Changed

- Fiscal PDF template renders the invoice status via the `InvoiceStatus::label()`
  accessor (was `ucfirst()` on the enum) and shows the Veri*Factu AEAT legend for
  fiscal-verification QRs.
- Tests: replaced the unit-only `FiscalQrRenderingTest` (synthetic object, string
  status, bare `<svg>`) with `FiscalPdfRealRouteTest`, which drives the
  production path (real `Invoice` + enum casts + XML-preamble QR) through
  `fiscalVerificationQrResult → prepareTemplateData → renderTemplate`.

## [0.11.1] - 2026-06-18

### Changed

- CI: refreshed pinned action SHAs (`shivammathur/setup-php`,
  `codecov/codecov-action`, the `mysql:9` service image — #33). No runtime
  code changes.

### Fixed

- Release hygiene: `v0.11.0` was tagged on a commit that predated the CI
  dependency bump (#33), so the published tag sat off the `main` history.
  `v0.11.1` re-tags from `main` to realign the release. The distributed
  Composer payload is identical to `v0.11.0`.

## [0.11.0] - 2026-06-17

### Added

- Larabill now syncs asynchronous lara-verifactu registration results back onto
  the source invoice, including the AEAT registry number, QR, hash, verification
  timestamp, and provider metadata.
- Fiscal PDFs can render the persisted Veri*Factu QR as SVG or PNG and include
  the AEAT verification URL when lara-verifactu provides it.

### Changed

- Immutable invoices now allow post-issue updates only for fiscal verification
  fields, so asynchronous AEAT registration data can be persisted without
  reopening invoice content for mutation.

## [0.10.0] - 2026-06-11

### Changed

- **lara-verifactu constraint raised to `^0.10`** (rectificative invoice
  support); `dev-main` branch-alias moved to `0.10.x-dev`.
- `VerifactuAdapter` rectification mapping (AID-135):
  - `rectification_type` now emits the AEAT `ClaveTipoRectificativaType`
    code `'I'` (incremental, por diferencias) instead of the invoice-type
    code `'R1'` that leaked into the field.
  - `metadata['rectified_invoices']` carries the rectified invoice
    reference (serie+series_number and issue date) consumed by
    lara-verifactu 0.10 to emit the AEAT `FacturasRectificadas` block.

## [0.9.4] - 2026-06-11

### Fixed

- `TaxCalculationService::calculateForInvoiceItem()` was a stub (the tax
  lookup was commented out as TODO): it always returned zero tax and no
  `taxes_applied`, so `InvoiceService::createInvoice()` produced invoices
  without VAT — and, downstream, incorrect exempt Verifactu breakdowns.
  It now resolves the tax group (explicit `tax_group_id` wins, otherwise
  the article's) and delegates to the configured strategy (AID-138).
- `InvoiceService::createInvoiceItem()` now persists the immutable
  `taxes_applied` snapshot and the item's `article_id`, and forwards an
  optional per-item `tax_group_id` override.
- `VatCalculationStrategy` emits integer tax amounts (base-100 invariant);
  it previously leaked floats from `round()` into `total_tax_amount` and
  the `taxes_applied` snapshot.

### Added

- Tests: tax resolution from article, explicit override, tax-free fallback,
  and the `InvoiceService::createInvoice` end-to-end regression asserting
  VAT totals and the persisted `taxes_applied` snapshot.

## [0.9.3] - 2026-06-11

### Fixed

- `VerifactuAdapter` classified invoices as F2 (simplified) by amount
  (< 400) regardless of recipient data. AEAT validation 1190 rejects F2
  records carrying a `Destinatarios` block, so any invoice with an
  identified recipient submitted as F2 was refused by the sandbox. The
  rule is now recipient-driven: identified recipient → F1 regardless of
  amount; F2 reserved for invoices without recipient data. Found during
  the AID-129 high-volume sandbox testing from Castris.

## [0.9.2] - 2026-06-11

### Fixed

- `InvoiceVerifactuService::validateForVerifactu()` resolved the non-existent
  `taxProfile` relation (the model defines `userTaxProfile`), so every invoice
  failed validation with "Invoice must have a tax profile" regardless of its
  data. Caught by the Castris consumer integration tests (AID-129); a
  regression test for the fully-valid invoice case is now part of the suite.

## [0.9.1] - 2026-06-11

Identical content to the intended 0.9.0 release. The `v0.9.0` tag was pushed by
mistake against the pre-merge `main` (0.8.4 content) and the repository tag
rules forbid deleting it — do not use `v0.9.0`; Composer resolves `^0.9` to
this release.

### Changed

- **lara-verifactu constraint raised to `^0.9`** (sandbox-validated beta). The verifactu
  bridge now targets the 0.9 schema and API; `dev-main` branch-alias moved to `0.9.x-dev`.
- `VerifactuAdapter::toVerifactuInvoice()` updated to the 0.9 native invoice schema:
  - Emits the consolidated `issue_datetime` (from `issued_at`, falling back to
    `invoice_date`) instead of the removed `issue_date`/`issue_time` pair.
  - Maps ROI-taxed invoices to operation key `04` (reverse charge) — `09` does not exist
    in `OperationTypeEnum` 0.9 and made the model cast throw.
  - No longer eager-loads the `customer`/`customerFiscalData` relations removed by
    ADR-003 (was throwing `RelationNotFoundException` at runtime).
- `VerifactuAdapter::toVerifactuBreakdown(InvoiceItem)` (one row per line item) replaced
  by `VerifactuAdapter::toVerifactuBreakdowns(Invoice)`: AEAT Desglose rows grouped by
  tax rate, with non-taxed items merged into a single exempt row, matching the 0.9
  breakdown schema (`tax_type`/`tax_rate`/`base_amount`/`tax_amount`/`exempt`).
- `InvoiceVerifactuService::createBreakdowns()` persists the grouped rows.

### Added

- Test coverage for the verifactu bridge (17 tests): adapter payload contract asserted
  against the native 0.9 `fillable` (anti-drift guard), base-100 conversions, F1/F2/R1
  mapping, ROI reverse charge, tax-rate grouping, exempt aggregation, and the service
  registration round-trip.

### Known limitations

- Reverse-charge (S2) and not-subject (N1/N2) operation qualifications are not emitted
  by lara-verifactu's XmlBuilder yet; ROI invoices currently produce an exempt breakdown
  row. To be revisited during the high-volume sandbox testing phase (AID-129).

## [0.8.4] - 2026-06-06

### Fixed

- Reconciled the six core tables whose published `.php.stub` had drifted structurally from
  their development `.php` — dev/tests validated a schema the installer did not ship:
  - `company_fiscal_configs` — the stub created a stale `fiscal_settings` table (dropped by
    a later migration), leaving consumers without the table the model needs.
  - `tax_rates` — the stub stored `rate` as `decimal(5,4)`, breaking the base-100 integer
    invariant; restored to the int base-100 schema.
  - `invoice_items` — the stub used the pre-v0.3.3 single-tax columns
    (`tax_rate`/`tax_category_id`/`tax_amount`); restored to the immutable tax snapshot
    (`total_tax_amount`/`taxes_applied`).
  - `company_template_settings` — the stub used `string` columns instead of the
    tinyint-backed enums.
  - `invoices` — restored the missing `billable_user_id` index.
  - `article_prices` — comment alignment.

### Added

- `bin/sync-migration-stubs` — internal script that regenerates every `.php.stub` from its
  timestamped `.php` source. The `.php.stub` is now a derived artifact, never hand-edited.
- `docs/ADR-007-stub-derived-from-php.md` — records the decision: the timestamped `.php` is
  the single source of truth; the published `.php.stub` is a byte-identical derived artifact.

### Changed

- `MigrationOrderConsistencyTest` now enforces byte-for-byte identity between each
  `.php.stub` and its `.php` (`LARABILL_KNOWN_SCHEMA_DIVERGENCES` is empty, no longer a
  frozen skip-list). Any drift fails CI with an actionable message: run `bin/sync-migration-stubs`.
- Documentation: removed stale "Filament 4" references (the package is framework-agnostic)
  and corrected residual `int|uuid|ulid` agnostic wording to UUID-first (ADR-006) across
  `CLAUDE.md`, `AGENTS.md`, and `CONTRIBUTING.md`.

## [0.8.3] - 2026-06-05

### Fixed

- Added the missing dedicated `.php.stub` for the `add_article_id_to_invoice_items_table`
  migration introduced in v0.8.2 (the install command had been resolving it through the
  timestamped-`.php` fallback). Also normalized five pre-existing migrations that were
  likewise missing their `.php.stub` (`create_tax_groups_table`,
  `create_tax_group_tax_rate_table`, `create_commissions_table`,
  `add_converted_fields_to_invoices_table`, `make_articles_translatable`).
  `LarabillInstallCommand::$migrationOrder` now maps 1:1 to dedicated stubs.

### Added

- `tests/Unit/Console/MigrationOrderConsistencyTest.php` — CI guardrail enforcing the
  migration contract: every `$migrationOrder` entry must have a dedicated `.php.stub`,
  no orphan stubs, and no new structural drift between a table's `.php` and `.php.stub`.
- `AGENTS.md` — cross-agent hard-rules anchor (read by Codex/Cursor/etc.) centered on the
  migration contract and UUID-first invariants.

### Changed

- Removed internal/exploratory documentation (analyses, work orders, AI-agent context,
  operational notes, internal plans) from the distributed package. Only stable reference
  docs remain in `docs/`: `ARCHITECTURE.md`, `QUEUE_AND_RECURRING_BILLING.md`,
  `TAX_RATES_MIGRATION_GUIDE.md`, `setup-uuid.md`, and ADR-003/004/006.

### Known issues

- Six core tables have a development `.php` migration that diverges structurally from
  their published `.php.stub`. The new guardrail freezes this set so it can only shrink;
  reconciliation is tracked for a dedicated ADR.

## [0.8.2] - 2026-06-05

### Fixed

- Corrected `ArticleServiceStatus` enum property docs for `status` and
  `cancellation_type` so Larastan sees the casted enum types.
- Allowed `InvoiceNumberingService::generateNumber()` to accept UUID string
  user IDs.
- Added generic `Builder<static>` PHPDocs to `UserTaxProfile` scopes so chained
  scope calls keep the concrete model type.
- Added nullable `invoice_items.article_id` migration support for the existing
  `InvoiceItem::$article_id` contract.
- Removed an unreachable duplicate return from `Invoice::items()` and restored
  the malformed `InvoiceItem::invoice()` PHPDoc.

### Added

- Added `Invoice::isDraft()`.
- Added `Article::invoiceItems()`.
- Added `UserTaxProfile::invoices()`.

### Changed

- Updated the Composer `dev-main` branch alias to the `0.8.x-dev` series.

## [0.8.1] - 2026-06-04

### Fixed

- `InvoiceSeriesControlFactory` defaulted `number_format` to lowercase
  `{{prefix}}-{{year}}-{{number}}`, but `InvoiceNumberingService::formatNumber()`
  only substitutes UPPERCASE placeholders — a factory-created series emitted
  literal `{{prefix}}...` as the invoice number. Aligned the factory default to
  `{{PREFIX}}-{{YEAR}}-{{NUMBER}}` (matching the service, the column default and
  the documented convention). Added a regression test.

## [0.8.0] - 2026-05-10

### Breaking changes — UUID-first

This release retires the public pretension of supporting `int`/`uuid`/`ulid`
for the consumer's `users.id` and adopts **UUID v7 char(36) as the sole
contract** (ADR-006). `dev-main` did not promise upgrade across versions, so
no migration path is provided — consumers must already be on UUID or convert
before installing v0.8.0.

### Removed

- **Config**: `larabill.user_id_type` (and the `LARABILL_USER_ID_TYPE` env var
  it read) is gone from `config/larabill.php`. Setting it in `.env` now has
  no effect.
- **Helper**: `MigrationHelper::getUserIdType()`, `detectUserIdType()`,
  `getIdTypeDescription()`, `isSupportedIdType()`. The helper is reduced to
  `userIdColumn()` + `agnosticIdColumn()`, both emitting UUID v7 char(36)
  unconditionally.
- **Command**: `larabill:detect-user-id` (`DetectUserIdTypeCommand`) deleted.
- **CLI flag**: `larabill:install --user-id-type=` removed.
- **Tests**: `MigrationHelperEnhancedTest`, `DetectUserIdTypeCommandTest`, and
  the `->with(['int','uuid','ulid'])` matrix of `FreshInstallUserIdTypeTest`
  (renamed to `FreshInstallTest.php` with a single UUID case).

### Changed

- **Install command**: `larabill:install` runs a UUID-only preflight check on
  `users.id`. Aborts with an actionable message pointing to
  `docs/setup-uuid.md` and `docs/ADR-006-uuid-first-no-agnostic.md` if the
  column is not UUID-compatible.
- **Tests fixtures (Camino B)**: every hardcoded `'user_id' => 1`,
  `'user-123'`, `'company-123'`, etc. has been replaced by the deterministic
  UUID v7 constants `TestCase::USER_UUID_1/2/3`. Test migrations for `users`
  and `test_users` now use `$table->uuid('id')->primary()`. `TestUser` and
  `Tests\Models\User` use `HasUuids`. A new
  `tests/Database/Factories/UserFactory.php` binds the UUID-keyed test User
  model to factory creation.
- **DTO**: `AuditEntry::$userId` is now `?string` (was `?int`).
- **Docs**: README, SCHEMA_REQUIREMENTS, CONTRIBUTING, `.claude/CRITICAL_RULES`,
  `docs/AGENT_CONTEXT`, and CLAUDE.md rewritten as UUID-first; the prior
  `int|uuid|ulid` agnostic narrative is removed. `setup-uuid.md` is the new
  canonical onboarding guide for consumer apps.
- **Test infrastructure**: `tests/TestCase` now forces `cache.default = array`
  to keep `Cache::flush()` stable when tests run in arbitrary order against
  SQLite in-memory.

### Added

- **ADR**: `docs/ADR-006-uuid-first-no-agnostic.md` — canonical rationale for
  retiring agnosticism. Referenced by `~/development/packages/aichadigital/STANDARDS.md`
  STD-001.
- **SPEC**: `docs/2026-05-10-spec-uuid-first-implementation.md` — the
  implementation plan executed in this release.
- **Setup guide**: `docs/setup-uuid.md` — consumer-facing 4-step guide from
  `laravel new` to `larabill:install`.
- **SUPERSEDED banner** on `docs/2026-05-09-fresh-install-agnostic-mysql.md`,
  preserved as a record of the intermediate `int|uuid|ulid` MySQL contract
  that bridged v0.7.4 and v0.8.0.

### Migration guide

Larabill `dev-main` does not promise schema upgrades. To move an installation
to v0.8.0:

1. Ensure your `users.id` is UUID v7 char(36) and your User model uses
   `HasUuids`. Follow `docs/setup-uuid.md`.
2. Drop the database and reinstall: `php artisan migrate:fresh && php artisan larabill:install`.

If your app is already on UUID (the only configuration ever exercised in
production), the upgrade is a no-op other than removing
`LARABILL_USER_ID_TYPE` from `.env` (its value is now ignored).

## [0.7.4] - 2026-05-09

### Added

- **Tests**: New `tests/Integration/Mysql/` suite covering the agnostic fresh-install contract on real MySQL 8 — one Pest test with dataset `[int, uuid, ulid]` verifies that the full migration set runs cleanly via `artisan migrate`, that agnostic `customer_id` and `user_id` columns reflect the configured type (`bigint` / `char(36)` / `char(26)`), that composite UNIQUE indexes are preserved with `customer_id` at position 0, and that uniqueness is actively enforced after install
- **Tests**: `MysqlIntegrationTestCase` opt-in harness — extends `Orchestra\Testbench\TestCase` directly, requires `LARABILL_TEST_MYSQL_*` env vars, marks tests as `skipped` with an actionable message when not configured, and uses `SET FOREIGN_KEY_CHECKS=0` for FK-safe drops
- **CI**: New `mysql-integration` job (PHP 8.3 + Laravel 12 + MySQL 8 service container) running only the new MySQL suite — the existing 4-job SQLite matrix is untouched
- **Docs**: `docs/2026-05-09-fresh-install-agnostic-mysql.md` formalising the contract `dev-main` actually promises — fresh install agnostic on MySQL for `int`/`uuid`/`ulid`. Schema upgrades across `dev-main` versions are explicitly NOT promised at this stage (use `migrate:fresh`)
- **Docs**: `CONTRIBUTING.md` section explaining how to run the MySQL suite locally with Docker

### Removed

- **Migrations**: Deleted `database/migrations/2026_05_08_000001_repair_article_customer_id_columns.php` and its stub `repair_article_customer_id_columns.php.stub`. Retired the `'032'` entry in `LarabillInstallCommand::$migrationOrder`. The migration was best-effort with no test coverage and communicated an upgrade promise that pre-v1.0 `dev-main` does not assume

### Changed

- **Pest config**: `tests/Pest.php` binds `MysqlIntegrationTestCase` to `Integration/Mysql/` and restricts the global `TestCase + RefreshDatabase` binding to explicit paths (Pest cannot rebind a folder once a subpath is bound)
- **Docs**: `docs/2026-05-09-blocker-upgrade-test-customer-id-bigint-to-uuid.md` marked SUPERSEDED with banner pointing to the new fresh-install doc; preserved as a record of the corrected reframe
- **Docs**: `docs/AGENT_CONTEXT.md` "Known Active Blocker" section replaced by "Active Contract" describing what the package now demonstrates
- **Docs**: `CLAUDE.md` repo entry-point: required reading reordered, anti-patterns updated (no `repair_*` migrations without tests; SQLite suite does NOT prove agnostic schema), "Estado actual" reflects the reframe

## [0.6.1] - 2026-02-16

### Fixed

- **Config**: `config/larabill.php` referenced test User model (`Tests\Models\User`) instead of `App\Models\User` in published config
- **Config**: Added top-level `user_model` config key — all code reads `config('larabill.user_model')` but the key was never defined in config (worked only via fallback)
- **InvoiceSeriesControl**: Wrong fallback for `user_model` config pointed to test class
- **Migrations**: Applied Pint formatting and added 3 missing `.php.stub` files for alteration migrations
- **Install command**: Removed 6 ghost entries from `$migrationOrder` that referenced non-existent stubs

### Changed

- **Migrations**: Converted 6 stub-only migrations to timestamped `.php` files for auto-loading in development

### Added

- **Tests**: MigrationHelper unit tests covering uuid, int, and ulid ID types
- **Docs**: Updated CONTRIBUTING.md and SCHEMA_REQUIREMENTS.md with migration pattern rules

## [0.6.0] - 2026-02-15

### Added

- **InvoiceNumber Value Object**: New VO for type-safe invoice number handling
- **InvoiceNumberingService**: Returns `InvoiceNumber` VO instead of raw strings
- **LegalEntityTypesSeeder**: Added `is_company` field support

### Changed

- **ADR-004**: Renamed `user_id` to `owner_user_id` in `user_tax_profiles` table
- **Install command**: Respect config priority and prevent migration duplicates (#12)
- **Migrations**: Use `MigrationHelper` for `billable_user_id` column

### Deprecated

- **BillingService**: Legacy numbering methods deprecated, removal target v0.7.0

### Removed

- **Filament dependency**: Package is now fully framework-agnostic (no Filament coupling)

### Documentation

- Added CONTRIBUTING.md with migration pattern standards
- Updated SCHEMA_REQUIREMENTS.md to version 2.1

## [0.5.0] - 2026-02-01

### Breaking Changes

- **ADR-001**: CompanyFiscalConfig replaces FiscalSettings — complete fiscal model refactor
- **ADR-002**: Migrated from binary UUID to string UUID v7 (native Laravel `Str::orderedUuid()`)
- **ADR-003**: Customer/User unification — `CustomerFiscalData` merged into `UserTaxProfile`
- **All enums**: Migrated from string-backed to int-backed, removed MySQL `enum()` usage

### Added

- **ADR-001**: `CompanyFiscalConfig` and `CustomerFiscalData` fiscal models with temporal validity
- **ADR-003**: `FiscalIntegrityChecker` service for fiscal change detection during proforma conversion
- **Article pricing**: Frequency-based pricing system (monthly, quarterly, annual, one-time)
- **Translatable articles**: Name and description fields support `spatie/laravel-translatable`
- **HasUserRelation trait**: UUID binary + Filament compatibility for user relationships
- **VatVerification**: Added `verified_at` field and soft deletes
- **Base100Int**: Migrated all monetary values to base-100 integer storage via `lara100` package
- **Verifactu integration**: Adapter services and VAT validation methods
- **Invoice methods**: `calculateTotals()` and tax validation
- **Install UX**: Improved `larabill:install` experience for production environments

### Fixed

- Migration ordering for foreign keys (invoices FK extracted to separate migration)
- Duplicate columns in incremental migrations
- Agnostic `user_id` types via `MigrationHelper::userIdColumn()` in all migrations
- CI compatibility for migration auto-loading

### Testing

- 953 tests passing (2754 assertions)
- Test coverage increased from 50.3% to 53.9%
- Comprehensive ADR-001 fiscal model tests

## [0.4.0-alpha] - 2025-01-17 (WIP)

### 🚀 **MAJOR REFACTOR**: Agnostic Billable Entity System

This is a **breaking change** release that fundamentally restructures the billing system to be agnostic to the billable entity, replacing the rigid User coupling with a flexible Customer entity.

---

### 🔥 **BREAKING CHANGES**

#### 1. **Customer Entity Replaces User Coupling**
- **Old**: Invoices were tightly coupled to `User` model
- **New**: Invoices are issued to `Customer` entities

**Migration Required**:
```bash
php artisan larabill:migrate-to-v040
```

#### 2. **New Core Tables**
- `legal_entity_types` - Flexible entity types (person, company, public entity)
- `issuer_config` - Singleton issuer configuration
- `issuer_tax_profiles` - Historical issuer fiscal data
- `customers` - Billable entities (replaces direct User link)
- `customer_tax_profiles` - Historical customer fiscal data  
- `commissions` - Multi-level commission system

#### 3. **Invoice Schema Changes**
- Added: `customer_id` (replaces various user fields)
- Added: `issuer_snapshot` (encrypted issuer fiscal data)
- Added: `customer_snapshot` (encrypted customer fiscal data)
- Added: `fiscal_snapshot` (encrypted tax context)
- Added: `fiscal_verification_id`, `fiscal_verification_qr`, `fiscal_verification_hash`
- Added: `converted_invoice_id` (for proforma conversion tracking)
- Added: `is_immutable` (locks proforma after conversion)

---

### ✨ **Added**

#### **Core Architecture**

**Single Issuer Model**  
Only one entity issues invoices (your company). Supports:
- Historical tracking of issuer identity changes
- Audit trail for legal name, tax ID changes
- Singleton pattern for active issuer configuration

**Agnostic Customer Entity**  
Flexible billable entity supporting:
- `relationship_type`: self, self_company, client, other
- Multiple fiscal identities per User
- Any legal entity type (person, company, public entity)

**Immutable Invoice Snapshots**  
Encrypted JSON snapshots capturing fiscal context at invoice time:
- Issuer fiscal data (legal name, tax ID, address)
- Customer fiscal data (name, tax ID, ROI verification)
- Tax context (rates, thresholds, ROI status, OSS)

#### **Models**

**New Models**:
- `LegalEntityType` - Flexible entity types with fiscal requirements
- `IssuerConfig` - Singleton issuer configuration
- `IssuerTaxProfile` - Historical issuer fiscal profiles
- `Customer` - Agnostic billable entity (replaces rigid User coupling)
- `CustomerTaxProfile` - Historical customer fiscal profiles
- `Commission` - Multi-level commission system

**Model Features**:
- Full Eloquent relationships
- Soft deletes support
- Comprehensive scopes (active, by type, by level)
- Factory support for testing

#### **Services**

**InvoiceService** (Refactored):
- `createInvoice()` - Creates invoice with encrypted snapshots
- `createProforma()` - Creates proforma invoice
- `convertProformaToInvoice()` - Converts proforma to final invoice with locking
- `createInvoiceItem()` - Creates invoice items with tax calculation
- `verifyInvoiceFiscally()` - Triggers fiscal verification via contract

**CommissionCalculationService** (New):
- Multi-level commission support (global, product group, product)
- Priority system (product > group > global)
- Date range validation
- Percentage and fixed amount types

**TaxCalculationService** (Updated):
- Integration with Customer and IssuerConfig context
- Support for encrypted snapshots

#### **Contracts & Testing**

**FiscalVerificationContract**:
- Interface for fiscal verification integrations
- Allows external packages (lara-verifactu, etc.) to implement
- Decoupled from core billing logic

**FakeFiscalVerification**:
- Test double for fiscal verification
- No external dependencies required for testing

#### **Migrations**

**New Migrations**:
- `2025_01_25_000001_create_legal_entity_types_table`
- `2025_01_25_000002_create_issuer_config_table`
- `2025_01_25_000003_create_issuer_tax_profiles_table`
- `2025_01_25_000004_create_customers_table`
- `2025_01_25_000005_create_customer_tax_profiles_table`
- `2025_01_25_000006_create_commissions_table`
- `2025_01_25_000007_add_v040_fields_to_invoices_table`

---

### 🔧 **Fixed**

#### **Migration System**
- Fixed duplicate index creation in `customers` table
- Resolved "index already exists" error via TDD approach
- Unified migration loading in tests
- Cleaned duplicate migrations from test directory

#### **PHPStan**
- Fixed covariance errors in factories
- Added missing PHPDoc properties
- Corrected Faker method calls

#### **CI/CD**
- Added VCS repositories for private packages (lara-verifactu, lararoi)
- Fixed Composer installation in GitHub Actions

#### **Enums**
- Added `PENDING` and `CONVERTED` statuses to `InvoiceStatus`

---

### 📚 **Documentation**

**New Documents**:
- `REFACTOR_ARQUITECTÓNICO-LARABILL-v0.4.0.md` - Architecture specification
- `REFACTOR_V040_PROGRESS.md` - Implementation progress
- `TAX_SYSTEM_ANALYSIS_AND_RECOMMENDATIONS.md` - Tax system analysis

**Updated**:
- README (pending)
- CHANGELOG (this file)

---

### 🧪 **Testing**

**Test Suite Status**: 640/913 tests passing (70%)

**New Tests** (55 total):
- Model tests (34): Customer, IssuerConfig, Commission, etc.
- Service tests (16): InvoiceService, CommissionCalculationService
- Integration tests (5): Complete billing flows

---

### 🎯 **Migration Guide**

#### **For Package Users**

1. **Update composer.json**:
```bash
composer require aichadigital/larabill:^0.4.0-alpha
```

2. **Run migrations**:
```bash
php artisan migrate
```

3. **Seed initial data**:
```bash
php artisan db:seed --class=LarabillSeeder
```

4. **Migrate existing data** (if upgrading):
```bash
php artisan larabill:migrate-to-v040
```

5. **Update code**:
- Replace `Invoice::create(['user_id' => ...])` with `Invoice::create(['customer_id' => ...])`
- Create `Customer` entities for your users
- Update fiscal verification integration (if using lara-verifactu)

---

### ⚠️ **Deprecations**

The following will be removed in v1.0.0:
- Direct `user_id` on invoices (use `customer_id`)
- Old `UserTaxProfile` model (use `CustomerTaxProfile`)

---

### 🚀 **Roadmap**

**v0.4.1**:
- Complete service implementation
- Fix remaining test failures

**v0.5.0**:
- Production-ready
- Complete documentation
- Migration command

**v1.0.0**:
- Stable API
- Remove deprecations
- Full Laravel 12 support

---

## [0.3.4] - 2025-01-13

### 🎯 Tax Rates System Refactor

#### Changed
- **Unified Tax Rates Migration**: Eliminated duplicate `tax_rates` migration for clarity and consistency
  - Removed: `2024_12_01_000006_create_tax_rates_table.php` (conflicting duplicate)
  - Enhanced: `2024_12_01_000000_create_tax_rates_table.php` with new features
  - **Action Required**: Users who published migrations must delete the duplicate (see migration guide)

#### Added
- **SoftDeletes Support**: Tax rates now use Laravel's native soft deletion
  - `deleted_at` column for "deleting" rates without losing historical data
  - Automatic filtering of deleted rates in queries
  - Easy restoration with `restore()` method
  - **Breaking**: Replaces custom `is_active` field with Laravel standard
- **Special Conditions (JSON)**: New metadata field for complex tax rules
  - Perfect for Spanish special territories (Canarias, Ceuta, Melilla)
  - Stores exemptions, territory types, special notes
  - Flexible JSON structure for any custom metadata
- **Enhanced Territory Support**: Better handling of Spanish special tax territories
  - Canary Islands (IC): IGIC tax system (7% / 3%)
  - Ceuta (CE): IPSI tax system (0% for digital services)
  - Melilla (ML): IPSI tax system (0% for digital services)
  - Full metadata in `special_conditions` field

#### Improved
- **TaxRatesSeeder**: Completely refactored for consistency
  - Now uses unified structure: `name`, `rate`, `region`, `type`, `special_conditions`
  - Comprehensive EU countries coverage (10 countries)
  - Spanish special territories with full metadata
  - Removed incompatible `country_code`, `tax_name` structure
- **TaxRate Model**: Enhanced with new features
  - Added `SoftDeletes` trait
  - New `special_conditions` cast to array
  - Updated PHPDoc with `deleted_at` property
- **TaxRateFactory**: New helper method
  - `withSpecialConditions(array $conditions)` state for testing
  - Default `special_conditions => null` in definition
- **Test Coverage**: Migration tests updated
  - Test database migration synchronized with main migration
  - All 856 tests passing (100%)

#### Documentation
- **New Guide**: `docs/TAX_RATES_MIGRATION_GUIDE.md`
  - Complete migration instructions for existing users
  - SoftDeletes usage examples
  - Special conditions examples (Canarias, Ceuta, Melilla)
  - Troubleshooting section
- **Comprehensive Analysis**: `docs/TAX_SYSTEM_ANALYSIS_AND_RECOMMENDATIONS.md`
  - 1,500+ lines of technical analysis
  - Comparison of old vs new structure
  - Spanish/EU requirements analysis
  - Decision matrix and recommendations

#### Migration Guide for Users
**If you haven't published migrations**: Nothing to do, just update the package.

**If you published migrations (v0.3.3 or earlier)**:
1. Delete duplicate: `rm database/migrations/*000006_create_tax_rates_table.php`
2. For production with data: Create ALTER TABLE migration to add new columns
3. For development: Use `migrate:fresh`

See `docs/TAX_RATES_MIGRATION_GUIDE.md` for detailed instructions.

---

## [0.3.0] - 2025-01-13

### Breaking Changes

- **User ID Agnostic Architecture**: All foreign key references to `User` model now support multiple ID types
  - Migrations no longer hardcode `unsignedBigInteger` for `user_id` columns
  - Package now supports: `int`, `uuid`, `uuid_binary`, `ulid`, `ulid_binary`
  - **Action Required**: Run `php artisan larabill:detect-user-id` before migrating
  - **Migration**: Existing installations with `int` user IDs work without changes (default)
  - **Breaking**: If using custom user ID types, must configure `LARABILL_USER_ID_TYPE` in `.env`

### Added

- **MigrationHelper**: New helper class for agnostic user ID column creation
  - `MigrationHelper::userIdColumn()` - Adds user_id with auto-detected type
  - `MigrationHelper::detectUserIdType()` - Auto-detects User model ID type from database
  - `MigrationHelper::getUserIdType()` - Gets configured or detected ID type
  - Supports MySQL, PostgreSQL, and SQLite
- **Detection Command**: New `larabill:detect-user-id` Artisan command
  - Auto-detects User model ID type from existing database
  - Displays detected type with detailed description
  - Can automatically update `.env` file with `--update-env` flag
  - Validates configuration and provides manual instructions
- **Configuration**: New `user_id_type` config option in `config/larabill.php`
  - Environment variable: `LARABILL_USER_ID_TYPE`
  - Default: `int` (standard Laravel)
  - Supports: `int`, `uuid`, `uuid_binary`, `ulid`, `ulid_binary`

### Changed

- **All Migrations Updated**: Now use `MigrationHelper::userIdColumn()` instead of hardcoded types
  - `create_invoices_table.php`
  - `create_user_tax_infos_table.php`
  - `create_company_fiscal_configs_table.php`
  - `create_company_template_settings_table.php`
  - Migration stubs updated
- **Removed Duplicate Indexes**: `user_id` index now added automatically by MigrationHelper
- **Documentation**: Added comprehensive docs for User ID type configuration

### Removed

- **Incomplete PDF tests**: Removed 2 empty/skipped PDF generation tests
  - Removed `InvoiceIntegrationTest::can generate PDF for invoice`
  - Removed `InvoiceManagementFeatureTest::can generate PDF for invoices`
  - **Justification**: Empty tests that duplicated existing unit test coverage
  - **Coverage maintained**: Full PDF testing in `PDFServiceTest` and `DomPDFServiceTest` (16 tests)

### Migration Guide for 0.3.0

#### For New Installations

```bash
# 1. Auto-detect your User ID type
php artisan larabill:detect-user-id --update-env

# 2. Run migrations
php artisan migrate
```

#### For Existing Installations with Integer User IDs

No changes needed! Default is `int`.

#### For Projects with UUID/ULID User IDs

```bash
# Before migrating Larabill tables
php artisan larabill:detect-user-id --update-env

# Or manually add to .env:
LARABILL_USER_ID_TYPE=uuid_binary  # or uuid, ulid, ulid_binary
```

#### Supported User ID Types

| Type | Description | Database Column | Use Case |
|------|-------------|-----------------|----------|
| `int` | Standard Laravel | `unsignedBigInteger` | Default, most common |
| `uuid` | UUID string | `char(36)` | Human-readable UUIDs |
| `uuid_binary` | UUID binary | `binary(16)` | Most efficient UUID (recommended) |
| `ulid` | ULID string | `char(26)` | Sortable, human-readable |
| `ulid_binary` | ULID binary | `binary(26)` | Sortable, efficient |

### Testing

- ✅ All 453 tests passing
- ✅ 0 PHPStan errors (level 6)
- ✅ 100% code style compliance (Pint)
- ✅ Auto-detection tested on MySQL, PostgreSQL, SQLite

## [0.2.0] - 2025-01-13

### Breaking Changes

- **Removed deprecated `CompanyConfigService`**: All functionality has been migrated to `FiscalSettings` model
  - Use `FiscalSettings::getOrCreateForUser()` instead of `CompanyConfigService::getCurrentConfig()`
  - Use `FiscalSettings` model methods directly instead of service methods
- **Removed deprecated methods from `VatVerification` model**:
  - Removed `findByVatNumber()` - use `whereVatCode()` scope instead
  - Removed `findByVatNumberAndCountry()` - use `findByVatCodeAndCountry()` instead

### Added

- **Binary UUID Relationship Support**: Implemented `BinaryUuidBuilder` to enable full Eloquent relationship support when using `EfficientUuid` cast
  - Custom query builder automatically converts UUID strings to binary in WHERE and WHERE IN clauses
  - Fixes relationships (`belongsTo`, `hasMany`) for models using binary UUID storage
  - Zero performance penalty for non-UUID queries
  - Applied to `Invoice` and `InvoiceItem` models
- **Auto-apply Destination VAT**: `FiscalSettings::checkThreshold()` now automatically enables `apply_destination_iva` when threshold is exceeded and `auto_apply_destination` is true

### Changed

- **Migration**: `invoice_items.invoice_id` column changed from `uuid()` (char 36) to `binary(16)` for consistency with `Invoice` model's binary UUID storage
- **Enhanced `FiscalSettings` model**:
  - Added `incrementEuSales()` method for updating EU sales amounts
  - Improved `checkThreshold()` to auto-enable destination VAT when configured
- **Refactored Integration Tests**: All tests in `VatSystemIntegrationTest` now use `FiscalSettings` directly instead of deprecated service

### Fixed

- **UUID Binary Relationships**: Fixed `Invoice` ↔ `InvoiceItem` relationship queries when using binary UUID storage
- **EU Sales Threshold**: Fixed auto-application of destination VAT when threshold is exceeded

### Removed

- `CompanyConfigService` class and all its methods
- `CompanyConfigServiceTest` test file
- Deprecated `findByVatNumber()` and `findByVatNumberAndCountry()` methods from `VatVerification`

### Testing

- ✅ All 453 tests passing
- ✅ 0 PHPStan errors (level 6)
- ✅ 100% code style compliance (Pint)
- ✅ Binary UUID relationships fully tested and working

### Migration Guide

If you were using `CompanyConfigService`:

```php
// ❌ Old (deprecated)
$config = app(CompanyConfigService::class)->getCurrentConfig();

// ✅ New
$config = FiscalSettings::getOrCreateForUser($userId, $fiscalYear);
```

If you were using deprecated `VatVerification` methods:

```php
// ❌ Old
$verification = VatVerification::findByVatNumberAndCountry($vat, $country);

// ✅ New
$verification = VatVerification::findByVatCodeAndCountry($vat, $country);
```

For Binary UUID relationships, add to your models:

```php
use AichaDigital\Larabill\Database\Query\BinaryUuidBuilder;

public function newEloquentBuilder($query)
{
    return new BinaryUuidBuilder($query);
}
```
