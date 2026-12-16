<?php

declare(strict_types=1);

use AichaDigital\Lara100\ValueObjects\FixedDecimal;
use AichaDigital\Larabill\Enums\InvoiceDocumentStatus;
use AichaDigital\Larabill\Enums\InvoiceSerieType;
use AichaDigital\Larabill\Exceptions\ConversionTypeMismatchException;
use AichaDigital\Larabill\Exceptions\InvalidSimplifiedInvoiceRequestException;
use AichaDigital\Larabill\Exceptions\SimplifiedInvoiceLimitExceededException;
use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Models\InvoiceItem;
use AichaDigital\Larabill\Services\InvoiceService;
use AichaDigital\Larabill\Tests\Models\TestUser;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * AID-2376 gate round 1 (revision 2): findings F2, F4, F7 and F13.
 */

beforeEach(function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);
    $this->customer = TestUser::factory()->create();
});

function aid2376r1Draft(int $lineTotal, int $headerTotal): Invoice
{
    $draft = app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'status'           => 'draft',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => $lineTotal]],
    ]);

    // Header and lines disagree: the header says $headerTotal.
    $draft->forceFill(['total_amount' => FixedDecimal::ofUnscaled($headerTotal, 2)])->saveQuietly();

    return $draft->fresh();
}

// F2: the guard reads the GREATER of header and lines.
it('refuses a simplified row whose lines exceed the limit although the header does not (F2)', function () {
    $draft = aid2376r1Draft(50000, 3000);

    expect(app(InvoiceService::class)->fitsSimplifiedInvoice($draft))->toBeFalse();
    expect(fn () => app(InvoiceService::class)->issue($draft))->toThrow(SimplifiedInvoiceLimitExceededException::class);
    expect($draft->fresh()->invoice_document_status)->toBe(InvoiceDocumentStatus::DRAFT);
});

it('refuses a simplified row whose header exceeds the limit although the lines do not (F2)', function () {
    $draft = aid2376r1Draft(3000, 50000);

    expect(fn () => app(InvoiceService::class)->issue($draft))->toThrow(SimplifiedInvoiceLimitExceededException::class);
});

it('issues a simplified row whose header and lines disagree below the limit: no refusal on mismatch (F2)', function () {
    $draft = aid2376r1Draft(3000, 3100);

    expect(app(InvoiceService::class)->issue($draft)->invoice_document_status)->toBe(InvoiceDocumentStatus::ISSUED);
});

it('reads the lines of a proforma in the pre-charge check (F2)', function () {
    $proforma = app(InvoiceService::class)->createProforma([
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);
    InvoiceItem::query()->where('invoice_id', $proforma->id)->update(['total_amount' => 50000]);

    expect(app(InvoiceService::class)->fitsSimplifiedInvoice($proforma->fresh()))->toBeFalse();
});

// F4: a raw amount is normalized to cents exactly like the model cast.
it('normalizes a raw amount to cents like the model cast (F4)', function () {
    $service = app(InvoiceService::class);

    expect($service->fitsSimplifiedInvoice(FixedDecimal::ofDecimalString('400.001')))->toBeTrue()
        ->and($service->fitsSimplifiedInvoice(FixedDecimal::ofDecimalString('400.004')))->toBeTrue()
        ->and($service->fitsSimplifiedInvoice(FixedDecimal::ofDecimalString('400.005')))->toBeFalse();
});

// F7: the env value reaches the reader uncast.
it('accepts the limit as an integer or a digits-only string (F7)', function (mixed $value) {
    config()->set('larabill.simplified_invoice.max_total', $value);

    expect(app(InvoiceService::class)->fitsSimplifiedInvoice(FixedDecimal::ofUnscaled(5000, 2)))->toBeTrue()
        ->and(app(InvoiceService::class)->fitsSimplifiedInvoice(FixedDecimal::ofUnscaled(5001, 2)))->toBeFalse();
})->with(['int' => [5000], 'digits string' => ['5000']]);

it('fails loud on a malformed env-style limit instead of truncating it (F7)', function (mixed $value) {
    config()->set('larabill.simplified_invoice.max_total', $value);

    app(InvoiceService::class)->fitsSimplifiedInvoice(FixedDecimal::ofUnscaled(100, 2));
})->throws(InvalidArgumentException::class)->with([
    '400.00'    => ['400.00'],
    '1.9'       => ['1.9'],
    '40000oops' => ['40000oops'],
    'true'      => [true],
    'empty'     => [''],
    '0 string'  => ['0'],
    'signed'    => ['+40000'],
    'overflow'  => ['9223372036854775808'],
    'leading 0' => ['040000'],
]);

it('ships the config key uncast (F7)', function () {
    $config = require __DIR__.'/../../../config/larabill.php';

    expect(file_get_contents(__DIR__.'/../../../config/larabill.php'))->not->toContain("(int) env('LARABILL_SIMPLIFIED_MAX_TOTAL'")
        ->and($config['simplified_invoice']['max_total'])->toBe(40000);
});

// F13: the refusal names what was not written.
it('says that the issuance wrote nothing, not that nothing exists (F13)', function () {
    $draft = aid2376r1Draft(45000, 45000);

    try {
        app(InvoiceService::class)->issue($draft);
        test()->fail('expected a refusal');
    } catch (SimplifiedInvoiceLimitExceededException $e) {
        expect($e->getMessage())->toContain('The issuance wrote nothing')
            ->and($e->getMessage())->not->toContain('Nothing was written');
    }
});

function aid2376r1Proforma(int $cents): Invoice
{
    return app(InvoiceService::class)->createProforma([
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => $cents]],
    ]);
}

