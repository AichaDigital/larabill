<?php

declare(strict_types=1);

use AichaDigital\Lara100\ValueObjects\FixedDecimal;
use AichaDigital\Larabill\Enums\InvoiceDocumentStatus;
use AichaDigital\Larabill\Enums\InvoiceSerieType;
use AichaDigital\Larabill\Enums\InvoiceStatus;
use AichaDigital\Larabill\Enums\PaymentMethod;
use AichaDigital\Larabill\Exceptions\SimplifiedInvoiceLimitExceededException;
use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Models\TaxGroup;
use AichaDigital\Larabill\Models\TaxRate;
use AichaDigital\Larabill\Services\InvoiceNumberingService;
use AichaDigital\Larabill\Services\InvoiceService;
use AichaDigital\Larabill\Services\PaymentService;
use AichaDigital\Larabill\Tests\Models\TestUser;
use AichaDigital\Larabill\ValueObjects\Allocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
 * AID-2376 — the simplified invoice (RD 1619/2012 art. 4.1.a, 7.1): a fiscal
 * document of the SIMPLIFIED type, numbered in its own series, limited to
 * 400.00 EUR VAT included ("no exceda"), reachable by direct creation and by
 * the proforma conversion with the same word, `type => 'simplified'`.
 */

beforeEach(function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);
    $this->customer = TestUser::factory()->create();
});

/** @param int $baseCents base-100 base price of one unit, no tax lines */
function aid2376Simplified(int $baseCents): Invoice
{
    return app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting renewal', 'quantity' => 100, 'base_price' => $baseCents]],
    ]);
}

function aid2376Proforma(int $baseCents): Invoice
{
    return app(InvoiceService::class)->createProforma([
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting renewal', 'quantity' => 100, 'base_price' => $baseCents]],
    ]);
}

function aid2376IssuedSimplifiedCount(): int
{
    return Invoice::query()
        ->where('serie', InvoiceSerieType::SIMPLIFIED->value)
        ->whereNotNull('series_number')
        ->count();
}

it('issues a 30.00 EUR simplified invoice without NIF numbered in the TIK series', function () {
    $invoice = aid2376Simplified(3000);

    expect($invoice->serie)->toBe(InvoiceSerieType::SIMPLIFIED)
        ->and($invoice->invoice_document_status)->toBe(InvoiceDocumentStatus::ISSUED)
        ->and($invoice->prefix)->toBe('TIK')
        ->and($invoice->series_number)->toBe(1)
        ->and($invoice->total_amount->unscaledValue())->toBe(3000);
});

it('collects a simplified invoice through openForCollection and receive', function () {
    $invoice = aid2376Simplified(3000);
    app(InvoiceService::class)->openForCollection($invoice);

    app(PaymentService::class)->receive(
        (string) test()->customer->id,
        FixedDecimal::ofUnscaled(3000, 2),
        'EUR',
        now(),
        PaymentMethod::BankTransfer,
        'transfer-1',
        'operator',
        [new Allocation((string) $invoice->id, FixedDecimal::ofUnscaled(3000, 2))],
    );

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::PAID)
        ->and($invoice->fresh()->serie)->toBe(InvoiceSerieType::SIMPLIFIED); // gate r1 F8
});

it('converts a proforma with type simplified into a TIK invoice', function () {
    $result = app(InvoiceService::class)->convertAndIssue(aid2376Proforma(3000), ['type' => 'simplified']);

    expect($result->invoice->serie)->toBe(InvoiceSerieType::SIMPLIFIED)
        ->and($result->invoice->prefix)->toBe('TIK')
        ->and($result->invoice->invoice_document_status)->toBe(InvoiceDocumentStatus::ISSUED);
});

it('still converts a proforma without the option into an ordinary FAC invoice', function () {
    $result = app(InvoiceService::class)->convertAndIssue(aid2376Proforma(3000));

    expect($result->invoice->serie)->toBe(InvoiceSerieType::INVOICE)
        ->and($result->invoice->prefix)->toBe('FAC');
});

it('rejects an unknown conversion type', function () {
    app(InvoiceService::class)->convertAndIssue(aid2376Proforma(3000), ['type' => 'rectificative']);
})->throws(InvalidArgumentException::class);

