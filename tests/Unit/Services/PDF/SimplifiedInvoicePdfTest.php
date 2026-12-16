<?php

declare(strict_types=1);

use AichaDigital\Lara100\ValueObjects\FixedDecimal;
use AichaDigital\Larabill\Enums\InvoiceSerieType;
use AichaDigital\Larabill\Enums\InvoiceStatus;
use AichaDigital\Larabill\Enums\TemplateInvoiceType;
use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Models\InvoiceTemplate;
use AichaDigital\Larabill\Models\UserTaxProfile;
use AichaDigital\Larabill\Services\PDF\DomPDFService;
use AichaDigital\Larabill\Services\PDF\FiscalContentValidator;
use AichaDigital\Larabill\Tests\TestCase;
use Illuminate\Contracts\View\Factory;
use Illuminate\Support\Facades\DB;
use Smalot\PdfParser\Parser;

/*
 * AID-2376 — the simplified invoice PDF (RD 1619/2012 art. 7.1): titled
 * «FACTURA SIMPLIFICADA», with number and series, issue date, issuer NIF and
 * name, description, tax rate and total, and NO recipient fiscal block.
 * Selected by the fiscal serie (the single derivation, ADR-011).
 */

function aid2376SimplifiedRow(InvoiceSerieType $serie = InvoiceSerieType::SIMPLIFIED, bool $exempt = false, bool $roi = false, int $tax = 0): Invoice
{
    if (CompanyFiscalConfig::query()->where('is_active', true)->whereNull('valid_until')->doesntExist()) {
        CompanyFiscalConfig::factory()->create();
    }

    UserTaxProfile::factory()->create([
        'owner_user_id' => TestCase::USER_UUID_1,
        'fiscal_name'   => 'Cliente Con Perfil SL',
        'tax_id'        => 'ESB22222222',
        'country_code'  => 'ES',
        'is_exempt_vat' => $exempt,
    ]);

    return Invoice::factory()->create([
        'is_roi_taxed'     => $roi,
        'total_tax_amount' => FixedDecimal::ofUnscaled($tax, 2),
        'fiscal_number'    => 'TIK-2026-000001',
        'serie'            => $serie->value,
        'status'           => InvoiceStatus::DRAFT->value,
        'user_id'          => TestCase::USER_UUID_1,
        'billable_user_id' => TestCase::USER_UUID_1,
        'invoice_date'     => '2026-12-06',
    ])->fresh();
}

function aid2376Render(Invoice $invoice): string
{
    $engine   = new DomPDFService([]);
    $template = (new ReflectionMethod($engine, 'getTemplateForInvoice'))->invoke($engine, $invoice);
    $data     = (new ReflectionMethod($engine, 'prepareTemplateData'))->invoke($engine, $invoice, null, false);

    return (new ReflectionMethod($engine, 'renderTemplate'))->invoke($engine, $template, $data);
}

it('derives the SIMPLIFIED template type from the simplified serie', function () {
    $engine = new DomPDFService([]);
    $type   = (new ReflectionMethod($engine, 'resolveTemplateType'))->invoke($engine, aid2376SimplifiedRow());

    expect($type)->toBe(TemplateInvoiceType::SIMPLIFIED)
        ->and($type->registryKey())->toBe('simplified');
});

it('falls back to the package simplified view', function () {
    $engine = new DomPDFService([]);

    expect((new ReflectionMethod($engine, 'getTemplateForInvoice'))->invoke($engine, aid2376SimplifiedRow()))
        ->toBe('larabill::pdf.invoice.simplified');
});

it('titles the document FACTURA SIMPLIFICADA and prints no recipient fiscal block', function () {
    $html = aid2376Render(aid2376SimplifiedRow());

    expect($html)->toContain('FACTURA SIMPLIFICADA')
        ->and($html)->toContain('TIK-2026-000001')
        ->and($html)->not->toContain('ESB22222222')
        ->and($html)->not->toContain('Cliente Con Perfil SL')
        ->and($html)->not->toContain('Facturar a');
});

it('passes the post-render fiscal content validation', function () {
    $invoice = aid2376SimplifiedRow();
    $engine  = new DomPDFService([]);
    $data    = (new ReflectionMethod($engine, 'prepareTemplateData'))->invoke($engine, $invoice, null, false);

    (new FiscalContentValidator)->validate($invoice, $data, aid2376Render($invoice));

    expect(true)->toBeTrue();
});

it('keeps the ordinary fiscal template for an ordinary invoice', function () {
    $engine = new DomPDFService([]);

    expect((new ReflectionMethod($engine, 'getTemplateForInvoice'))->invoke($engine, aid2376SimplifiedRow(InvoiceSerieType::INVOICE)))
        ->toBe('larabill::pdf.invoice.fiscal');
});