// F3: conversion replay.
it('refuses an explicit simplified replay over an ordinary child (F3)', function () {
    $proforma = aid2376r1Proforma(3000);
    app(InvoiceService::class)->convertAndIssue($proforma);

    expect(fn () => app(InvoiceService::class)->convertAndIssue($proforma->fresh(), ['type' => 'simplified']))
        ->toThrow(ConversionTypeMismatchException::class);
    expect(Invoice::query()->where('proforma_id', $proforma->id)->count())->toBe(1);
});

it('refuses an explicit ordinary replay over a simplified child, issued or prepared (F3)', function (bool $issue) {
    $proforma = aid2376r1Proforma(3000);
    $issue
        ? app(InvoiceService::class)->convertAndIssue($proforma, ['type' => 'simplified'])
        : app(InvoiceService::class)->convertProformaToInvoice($proforma, ['type' => 'simplified']);

    expect(fn () => app(InvoiceService::class)->convertProformaToInvoice($proforma->fresh(), ['type' => 'invoice']))
        ->toThrow(ConversionTypeMismatchException::class);
})->with(['issued' => [true], 'prepared' => [false]]);

it('returns a matching issued child without re-applying a lowered limit (F3)', function () {
    $proforma = aid2376r1Proforma(3000);
    $first    = app(InvoiceService::class)->convertAndIssue($proforma, ['type' => 'simplified'])->invoice;

    config()->set('larabill.simplified_invoice.max_total', 100);

    $again = app(InvoiceService::class)->convertAndIssue($proforma->fresh(), ['type' => 'simplified'])->invoice;
    expect((string) $again->id)->toBe((string) $first->id)
        ->and($again->invoice_document_status)->toBe(InvoiceDocumentStatus::ISSUED);
});

it('returns an existing prepared simplified child whatever the limit, and refuses only at issue (gate r2 V1)', function () {
    $proforma = aid2376r1Proforma(3000);
    $child    = app(InvoiceService::class)->convertProformaToInvoice($proforma, ['type' => 'simplified'])->invoice;

    config()->set('larabill.simplified_invoice.max_total', 100);

    foreach ([[], ['type' => null], ['type' => 'simplified']] as $options) {
        $again = app(InvoiceService::class)->convertProformaToInvoice($proforma->fresh(), $options)->invoice;
        expect((string) $again->id)->toBe((string) $child->id)
            ->and($again->invoice_document_status)->toBe(InvoiceDocumentStatus::PREPARED);
    }

    expect(fn () => app(InvoiceService::class)->issue($child->fresh()))->toThrow(SimplifiedInvoiceLimitExceededException::class);
    expect(fn () => app(InvoiceService::class)->convertAndIssue($proforma->fresh(), ['type' => 'simplified']))->toThrow(SimplifiedInvoiceLimitExceededException::class);

    $fresh = $child->fresh();
    expect($fresh->invoice_document_status)->toBe(InvoiceDocumentStatus::PREPARED)
        ->and($fresh->series_number)->toBeNull();
});

it('keeps returning the existing child when the option is omitted (F3)', function () {
    $proforma = aid2376r1Proforma(3000);
    $first    = app(InvoiceService::class)->convertAndIssue($proforma, ['type' => 'simplified'])->invoice;

    $again = app(InvoiceService::class)->convertAndIssue($proforma->fresh())->invoice;
    expect((string) $again->id)->toBe((string) $first->id)
        ->and($again->serie)->toBe(InvoiceSerieType::SIMPLIFIED);
});

// F6: simplified + rectifies_invoice_id.
it('refuses a simplified invoice that rectifies another one, before any write (F6)', function () {
    $original = app(InvoiceService::class)->createInvoice([
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);
    $before = Invoice::query()->count();

    expect(fn () => app(InvoiceService::class)->createInvoice([
        'type'                 => 'simplified',
        'rectifies_invoice_id' => (string) $original->id,
        'billable_user_id'     => (string) test()->customer->id,
        'items'                => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => -1000]],
    ]))->toThrow(InvalidSimplifiedInvoiceRequestException::class);
    expect(Invoice::query()->count())->toBe($before);
});