it('accepts exactly 400.00 EUR VAT included', function () {
    expect(aid2376Simplified(40000)->invoice_document_status)->toBe(InvoiceDocumentStatus::ISSUED);
});

it('refuses a simplified invoice of 400.01 EUR', function () {
    aid2376Simplified(40001);
})->throws(SimplifiedInvoiceLimitExceededException::class);

it('refuses a simplified invoice of 450.00 EUR and consumes no number', function () {
    expect(fn () => aid2376Simplified(45000))->toThrow(SimplifiedInvoiceLimitExceededException::class);

    expect(aid2376IssuedSimplifiedCount())->toBe(0)
        ->and(aid2376Simplified(3000)->series_number)->toBe(1);
});

it('refuses at issue a simplified DRAFT row created directly on the model, consuming no number', function () {
    // The consumer's manual screen writes the row itself (Invoice::create),
    // never through createInvoice(): the guard must live in issue().
    $draft = Invoice::factory()->unissuedDraft()->create([
        'serie'            => InvoiceSerieType::SIMPLIFIED->value,
        'prefix'           => 'TIK',
        'user_id'          => (string) test()->customer->id,
        'billable_user_id' => (string) test()->customer->id,
        'taxable_amount'   => FixedDecimal::ofUnscaled(33059, 2),
        'total_tax_amount' => FixedDecimal::ofUnscaled(6942, 2),
        'total_amount'     => FixedDecimal::ofUnscaled(40001, 2),
    ]);

    expect(fn () => app(InvoiceService::class)->issue($draft))->toThrow(SimplifiedInvoiceLimitExceededException::class);

    $fresh = $draft->fresh();
    expect($fresh->invoice_document_status)->toBe(InvoiceDocumentStatus::DRAFT)
        ->and($fresh->series_number)->toBeNull()
        ->and(aid2376IssuedSimplifiedCount())->toBe(0);
});

it('refuses the conversion of a proforma above the limit into a simplified invoice', function () {
    $proforma = aid2376Proforma(45000);

    expect(fn () => app(InvoiceService::class)->convertAndIssue($proforma, ['type' => 'simplified']))
        ->toThrow(SimplifiedInvoiceLimitExceededException::class);

    // Refused before the conversion writes: no child, proforma untouched.
    $fresh = $proforma->fresh();
    expect(aid2376IssuedSimplifiedCount())->toBe(0)
        ->and(Invoice::query()->count())->toBe(1)
        ->and($fresh->converted_invoice_id)->toBeNull()
        ->and($fresh->status)->toBe(InvoiceStatus::DRAFT);
});

it('answers the pre-charge check exactly as the issue-time guard', function (int $cents, bool $fits) {
    $service = app(InvoiceService::class);

    expect($service->fitsSimplifiedInvoice(FixedDecimal::ofUnscaled($cents, 2)))->toBe($fits)
        ->and($service->fitsSimplifiedInvoice(aid2376Proforma($cents)))->toBe($fits);

    $issued = true;
    try {
        aid2376Simplified($cents);
    } catch (SimplifiedInvoiceLimitExceededException) {
        $issued = false;
    }

    expect($issued)->toBe($fits);
})->with([
    '400.00' => [40000, true],
    '400.01' => [40001, false],
    '450.00' => [45000, false],
]);

