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
 * AID-2376 gate round 11.
 * V1: the series a simplified row is checked against is the series it
 *     stores — resolved once and handed to the write, in createInvoice()
 *     and in the conversion that creates a new simplified child.
 * V2: issue() checks the row it reloads under its lock, not the instance
 *     the caller passed.
 * V3: the "other fiscal types" are the enum's, not every key under
 *     `larabill.invoice_numbering.series`.
 */

beforeEach(function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);
    $this->customer = TestUser::factory()->create();
    config()->set('larabill.invoice_numbering.series.simplified', 'TIK');
    config()->set('larabill.invoice_numbering.series.invoice', 'FAC');
});

/** @param array<string, mixed> $extra */
function aid2376r11Draft(array $extra = []): Invoice
{
    return app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'status'           => 'draft',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
        ...$extra,
    ]);
}

function aid2376r11ControlRows(string $prefix): int
{
    return DB::table('invoice_series_control')->where('prefix', $prefix)->where('serie', InvoiceSerieType::SIMPLIFIED->value)->count();
}

/** Switches the configured simplified series to FAC whenever the billable user is read — between the check and the write. */
function aid2376r11SwitchSeriesOnUserRead(): void
{
    TestUser::retrieved(function (): void {
        config()->set('larabill.invoice_numbering.series.simplified', 'FAC');
    });
}

// V1 — createInvoice() stores the series it checked.
it('stores in createInvoice() the simplified series it checked, even if the configuration changes before the write (gate r11 V1)', function () {
    aid2376r11SwitchSeriesOnUserRead();

    $draft = aid2376r11Draft();

    expect(config('larabill.invoice_numbering.series.simplified'))->toBe('FAC')
        ->and($draft->prefix)->toBe('TIK')
        ->and($draft->fresh()->prefix)->toBe('TIK')
        ->and($draft->serie)->toBe(InvoiceSerieType::SIMPLIFIED);
});

// V1 — the conversion stores the series it checked.
it('stores in a simplified conversion the series it checked, even if the configuration changes before the write (gate r11 V1)', function () {
    $proforma = app(InvoiceService::class)->createProforma([
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);

    aid2376r11SwitchSeriesOnUserRead();

    $child = app(InvoiceService::class)->convertProformaToInvoice($proforma->fresh(), ['type' => 'simplified'])->invoice;

    expect(config('larabill.invoice_numbering.series.simplified'))->toBe('FAC')
        ->and($child->prefix)->toBe('TIK')
        ->and($child->fresh()->prefix)->toBe('TIK')
        ->and($child->serie)->toBe(InvoiceSerieType::SIMPLIFIED);
});

// V2 — the guard reads the locked row, not the caller's instance.
it('refuses at issue() a stale instance whose row was moved into the ordinary series behind the caller (gate r11 V2 a)', function () {
    $draft = aid2376r11Draft();
    DB::table('invoices')->where('id', $draft->id)->update(['prefix' => 'FAC']);

    expect($draft->prefix)->toBe('TIK');
    expect(fn () => app(InvoiceService::class)->issue($draft))
        ->toThrow(InvalidSimplifiedInvoiceRequestException::class);

    $after = $draft->fresh();
    expect($after->invoice_document_status)->toBe(InvoiceDocumentStatus::DRAFT)
        ->and($after->series_number)->toBeNull()
        ->and($after->fiscal_number)->toBeNull()
        ->and(aid2376r11ControlRows('FAC'))->toBe(0)
        ->and(aid2376r11ControlRows('TIK'))->toBe(0);
});

it('refuses at issue() a stale instance whose row was linked to an invoice behind the caller (gate r11 V2 b)', function () {
    $original = app(InvoiceService::class)->createInvoice([
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);
    $draft = aid2376r11Draft();
    DB::table('invoices')->where('id', $draft->id)->update(['rectifies_invoice_id' => (string) $original->id]);

    expect($draft->rectifies_invoice_id)->toBeNull();
    expect(fn () => app(InvoiceService::class)->issue($draft))
        ->toThrow(InvalidSimplifiedInvoiceRequestException::class);

    $after = $draft->fresh();
    expect($after->invoice_document_status)->toBe(InvoiceDocumentStatus::DRAFT)
        ->and($after->series_number)->toBeNull()
        ->and($after->fiscal_number)->toBeNull()
        ->and(aid2376r11ControlRows('TIK'))->toBe(0);
});

// V3 — a key under `series` that is no fiscal type is ignored.
it('issues a simplified draft in its stored prefix when only a key that is no fiscal type uses it (gate r11 V3)', function () {
    config()->set('larabill.invoice_numbering.series.simplified', 'OLD');
    $draft = aid2376r11Draft();
    expect($draft->prefix)->toBe('OLD');

    config()->set('larabill.invoice_numbering.series.simplified', 'NEW');
    config()->set('larabill.invoice_numbering.series.future', 'OLD');

    $issued = app(InvoiceService::class)->issue($draft->fresh());

    expect($issued->prefix)->toBe('OLD')
        ->and($issued->serie)->toBe(InvoiceSerieType::SIMPLIFIED)
        ->and($issued->series_number)->toBe(1)
        ->and(aid2376r11ControlRows('OLD'))->toBe(1);
});

it('accepts an explicit simplified series that only a key that is no fiscal type uses (gate r11 V3)', function () {
    config()->set('larabill.invoice_numbering.series.simplified', 'NEW');
    config()->set('larabill.invoice_numbering.series.future', 'OLD');

    $draft = aid2376r11Draft(['series' => 'OLD']);

    expect($draft->prefix)->toBe('OLD')
        ->and($draft->serie)->toBe(InvoiceSerieType::SIMPLIFIED);
});
