# larabill — reference

What larabill does in this release, what it leaves to you, and its public entry points. It describes the current state, not the history: the history is in `CHANGELOG.md`. The surface index at the end is checked by the package's own test suite, so a public entry cannot appear, disappear or change its signature without this file changing with it. The suite lives in the package repository; `tests/` is not part of the installed package.

## What it does, and what it does not

- **Does:** fiscal documents (ordinary invoice, simplified invoice, rectificative) and numbered proformas; their fiscal numbering; tax calculation; the PDF; money received and allocated to invoices, customer credit and its refund; the one-off sale and the voucher sale; recurring billing of contracts; the mapping to VeriFACTU through `lara-verifactu`.
- **Does not:** decide business policy. When to issue, when a recurring run happens, when an invoice falls due, and who gets a simplified invoice are the consumer's decisions. It does not verify VAT numbers itself: that belongs to `lararoi`, behind `Actions\VerifyVatNumber`.

## Document types and series

- **Fiscal type** (`InvoiceSerieType`, column `serie`): `PROFORMA` (no fiscal value), `INVOICE`, `SIMPLIFIED`, `RECTIFICATIVE`.
- **`InvoiceService::createInvoice()`** reads `type`: `'proforma'`, `'rectificative'` and `'simplified'` choose their type; anything else, or nothing, is an ordinary `INVOICE`.
- **Series** (column `prefix`): resolved by `InvoiceSeriesResolver::resolve()` from, in order, the call's `series`, `larabill.invoice_numbering.series.{type}`, and the legacy keys. The legacy keys exist only for two types: `invoice_prefix` for `INVOICE` and `proforma_prefix` for `PROFORMA`; `SIMPLIFIED` and `RECTIFICATIVE` need `series.simplified` / `series.rectificative` or a `series` in the call. There is no package default: with none of them it throws `MissingFiscalSeriesException`. A series longer than 50 characters is refused.
- **Simplified invoice** (RD 1619/2012):
  - Limit `larabill.simplified_invoice.max_total`, base-100, default `40000` (400.00, VAT included). It compares the greater of the header total and the sum of the line totals; a total equal to the limit fits.
  - Two points stop a document above the limit, both before a number is consumed and with `SimplifiedInvoiceLimitExceededException`: `issue()`, for any simplified DRAFT or PREPARED row; and `convertProformaToInvoice()` (so also `convertAndIssue()`), which refuses to create a new simplified child before writing anything. `createInvoice()` does not check the limit when it creates the row: above it, its issuance step refuses and an unnumbered draft remains. `fitsSimplifiedInvoice()` gives the same answer without side effects; ask it before charging.
  - A simplified request that would rectify, or whose series is configured for another fiscal type, throws `InvalidSimplifiedInvoiceRequestException` before any write.
- **PDF template type** (`TemplateInvoiceType`): derived from the document, never chosen. Proforma → `PROFORMA`, simplified → `SIMPLIFIED`, reverse charge → `REVERSE_CHARGE`, exempt → `EXEMPT`, otherwise `FISCAL`. The stock simplified view prints no recipient block.

## Numbering

- **Single owner:** `InvoiceNumberingService`. No other path numbers a document.
- **Counter:** one per (series, fiscal type, fiscal year), scoped to the issuer, never to the billed customer. The default format is `{{PREFIX}}-{{YEAR}}-{{NUMBER}}`, and `fiscal_number` is unique.
- **When:** a fiscal document is numbered only by `issue()`, inside that transaction, so the number and the issuance fields commit or roll back together. A proforma is numbered when it is created, in its own series.
- **Do not call the numbering service to bill:** `generateNumber()` consumes a correlative with no document behind it, and its `$userId` is the issuer, never the customer. Create and issue documents through `InvoiceService`. `generateNumberInTransaction()` is `@internal`.

## Lifecycle and transactions

