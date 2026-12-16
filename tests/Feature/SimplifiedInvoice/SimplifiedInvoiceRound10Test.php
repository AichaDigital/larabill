<?php

declare(strict_types=1);

use AichaDigital\Larabill\Enums\InvoiceDocumentStatus;
use AichaDigital\Larabill\Enums\InvoiceSerieType;
use AichaDigital\Larabill\Exceptions\InvalidSimplifiedInvoiceRequestException;
use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Services\InvoiceService;
use AichaDigital\Larabill\Tests\Models\TestUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
 * AID-2376 gate round 10, V1: the series and the rectification link of a
 * SIMPLIFIED row are checked where the row is decided. createInvoice() and
 * the conversion that creates a new simplified child check the series the
 * row WILL carry (explicit or configured default); issue() checks the row it
 * is about to number (the stored prefix and rectifies_invoice_id), so an
 * update after creation or a configuration that changed since cannot number
 * a simplified invoice in another type's series. The check is "belongs to
 * another fiscal type", never "differs from the simplified series configured
 * now" (C-241: a consumer may edit its simplified prefix while a draft is open).
 */

beforeEach(function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);
    $this->customer = TestUser::factory()->create();
});

/** @param array<string, mixed> $extra */
function aid2376r10Draft(array $extra = []): Invoice
{
    return app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'status'           => 'draft',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
        ...$extra,
    ]);
}

function aid2376r10Proforma(): Invoice
{
    return app(InvoiceService::class)->createProforma([
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);
}

function aid2376r10ControlRows(string $prefix, InvoiceSerieType $serie): int
{
    return DB::table('invoice_series_control')->where('prefix', $prefix)->where('serie', $serie->value)->count();
}

// (i) A simplified draft moved into the ordinary series by an update.
it('refuses at issue() a simplified draft whose stored prefix is the ordinary series, and the next ordinary invoice keeps its number (gate r10 V1 i)', function () {
    $draft = aid2376r10Draft();
    $draft->update(['prefix' => 'FAC']);

    expect(fn () => app(InvoiceService::class)->issue($draft->fresh()))
        ->toThrow(InvalidSimplifiedInvoiceRequestException::class);

    $after = $draft->fresh();
    expect($after->invoice_document_status)->toBe(InvoiceDocumentStatus::DRAFT)
        ->and($after->series_number)->toBeNull()
        ->and($after->fiscal_number)->toBeNull()
        ->and(aid2376r10ControlRows('FAC', InvoiceSerieType::SIMPLIFIED))->toBe(0);

    $ordinary = app(InvoiceService::class)->createInvoice([
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);

    expect($ordinary->prefix)->toBe('FAC')
        ->and($ordinary->serie)->toBe(InvoiceSerieType::INVOICE)
        ->and($ordinary->series_number)->toBe(1);
});

// (ii) The configured simplified series is another type's series.
it('refuses createInvoice() without a series option when the configured simplified series is another type\'s, before any write (gate r10 V1 ii)', function () {
    config()->set('larabill.invoice_numbering.series.simplified', 'RECT');

    expect(fn () => aid2376r10Draft())->toThrow(InvalidSimplifiedInvoiceRequestException::class);
    expect(Invoice::query()->count())->toBe(0);
});

it('refuses a simplified conversion without a series option when the configured simplified series is another type\'s: no child, proforma unchanged (gate r10 V1 ii)', function () {
    $proforma = aid2376r10Proforma();
    $before   = DB::table('invoices')->where('id', $proforma->id)->first();

    config()->set('larabill.invoice_numbering.series.simplified', 'RECT');

    expect(fn () => app(InvoiceService::class)->convertProformaToInvoice($proforma, ['type' => 'simplified']))
        ->toThrow(InvalidSimplifiedInvoiceRequestException::class);
    expect(Invoice::query()->count())->toBe(1)
        ->and(DB::table('invoices')->where('id', $proforma->id)->first())->toEqual($before);
});

it('refuses at issue() an existing PREPARED simplified child whose series became another type\'s (gate r10 V1 ii)', function () {
    $child = app(InvoiceService::class)->convertProformaToInvoice(aid2376r10Proforma(), ['type' => 'simplified'])->invoice;
    expect($child->prefix)->toBe('TIK')
        ->and($child->invoice_document_status)->toBe(InvoiceDocumentStatus::PREPARED);

    config()->set('larabill.invoice_numbering.series.rectificative', 'TIK');

    expect(fn () => app(InvoiceService::class)->issue($child->fresh()))
        ->toThrow(InvalidSimplifiedInvoiceRequestException::class);

    $after = $child->fresh();
    expect($after->invoice_document_status)->toBe(InvoiceDocumentStatus::PREPARED)
        ->and($after->series_number)->toBeNull()
        ->and(aid2376r10ControlRows('TIK', InvoiceSerieType::SIMPLIFIED))->toBe(0);
});

// (iii) A simplified draft linked to an invoice by an update.
it('refuses at issue() a simplified draft whose rectifies_invoice_id was set by an update (gate r10 V1 iii)', function () {
    $original = app(InvoiceService::class)->createInvoice([
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);
    $draft = aid2376r10Draft();
    $draft->update(['rectifies_invoice_id' => (string) $original->id]);
    expect($draft->fresh()->rectifies_invoice_id)->toBe((string) $original->id);

    expect(fn () => app(InvoiceService::class)->issue($draft->fresh()))
        ->toThrow(InvalidSimplifiedInvoiceRequestException::class);

    $after = $draft->fresh();
    expect($after->invoice_document_status)->toBe(InvoiceDocumentStatus::DRAFT)
        ->and($after->series_number)->toBeNull()
        ->and($after->fiscal_number)->toBeNull();
});

// Positive: an explicit series of its own still issues.
it('issues a simplified draft in an explicit series of its own that belongs to no other type (gate r10 V1)', function () {
    $issued = app(InvoiceService::class)->issue(aid2376r10Draft(['series' => 'TIKB'])->fresh());

    expect($issued->prefix)->toBe('TIKB')
        ->and($issued->serie)->toBe(InvoiceSerieType::SIMPLIFIED)
        ->and($issued->series_number)->toBe(1);
});

// Positive (C-241): the stored prefix is no longer the configured simplified series, and no other type uses it.
it('issues a simplified draft in its stored prefix after the configured simplified series changed, when no other type uses it (C-241)', function () {
    config()->set('larabill.invoice_numbering.series.simplified', 'OLD');
    $draft = aid2376r10Draft();
    expect($draft->prefix)->toBe('OLD');

    config()->set('larabill.invoice_numbering.series.simplified', 'NEW');

    $issued = app(InvoiceService::class)->issue($draft->fresh());

    expect($issued->prefix)->toBe('OLD')
        ->and($issued->serie)->toBe(InvoiceSerieType::SIMPLIFIED)
        ->and($issued->series_number)->toBe(1)
        ->and(aid2376r10ControlRows('OLD', InvoiceSerieType::SIMPLIFIED))->toBe(1);
});
