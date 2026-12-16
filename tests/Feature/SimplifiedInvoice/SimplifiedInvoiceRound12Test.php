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
 * AID-2376 gate round 12.
 * V1: createInvoice() resolves the simplified series into a local and
 *     rebuilds its input, so a `series` element the caller bound by
 *     reference is neither written through nor read after the check.
 * V2: an explicit series reaches the new simplified child of a conversion.
 */

beforeEach(function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);
    $this->customer = TestUser::factory()->create();
    config()->set('larabill.invoice_numbering.series.simplified', 'TIK');
    config()->set('larabill.invoice_numbering.series.invoice', 'FAC');
});

/** @return array<string, mixed> */
function aid2376r12Input(): array
{
    return [
        'type'             => 'simplified',
        'status'           => 'draft',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ];
}

function aid2376r12ControlRows(string $prefix): int
{
    return DB::table('invoice_series_control')->where('prefix', $prefix)->where('serie', InvoiceSerieType::SIMPLIFIED->value)->count();
}

// V1 (a) — the caller's referenced element is not written through.
it('does not write the resolved simplified series into a series element the caller bound by reference (gate r12 V1 a)', function () {
    $requested       = null;
    $input           = aid2376r12Input();
    $input['series'] = &$requested;

    $first = app(InvoiceService::class)->createInvoice($input);

    expect($first->prefix)->toBe('TIK')
        ->and($requested)->toBeNull();

    config()->set('larabill.invoice_numbering.series.simplified', 'TIKB');

    $second = app(InvoiceService::class)->createInvoice($input);

    expect($second->prefix)->toBe('TIKB')
        ->and($second->fresh()->prefix)->toBe('TIKB')
        ->and($requested)->toBeNull();
});

// V1 (b) — a change to the referenced element after the check is not stored.
it('stores the checked simplified series when the referenced series element changes after the check (gate r12 V1 b)', function () {
    $requested       = null;
    $input           = aid2376r12Input();
    $input['series'] = &$requested;

    TestUser::retrieved(function () use (&$requested): void {
        $requested = 'FAC';
    });

    $draft = app(InvoiceService::class)->createInvoice($input);

    expect($requested)->toBe('FAC')
        ->and($draft->prefix)->toBe('TIK')
        ->and($draft->fresh()->prefix)->toBe('TIK')
        ->and($draft->serie)->toBe(InvoiceSerieType::SIMPLIFIED);
});

// V2 — an explicit series reaches the new simplified child.
it('issues a converted simplified child in the explicit series given to convertAndIssue() (gate r12 V2)', function () {
    $proforma = app(InvoiceService::class)->createProforma([
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);

    $child = app(InvoiceService::class)->convertAndIssue($proforma->fresh(), ['type' => 'simplified', 'series' => 'TIKB'])->invoice;

    expect($child->prefix)->toBe('TIKB')
        ->and($child->serie)->toBe(InvoiceSerieType::SIMPLIFIED)
        ->and($child->series_number)->toBe(1)
        ->and($child->fiscal_number)->toStartWith('TIKB')
        ->and(aid2376r12ControlRows('TIKB'))->toBe(1)
        ->and(aid2376r12ControlRows('TIK'))->toBe(0);
});
