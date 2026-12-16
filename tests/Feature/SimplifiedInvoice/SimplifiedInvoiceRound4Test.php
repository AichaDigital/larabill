<?php

declare(strict_types=1);

use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Models\InvoiceItem;
use AichaDigital\Larabill\Services\InvoiceService;
use AichaDigital\Larabill\Tests\Models\TestUser;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * AID-2376 gate round 4, V1: issue() hands the lines it checked to the model
 * as its `items` relation. Those rows must be the relation's own result, so a
 * consumer that maps `larabill.models.invoice_item` to its own line model
 * keeps that model — and whatever it exposes — in the fiscal snapshot.
 */

/** A consumer line model that exposes a legacy tax entry when the line stores none. */
class Aid2376r4MappedLine extends InvoiceItem
{
    protected $table = 'invoice_items';

    /** @return array<int, array<string, mixed>> */
    public function getTaxesAppliedAttribute(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) && $decoded !== []
            ? $decoded
            : [['source_rate_id' => null, 'name' => 'IVA legacy', 'rate' => 2100, 'amount' => 630]];
    }
}

beforeEach(function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);
    $this->customer = TestUser::factory()->create();
    config(['larabill.models.invoice_item' => Aid2376r4MappedLine::class]);
});

it('hands the configured line model over as the items relation on the locking path (gate r4 V1)', function () {
    $draft = app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'status'           => 'draft',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ])->fresh();

    // issue() returns a fresh row, so the hand-off is observed on the path
    // issue() takes: the locking read of the simplified total.
    (new ReflectionMethod(InvoiceService::class, 'simplifiedTotal'))
        ->invoke(app(InvoiceService::class), $draft, true);

    expect($draft->relationLoaded('items'))->toBeTrue()
        ->and($draft->items)->not->toBeEmpty();

    foreach ($draft->items as $item) {
        expect($item)->toBeInstanceOf(Aid2376r4MappedLine::class);
    }
});

it('freezes the tax entry the configured line model exposes (gate r4 V1, reviewer probe)', function () {
    $draft = app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'status'           => 'draft',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);

    $issued = app(InvoiceService::class)->issue($draft);
    $rules  = $issued->fresh()->getFiscalSnapshotData()['tax_rules_applied'] ?? [];

    expect(array_sum(array_column($rules, 'amount')))->toBe(630);
});
