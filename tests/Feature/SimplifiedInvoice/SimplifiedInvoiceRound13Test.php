<?php

declare(strict_types=1);

use AichaDigital\Larabill\Enums\InvoiceSerieType;
use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Services\InvoiceService;
use AichaDigital\Larabill\Tests\Models\TestUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
 * AID-2376 gate round 13 (test only).
 * V1: an EXPLICIT series the caller bound by reference to createInvoice()
 *     is stored as checked, even if the referenced value changes after it.
 * V2: an EXPLICIT series the caller bound by reference to convertAndIssue()
 *     is issued as checked, even if the referenced value changes after it.
 */

beforeEach(function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);
    $this->customer = TestUser::factory()->create();
    config()->set('larabill.invoice_numbering.series.simplified', 'TIK');
    config()->set('larabill.invoice_numbering.series.invoice', 'FAC');
});

afterEach(function () {
    TestUser::flushEventListeners();
    CompanyFiscalConfig::flushEventListeners();
});

function aid2376r13ControlRows(string $prefix): int
{
    return DB::table('invoice_series_control')->where('prefix', $prefix)->where('serie', InvoiceSerieType::SIMPLIFIED->value)->count();
}

// V1 — explicit referenced series at creation.
it('stores the explicit simplified series it checked when the referenced series element changes after the check (gate r13 V1)', function () {
    $requested = 'TIKB';
    $input     = [
        'type'             => 'simplified',
        'status'           => 'draft',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ];
    $input['series'] = &$requested;

    TestUser::retrieved(function () use (&$requested): void {
        $requested = 'FAC';
    });

    $draft = app(InvoiceService::class)->createInvoice($input);

    expect($requested)->toBe('FAC')
        ->and($draft->prefix)->toBe('TIKB')
        ->and($draft->fresh()->prefix)->toBe('TIKB')
        ->and($draft->serie)->toBe(InvoiceSerieType::SIMPLIFIED);
});

// V2 — explicit referenced series at conversion.
it('issues a converted simplified child in the explicit series it checked when the referenced option changes after the check (gate r13 V2)', function () {
    $proforma = app(InvoiceService::class)->createProforma([
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);

    $requested         = 'TIKB';
    $options           = ['type' => 'simplified'];
    $options['series'] = &$requested;

    CompanyFiscalConfig::retrieved(function () use (&$requested): void {
        $requested = 'TIKC';
    });

    $child = app(InvoiceService::class)->convertAndIssue($proforma->fresh(), $options)->invoice;

    expect($requested)->toBe('TIKC')
        ->and($child->prefix)->toBe('TIKB')
        ->and($child->serie)->toBe(InvoiceSerieType::SIMPLIFIED)
        ->and($child->series_number)->toBe(1)
        ->and($child->fiscal_number)->toStartWith('TIKB')
        ->and(aid2376r13ControlRows('TIKB'))->toBe(1)
        ->and(aid2376r13ControlRows('TIKC'))->toBe(0);
});