it('resolves every template type to an existing package view (registry <-> members)', function () {
    $engine  = new DomPDFService([]);
    $default = new ReflectionMethod($engine, 'defaultViewFor');
    $views   = app(Factory::class);

    foreach (TemplateInvoiceType::cases() as $type) {
        $view = $default->invoke($engine, $type);
        expect($views->exists($view))->toBeTrue("Template type [{$type->registryKey()}] falls back to a missing view [{$view}].");
    }
});

it('renders a simplified PDF end to end through Invoice::generatePDF() without any registry row (gate r1 F8)', function () {
    // An installation upgraded from 9.6.0: no `simplified` registry row, no
    // seed, no publish. The production entry point must still produce it.
    expect(InvoiceTemplate::query()->where('type', 'simplified')->exists())->toBeFalse();

    $result = aid2376SimplifiedRow()->generatePDF();
    expect($result['success'] ?? false)->toBeTrue();

    $text = (new Parser)->parseFile($result['pdf_path'])->getText();
    expect($text)->toContain('FACTURA SIMPLIFICADA')
        ->and($text)->not->toContain('ESB22222222')
        ->and($text)->not->toContain('Cliente Con Perfil SL');
});

it('prints the reverse-charge mention on a simplified invoice when it applies (gate r1 F5)', function () {
    $html = aid2376Render(aid2376SimplifiedRow(roi: true));

    expect($html)->toContain('Esta factura está sujeta al mecanismo de inversión del sujeto pasivo.')
        ->and($html)->not->toContain('exenta de IVA');
});

it('prints the exempt mention on a simplified invoice when it applies (gate r1 F5)', function () {
    $html = aid2376Render(aid2376SimplifiedRow(exempt: true));

    expect($html)->toContain('Esta factura está exenta de IVA según la normativa fiscal aplicable.')
        ->and($html)->not->toContain('inversión del sujeto pasivo');
});

it('prints neither mention on an ordinary simplified invoice (gate r1 F5)', function () {
    $html = aid2376Render(aid2376SimplifiedRow());

    expect($html)->not->toContain('inversión del sujeto pasivo')
        ->and($html)->not->toContain('exenta de IVA');
});

it('does not call a simplified invoice exempt when it charges VAT (gate r2 V3)', function () {
    $html = aid2376Render(aid2376SimplifiedRow(exempt: true, tax: 630));

    expect($html)->not->toContain('exenta de IVA')
        ->and($html)->not->toContain('inversión del sujeto pasivo');
});

it('does not print the reverse-charge mention when the document charges VAT (gate r2 V3)', function () {
    $html = aid2376Render(aid2376SimplifiedRow(roi: true, tax: 630));

    expect($html)->not->toContain('inversión del sujeto pasivo');
});

it('prints the exempt mention when the exempt document charges no VAT (gate r2 V3)', function () {
    expect(aid2376Render(aid2376SimplifiedRow(exempt: true, tax: 0)))
        ->toContain('Esta factura está exenta de IVA según la normativa fiscal aplicable.');
});

/** A simplified row with real lines whose taxes_applied carry $lineTaxes (cents); the header tax is their sum. */
function aid2376RowWithLines(array $lineTaxes, bool $exempt = true): Invoice
{
    $invoice = aid2376SimplifiedRow(exempt: $exempt, tax: array_sum($lineTaxes));

    // The factory row is born ISSUED, which closes it to line writes through
    // the model: the lines are seeded directly, as a historical row would be.
    foreach ($lineTaxes as $i => $tax) {
        DB::table('invoice_items')->insert([
            'invoice_id'       => $invoice->id,
            'item_type'        => 0,
            'description'      => 'Line '.$i,
            'quantity'         => 100,
            'unit_price'       => 1000,
            'taxable_amount'   => 1000,
            'total_tax_amount' => $tax,
            'total_amount'     => 1000 + $tax,
            'taxes_applied'    => json_encode($tax === 0 ? [] : [['source_rate_id' => null, 'name' => 'IVA', 'rate' => 2100, 'amount' => $tax]]),
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }

    return $invoice->fresh();
}

it('does not call a simplified invoice exempt when its lines carry VAT that cancels in the header (gate r3 V1)', function () {
    $html = aid2376Render(aid2376RowWithLines([630, -630, 0]));

    expect($html)->not->toContain('exenta de IVA')
        ->and($html)->not->toContain('inversión del sujeto pasivo');
});

it('prints no mention on a simplified invoice whose tax total is negative (gate r3 V1)', function () {
    $html = aid2376Render(aid2376RowWithLines([-630]));

    expect($html)->not->toContain('exenta de IVA');
});

it('lists the stock simplified view among the available templates (gate r10 V7)', function () {
    $templates = (new DomPDFService([]))->getAvailableTemplates();

    expect($templates)->toHaveKey('simplified')
        ->and($templates['simplified'])->toBe('larabill::pdf.invoice.simplified')
        ->and(app(Factory::class)->exists($templates['simplified']))->toBeTrue();
});