- **`createInvoice()`:** creates an unnumbered DRAFT in its own transaction, then issues it with `issue()`. An explicit `status: 'draft'` stops after the draft. Inside a caller's transaction, that own transaction is only a savepoint: if the caller rolls back, the draft goes too.
- **`issue()`:** DRAFT or PREPARED → ISSUED; an ISSUED document is returned unchanged. It can run inside the caller's transaction. It retries a deadlock (3 attempts) only when it is the outermost transaction; nested, the caller owns the retry.
- **`convertProformaToInvoice()`:** returns a PREPARED child with no number, in its own transaction (3 attempts at the outermost level). It can run inside the caller's transaction. Option `type`: `'invoice'` (default) or `'simplified'`; a new simplified child above the limit is refused before any write.
- **`convertAndIssue()`:** the conversion, then `issue()`, as two transactions. If the second fails, the pair stays CONVERTING + PREPARED and a retry converges on the same child.
- **`openForCollection()`:** an issued invoice starts with collection status DRAFT, which no payment writer accepts, unless `createInvoice()` was given an explicit collection `status` (`SENT`, `PAID` or `OVERDUE`; `PENDING`, `PARTIALLY_PAID`, `CANCELLED`, `CONVERTED` and `CONVERTING` are refused at creation). This call moves DRAFT to PENDING.
- **Must be the outermost transaction:** `PaymentService::receive()`, `allocate()`, `reverse()` and `reverseAllocation()`; `GroupedPaymentService::register()` and `reverse()` (it calls `PaymentService::reverse()`); `CustomerCredit::apply()` and `refund()`; `VoucherSaleService::sellVoucher()` and `consumeVoucher()`; `OneOffSaleService::settle()` and `refund()`. Called inside a transaction above `larabill.payments.base_transaction_level` (default `0`), they throw `PaymentOutsideTransactionRequiredException` before reading anything.
- **`larabill.payments.base_transaction_level`:** leave it at `0` in production. A consumer test suite that wraps every test in a transaction (Laravel's `RefreshDatabase`) sets it to `1`, the level the harness opens, and never higher. It only lifts the refusal: a call inside a transaction that has already read still sums stale rows.

## Payments

- **`PaymentMethod`:** `BankTransfer` 0, `Card` 1, `Cash` 2, `Other` 3, `DirectDebit` 4.
- **`GroupedPaymentService::register()`** records the `$method` it is given, `Card` when none. A replay of the same key (explicit or derived) with the same payer, currency, amount and invoices returns the payment already recorded; the method is neither compared nor part of the derived key. The same key with another payer, currency, amount or invoices throws `IdempotencyConflictException`.
- **Collecting again after a reversal** (a returned direct debit, for example): the reversed payment's key is spent, and `register()` with it throws `IdempotencyConflictException` (`keySpentByReversal`). Pass a new `idempotencyKey`.
- **`PaymentService::receive()`, `CustomerCredit::refund()`** and the sale flows take the method from the caller.
- **A `match` over `PaymentMethod` without a `default` arm** throws `UnhandledMatchError` on any case it does not list. That includes a screen that loops over `PaymentMethod::cases()`, even with no such payment stored.

## Model scopes

- **`Invoice::final()`:** ordinary invoices only (`serie = INVOICE`). Simplified invoices and rectificatives are not in it (AID-2422).
- **`proformas()`, `rectificatives()`, `serie($type)`, `status($status)`, `fiscalYear($year)`:** what their names say.
- **`stalledPreparations()`:** PREPARED documents born from a proforma, which is how an abandoned conversion shows up.

## Extension points

- **Line model:** `larabill.models.invoice_item`. Totals, the frozen tax data, the simplified limit and the PDF read lines through `Invoice::items()`, so a global scope on that model hides rows from all of them.
- **PDF templates:** the registry (`InvoiceTemplate`, keyed by `TemplateInvoiceType::registryKey()`). The chain is the document's `template_name`, then the registry default for its type, then the package view. A consumer template for `simplified` decides by itself whether to print a recipient.
- **Series:** per call (`series`), per type in configuration, or the legacy keys, as above.

## What the consumer decides

- **When a document is issued:** draft first or issue at once, and when it becomes payable (`openForCollection()`).
- **When recurring billing runs:** `RecurringBillingService::processRecurringBilling($date)`. It bills the contract's agreed price and never reprices a contract.
- **Who receives a simplified invoice:** the package does not refuse one for a customer with a tax id, and it adds no tax-id rule to ordinary invoices.
- **The fiscal series:** see above, there is no default.

## Known limits

- **`Invoice::final()` leaves out simplified invoices:** AID-2422.
- **Series crossing:** only a simplified document in a series configured for another type is refused. An explicit series that no configuration names, but another type already used, collides at issue on the unique `fiscal_number` (`UniqueConstraintViolationException`; no duplicate, the draft remains). The comparison is case-sensitive, while the database collation may not be. Ordinary and rectificative documents are not checked: AID-2391.
- **Rectificative of a simplified invoice without a tax id:** the VeriFACTU adapter maps it to R1 without a recipient, which `lara-verifactu` rejects; it should be R5. Larabill still issues and numbers it: AID-2327.
- **Substitution of a simplified invoice by a full one (art. 15.6):** not available, so the VeriFACTU adapter never emits F3: AID-2379.
- **Refund plan of a one-off sale:** it reads the stored lines directly, not through the line model, so a global scope on that model does not apply to it: AID-2400.
- **VeriFACTU F2:** the adapter decides a simplified invoice (F2) by a missing recipient tax id, not by the fiscal type. A simplified invoice whose customer has a tax id is registered as F1 with recipient data, while the stock PDF prints none: AID-2324.

## Surface index

Every public method of `InvoiceService`, `InvoiceNumberingService`, `InvoiceSeriesResolver`, `GroupedPaymentService`, `PaymentService`, `CustomerCredit`, `OneOffSaleService`, `VoucherSaleService`, `SettlementService` and `RecurringBillingService`; every case and method of `PaymentMethod`, `InvoiceSerieType`, `TemplateInvoiceType` and `InvoiceStatus`; and the query scopes of `Invoice`. Namespaces are omitted. `PaymentService::process()` and `replayMatches()` are public but `@internal`.

`tests/Unit/Contract/ReferenceSurfaceIndexTest.php`, in the package repository, compares this list with the code. When it fails, it prints the lines to add and to remove: update them here, and the prose above if what the entry promises changed.

<!-- surface-index:start -->
```text
CustomerCredit::apply(string $billableUserId, Invoice $invoice, FixedDecimal $amount, ?string $recordedBy = null, ?DateTimeInterface $appliedAt = null): Collection
CustomerCredit::balance(): FixedDecimal
CustomerCredit::breakdown(): CreditBreakdown
CustomerCredit::movements(): Collection
CustomerCredit::outstanding(): FixedDecimal
CustomerCredit::position(): FixedDecimal
CustomerCredit::refund(string $billableUserId, FixedDecimal $amount, string $currency, DateTimeInterface $refundedAt, PaymentMethod $method, ?string $reference = null, ?string $recordedBy = null): Collection
GroupedPaymentService::register(string $billableUserId, array $invoiceIds, DateTimeInterface $paidAt, FixedDecimal $amount, string $currency, ?string $reference = null, ?string $idempotencyKey = null, PaymentMethod $method = PaymentMethod::Card): GroupedPayment
GroupedPaymentService::reverse(GroupedPayment $payment, string $reason, ?string $reversedBy = null): GroupedPayment
Invoice::scopeFinal(Builder $query): Builder
Invoice::scopeFiscalYear(Builder $query, int $year): Builder
Invoice::scopeProformas(Builder $query): Builder
Invoice::scopeRectificatives(Builder $query): Builder
Invoice::scopeSerie(Builder $query, InvoiceSerieType $serie): Builder
Invoice::scopeStalledPreparations(Builder $query): Builder
Invoice::scopeStatus(Builder $query, InvoiceStatus $status): Builder
InvoiceNumberingService::generateNumber(string $prefix, int $serie, string|int|null $userId = null, ?Carbon $issuedAt = null): InvoiceNumber
InvoiceNumberingService::generateNumberInTransaction(string $prefix, int $serie, string|int|null $userId = null, ?Carbon $issuedAt = null): InvoiceNumber
InvoiceNumberingService::getCurrentFiscalYear(?Carbon $date = null): int
InvoiceNumberingService::getCurrentFiscalYearData(?Carbon $date = null): array
InvoiceNumberingService::isWithinFiscalYear(Carbon $date, int $fiscalYear): bool
InvoiceSerieType::INVOICE = 1
InvoiceSerieType::PROFORMA = 0
InvoiceSerieType::RECTIFICATIVE = 3
InvoiceSerieType::SIMPLIFIED = 2
InvoiceSerieType::defaultPrefix(): string
InvoiceSerieType::isFiscal(): bool
InvoiceSerieType::label(): string
InvoiceSerieType::requiresCorrelation(): bool
InvoiceSerieType::requiresFullCustomerData(): bool
InvoiceSeriesResolver::resolve(InvoiceSerieType $type, ?string $requested = null): string
InvoiceService::__construct(TaxCalculationService $taxCalculationService, ?FiscalVerificationContract $fiscalVerification = null, ?FiscalChangeDetector $fiscalChangeDetector = null, ?InvoiceNumberingService $invoiceNumbering = null, ?InvoiceSeriesResolver $seriesResolver = null)
InvoiceService::canConvertProformaSafely(Invoice $proforma): bool
InvoiceService::cancelPreparedInvoice(Invoice $invoice, string $actor): Invoice
InvoiceService::convertAndIssue(Invoice $proforma, array $options = []): ProformaConversionResult
InvoiceService::convertProformaToInvoice(Invoice $proforma, array $options = []): ProformaConversionResult
InvoiceService::createInvoice(array $invoiceData, array $options = []): Invoice
InvoiceService::createProforma(array $invoiceData, array $options = []): Invoice
InvoiceService::fitsSimplifiedInvoice(Invoice|FixedDecimal $subject): bool
InvoiceService::getProformaFiscalChanges(Invoice $proforma): array
InvoiceService::issue(Invoice $invoice): Invoice
InvoiceService::openForCollection(Invoice $invoice): Invoice
InvoiceStatus::CANCELLED = 4
InvoiceStatus::CONVERTED = 6
InvoiceStatus::CONVERTING = 7
InvoiceStatus::DRAFT = 0
InvoiceStatus::OVERDUE = 3
InvoiceStatus::PAID = 2
InvoiceStatus::PARTIALLY_PAID = 8
InvoiceStatus::PENDING = 5
InvoiceStatus::SENT = 1
InvoiceStatus::canBeEdited(): bool
InvoiceStatus::label(): string
OneOffSaleService::__construct(InvoiceService $invoices, PaymentService $payments)
OneOffSaleService::diagnose(string $operationKey): SaleReservation
OneOffSaleService::refund(SaleRefundRequest $request): SaleRefundResult
OneOffSaleService::release(string $operationKey, string $releasedBy): SaleReservation
OneOffSaleService::reserve(string $proformaId, string $operationKey): SaleReservation
OneOffSaleService::settle(SaleSettlementRequest $request): OneOffSaleResult
PaymentMethod::BankTransfer = 0
PaymentMethod::Card = 1
PaymentMethod::Cash = 2
PaymentMethod::DirectDebit = 4
PaymentMethod::Other = 3
PaymentMethod::label(): string
PaymentService::allocate(GroupedPayment $payment, Allocation $allocation, ?string $recordedBy = null, ?DateTimeInterface $appliedAt = null): PaymentAllocation
PaymentService::process(ReceiveRequest $request, ReplayPolicy $policy): GroupedPayment
PaymentService::receive(string $billableUserId, FixedDecimal $amount, string $currency, DateTimeInterface $receivedAt, PaymentMethod $method, ?string $reference, ?string $recordedBy, array $allocations, CreditMovementKind $creditKind = CreditMovementKind::SURPLUS, ?string $idempotencyKey = null): GroupedPayment
PaymentService::replayMatches(GroupedPayment $existing, ReceiveRequest $request, ReplayPolicy $policy): bool
PaymentService::reverse(GroupedPayment $payment, string $reason, ?string $reversedBy = null): GroupedPayment
PaymentService::reverseAllocation(int $allocationId, string $reason, ?string $reversedBy = null): PaymentAllocation
RecurringBillingService::__construct(PricingService $pricingService, ?InvoiceNumberingService $invoiceNumbering = null, ?InvoiceSeriesResolver $seriesResolver = null, ?InvoiceService $invoiceService = null, ?RecurringEmissionHookContract $emissionHook = null)
RecurringBillingService::processRecurringBilling(Carbon $date, bool $dryRun = false): array
SettlementService::__construct(InvoiceService $invoiceService)
SettlementService::annul(Invoice $original): Invoice
SettlementService::rectify(Invoice $original, ?int $amount = null, ?string $settlementOperationKey = null, ?array $items = null): Invoice
SettlementService::settleUnconsumed(Invoice $original, int $amount, array $items = [], bool $isRoiTaxed = false, ?int $creditArticleId = null, ?string $settlementOperationKey = null): Invoice
TemplateInvoiceType::EXEMPT = 3
TemplateInvoiceType::FISCAL = 0
TemplateInvoiceType::PROFORMA = 1
TemplateInvoiceType::REVERSE_CHARGE = 2
TemplateInvoiceType::SIMPLIFIED = 4
TemplateInvoiceType::description(): string
TemplateInvoiceType::label(): string
TemplateInvoiceType::registryKey(): string
VoucherSaleService::__construct(PaymentService $payments, InvoiceService $invoices)
VoucherSaleService::cancelProforma(Invoice $proforma, string $actor): Invoice
VoucherSaleService::consumeVoucher(VoucherConsumptionRequest $request): VoucherConsumptionResult
VoucherSaleService::salesAwaitingBalance(): Collection
VoucherSaleService::salesIncoherent(): Collection
VoucherSaleService::sellVoucher(VoucherSaleRequest $request): VoucherSaleResult
static CustomerCredit::for(string $billableUserId, string $currency): CustomerCredit
static InvoiceSerieType::fiscalTypes(): array
static InvoiceSerieType::toArray(): array
static InvoiceStatus::toArray(): array
static PaymentMethod::toArray(): array
```
<!-- surface-index:end -->
