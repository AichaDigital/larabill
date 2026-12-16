<?php

declare(strict_types=1);

use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Models\InvoiceItem;
use AichaDigital\Larabill\Services\InvoiceService;
use AichaDigital\Larabill\Services\PDF\DomPDFService;
use AichaDigital\Larabill\Tests\Models\TestUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
 * AID-2376 gate round 5, V1 — a declared rule, pinned here: the simplified
 * limit reads a document's lines through its `items()` relation. A row hidden
 * by a global scope of the configured line model
 * (`larabill.models.invoice_item`) is absent from the line sum the limit
 * compares, as it is absent from calculateTotals(), the frozen tax data and
 * the PDF. The header is not recomputed from the lines. One reader in the
 * package does not go through the relation (the refund plan of a one-off
 * sale, AID-2400) and is not exercised here.
 */

const AID2376_R5_HIDDEN_MARKER = '[aid2376-r5-hidden]';

/** A consumer line model whose global scope hides rows by a marker in the description. */
class Aid2376r5ScopedLine extends InvoiceItem
{
    protected $table = 'invoice_items';

    protected static function booted(): void
    {
        parent::booted();

        static::addGlobalScope('aid2376r5Hidden', function (Builder $query): void {
            $query->where('description', 'not like', '%'.AID2376_R5_HIDDEN_MARKER.'%');
        });
    }
}

beforeEach(function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);
    $this->customer = TestUser::factory()->create();
    config(['larabill.models.invoice_item' => Aid2376r5ScopedLine::class]);
});

it('pins the declared rule: a line hidden by the line model scope is absent from the line sum of the limit, the totals, the PDF and the frozen tax data (gate r5 V1)', function () {
    $draft = app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'status'           => 'draft',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [
            ['description' => 'Visible line', 'quantity' => 100, 'base_price' => 3000],
            ['description' => 'Hidden line '.AID2376_R5_HIDDEN_MARKER, 'quantity' => 100, 'base_price' => 2000],
        ],
    ]);

    // Fixed amounts, written below the models: the visible line 30.00, the
    // hidden one edited to 420.00 without recalculating the header (50.00).
    $iva = fn (int $amount): string => json_encode([['source_rate_id' => null, 'name' => 'IVA', 'rate' => 2100, 'amount' => $amount]]);
    DB::table('invoice_items')->where('invoice_id', $draft->id)->where('description', 'Visible line')
        ->update(['taxable_amount' => 2479, 'total_tax_amount' => 521, 'total_amount' => 3000, 'taxes_applied' => $iva(521)]);
    DB::table('invoice_items')->where('invoice_id', $draft->id)->where('description', 'like', '%'.AID2376_R5_HIDDEN_MARKER.'%')
        ->update(['taxable_amount' => 34711, 'total_tax_amount' => 7289, 'total_amount' => 42000, 'taxes_applied' => $iva(7289)]);
    DB::table('invoices')->where('id', $draft->id)
        ->update(['taxable_amount' => 4132, 'total_tax_amount' => 868, 'total_amount' => 5000]);

    // The hidden row exists: 450.00 persisted, 30.00 through the relation.
    expect((int) DB::table('invoice_items')->where('invoice_id', $draft->id)->sum('total_amount'))->toBe(45000);

    $service = app(InvoiceService::class);

    // The three sums on one instance: base, tax and gross of the visible line only.
    $totals = $draft->fresh()->calculateTotals();

    expect($service->fitsSimplifiedInvoice($draft->fresh()))->toBeTrue()
        ->and($totals->taxable_amount->unscaledValue())->toBe(2479)
        ->and($totals->total_tax_amount->unscaledValue())->toBe(521)
        ->and($totals->total_amount->unscaledValue())->toBe(3000);

    $issued = $service->issue($draft->fresh())->fresh();

    expect($issued->series_number)->not->toBeNull()
        ->and($issued->items->pluck('description')->all())->toBe(['Visible line']);

    $rules = $issued->getFiscalSnapshotData()['tax_rules_applied'] ?? [];

    expect(array_sum(array_column($rules, 'base')))->toBe(2479)
        ->and(array_sum(array_column($rules, 'amount')))->toBe(521);

    // The PDF engine renders the issued document from the same relation.
    $engine   = new DomPDFService([]);
    $template = (new ReflectionMethod($engine, 'getTemplateForInvoice'))->invoke($engine, $issued);
    $data     = (new ReflectionMethod($engine, 'prepareTemplateData'))->invoke($engine, $issued, null, false);
    $html     = (new ReflectionMethod($engine, 'renderTemplate'))->invoke($engine, $template, $data);

    // The VAT breakdown the template prints: one row, base and tax of the
    // visible line only, as the formatted decimals the template prints (gate r7 V1).
    $breakdown = $data['totals']['tax_breakdown'];

    expect($breakdown)->toHaveCount(1)
        ->and($breakdown[0]['base'])->toBe('24.79')
        ->and($breakdown[0]['amount'])->toBe('5.21');

    // The rendered PDF read as tables (gate r8): every row of the items table
    // and of the totals table, as trimmed cell texts, compared whole, so a cell
    // printed elsewhere, a doubled row or a reformatted amount cannot pass.
    $dom      = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($dom);
    $class = fn (string $name): string => "contains(concat(' ', normalize-space(@class), ' '), ' {$name} ')";
    $rows  = fn (string $query): array => array_map(
        fn (DOMNode $tr): array => array_map(
            fn (DOMNode $cell): string => trim((string) preg_replace('/\s+/u', ' ', $cell->textContent)),
            iterator_to_array($xpath->query('./td|./th', $tr)),
        ),
        iterator_to_array($xpath->query($query)),
    );

    $itemRows  = $rows("//table[{$class('items-table')}]/tbody/tr");
    $totalRows = $rows("(//div[{$class('totals-section')}]//table[{$class('totals-table')}])[1]//tr");

    expect($itemRows)->toBe([
        ['Visible line', '1.00', '30.00 €', '21.00%', '5.21 €', '30.00 €'],
    ]);

    // Subtotal and TOTAL print the stored header (41.32 / 50.00), not the visible line: a header/lines mismatch alone is not refused.
    expect($totalRows)->toBe([
        ['Subtotal:', '41.32 €'],
        ['IVA (21.00% s/ 24.79 €):', '5.21 €'],
        ['TOTAL:', '50.00 €'],
    ]);

    // The hidden line's marker is printed nowhere in the document.
    expect($html)->not->toContain(AID2376_R5_HIDDEN_MARKER);
});