it('keeps the pre-charge check free of side effects', function () {
    $proforma = aid2376Proforma(45000);
    $row      = fn (): array => (array) DB::table('invoices')->where('id', $proforma->id)->first();
    $before   = $row();

    // Gate r1 F8: no write of any kind, on any table.
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (! preg_match('/^\s*select\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });

    app(InvoiceService::class)->fitsSimplifiedInvoice($proforma);
    app(InvoiceService::class)->fitsSimplifiedInvoice(FixedDecimal::ofUnscaled(45000, 2));

    expect($writes)->toBe([])
        ->and($row())->toBe($before)
        ->and(Invoice::query()->count())->toBe(1);
});

it('reads the limit from config', function () {
    config()->set('larabill.simplified_invoice.max_total', 5000);

    expect(app(InvoiceService::class)->fitsSimplifiedInvoice(FixedDecimal::ofUnscaled(5001, 2)))->toBeFalse();
    expect(fn () => aid2376Simplified(5001))->toThrow(SimplifiedInvoiceLimitExceededException::class);
    expect(aid2376Simplified(5000)->serie)->toBe(InvoiceSerieType::SIMPLIFIED);
});

it('does not apply the limit to an ordinary invoice', function () {
    $invoice = app(InvoiceService::class)->createInvoice([
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Dedicated server', 'quantity' => 100, 'base_price' => 45000]],
    ]);

    expect($invoice->serie)->toBe(InvoiceSerieType::INVOICE)
        ->and($invoice->invoice_document_status)->toBe(InvoiceDocumentStatus::ISSUED);
});

it('applies the 400.00 default when the published config has no simplified_invoice key', function () {
    // A consumer that published config/larabill.php before 9.8.0: mergeConfigFrom()
    // is shallow, so the key is simply absent.
    $config = config('larabill');
    unset($config['simplified_invoice']);
    config()->set('larabill', $config);

    $service = app(InvoiceService::class);
    expect(config()->has('larabill.simplified_invoice'))->toBeFalse()
        ->and($service->fitsSimplifiedInvoice(FixedDecimal::ofUnscaled(40000, 2)))->toBeTrue()
        ->and($service->fitsSimplifiedInvoice(FixedDecimal::ofUnscaled(40001, 2)))->toBeFalse();
});

it('fails loud on a limit that is not a positive integer', function (mixed $value) {
    config()->set('larabill.simplified_invoice.max_total', $value);

    app(InvoiceService::class)->fitsSimplifiedInvoice(FixedDecimal::ofUnscaled(100, 2));
})->throws(InvalidArgumentException::class)->with([
    'zero'     => [0],
    'negative' => [-1],
    'string'   => ['400.00'],
    'float'    => [400.0],
    'null'     => [null],
]);

// Gate r1 F8: the VAT-inclusive boundary with real tax, through createInvoice().
it('compares the VAT-included total: 330.58 + 21 % is accepted, 330.59 + 21 % refused', function () {
    $group = TaxGroup::factory()->create(['name' => 'IVA General 21%']);
    $rate  = TaxRate::factory()->create(['name' => 'IVA General 21%', 'rate' => 2100]);
    $group->taxRates()->attach($rate->id);

    $make = fn (int $base): Invoice => app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => $base, 'tax_group_id' => $group->id]],
    ]);

    $ok = $make(33058);
    expect($ok->taxable_amount->unscaledValue())->toBe(33058)
        ->and($ok->total_tax_amount->unscaledValue())->toBe(6942)
        ->and($ok->invoice_document_status)->toBe(InvoiceDocumentStatus::ISSUED);

    expect(fn () => $make(33059))->toThrow(SimplifiedInvoiceLimitExceededException::class);
});

// Gate r1 F8: the refusal happens before the numbering service is asked.
it('never calls the numbering service for a refused simplified issue', function () {
    $draft = app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'status'           => 'draft',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 45000]],
    ]);

    $spy = $this->spy(InvoiceNumberingService::class);
    app()->forgetInstance(InvoiceService::class);

    expect(fn () => app(InvoiceService::class)->issue($draft))->toThrow(SimplifiedInvoiceLimitExceededException::class);

    $spy->shouldNotHaveReceived('generateNumberInTransaction');
    $spy->shouldNotHaveReceived('generateNumber');
});

// Gate r1 F8: a PAID proforma converts into a simplified invoice.
it('converts a PAID proforma into a simplified invoice', function () {
    $proforma = aid2376Proforma(3000);
    $proforma->forceFill(['status' => InvoiceStatus::PAID->value])->saveQuietly();
    expect($proforma->fresh()->status)->toBe(InvoiceStatus::PAID);

    $invoice = app(InvoiceService::class)->convertAndIssue($proforma->fresh(), ['type' => 'simplified'])->invoice;

    expect($invoice->serie)->toBe(InvoiceSerieType::SIMPLIFIED)
        ->and($invoice->invoice_document_status)->toBe(InvoiceDocumentStatus::ISSUED);
});