// C-207: an explicit series of another fiscal type.
it('refuses a simplified invoice in a series configured for another type, before any write (C-207)', function (string $series) {
    expect(fn () => app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'series'           => $series,
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]))->toThrow(InvalidSimplifiedInvoiceRequestException::class);
    expect(Invoice::query()->count())->toBe(0);
})->with(['ordinary' => ['FAC'], 'rectificative' => ['RECT'], 'proforma' => ['PRO']]);

it('refuses a simplified conversion in a series configured for another type, before any write (C-207)', function () {
    $proforma = aid2376r1Proforma(3000);

    expect(fn () => app(InvoiceService::class)->convertAndIssue($proforma, ['type' => 'simplified', 'series' => 'FAC']))
        ->toThrow(InvalidSimplifiedInvoiceRequestException::class);
    expect(Invoice::query()->count())->toBe(1)
        ->and($proforma->fresh()->converted_invoice_id)->toBeNull();
});

it('accepts an explicit simplified series configured for no other type (C-207)', function () {
    $invoice = app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'series'           => 'TIKB',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);

    expect($invoice->prefix)->toBe('TIKB')->and($invoice->serie)->toBe(InvoiceSerieType::SIMPLIFIED);
});

// Gate r2 V2: a replay resolves the existing child before any series check.
it('replays a matching issued simplified request after its series became the ordinary one (gate r2 V2)', function () {
    $proforma = aid2376r1Proforma(3000);
    $first    = app(InvoiceService::class)->convertAndIssue($proforma, ['type' => 'simplified', 'series' => 'TIKB'])->invoice;

    config()->set('larabill.invoice_numbering.series.invoice', 'TIKB');

    $again = app(InvoiceService::class)->convertAndIssue($proforma->fresh(), ['type' => 'simplified', 'series' => 'TIKB'])->invoice;
    expect((string) $again->id)->toBe((string) $first->id);
});

it('reports a type mismatch, not a series crossing, on a replay with another type and a foreign series (gate r2 V2)', function () {
    $proforma = aid2376r1Proforma(3000);
    app(InvoiceService::class)->convertAndIssue($proforma, ['type' => 'simplified']);

    expect(fn () => app(InvoiceService::class)->convertAndIssue($proforma->fresh(), ['type' => 'invoice', 'series' => 'TIK']))
        ->toThrow(ConversionTypeMismatchException::class);
});

it('reports a type mismatch on a simplified replay over an ordinary child even with a foreign series (gate r2 V2)', function () {
    $proforma = aid2376r1Proforma(3000);
    app(InvoiceService::class)->convertAndIssue($proforma);

    expect(fn () => app(InvoiceService::class)->convertAndIssue($proforma->fresh(), ['type' => 'simplified', 'series' => 'FAC']))
        ->toThrow(ConversionTypeMismatchException::class);
});

// Gate r2 V4a: the conversion reads the lines, not only the header.
it('refuses a simplified conversion whose header fits but whose lines exceed the limit, before any write (gate r2 V4a)', function () {
    $proforma = aid2376r1Proforma(3000);
    InvoiceItem::query()->where('invoice_id', $proforma->id)->update(['total_amount' => 50000]);
    expect($proforma->fresh()->total_amount->unscaledValue())->toBe(3000);

    expect(fn () => app(InvoiceService::class)->convertProformaToInvoice($proforma->fresh(), ['type' => 'simplified']))
        ->toThrow(SimplifiedInvoiceLimitExceededException::class);
    expect(Invoice::query()->count())->toBe(1)
        ->and($proforma->fresh()->converted_invoice_id)->toBeNull();
});

// Gate r2 V4c: the legacy prefixes count as configured series.
it('refuses a simplified request in a legacy prefix when no series map is set (gate r2 V4c)', function (string $legacyKey, string $prefix, bool $viaConversion) {
    config()->set('larabill.invoice_numbering.series', ['simplified' => 'TIK', 'proforma' => 'PRO']);
    config()->set('larabill.invoice_numbering.'.$legacyKey, $prefix);

    $request = $viaConversion
        ? fn () => app(InvoiceService::class)->convertAndIssue(aid2376r1Proforma(3000), ['type' => 'simplified', 'series' => $prefix])
        : fn () => app(InvoiceService::class)->createInvoice([
            'type'             => 'simplified',
            'series'           => $prefix,
            'billable_user_id' => (string) test()->customer->id,
            'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
        ]);

    expect($request)->toThrow(InvalidSimplifiedInvoiceRequestException::class);
})->with([
    'invoice_prefix, createInvoice'   => ['invoice_prefix', 'LEGF', false],
    'invoice_prefix, conversion'      => ['invoice_prefix', 'LEGF', true],
    'proforma_prefix, createInvoice'  => ['proforma_prefix', 'LEGP', false],
    'proforma_prefix, conversion'     => ['proforma_prefix', 'LEGP', true],
]);
