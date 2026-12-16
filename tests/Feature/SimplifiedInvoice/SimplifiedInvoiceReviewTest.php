<?php

declare(strict_types=1);

use AichaDigital\Larabill\Exceptions\InvalidSimplifiedInvoiceRequestException;
use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Services\InvoiceService;
use AichaDigital\Larabill\Tests\Models\TestUser;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * AID-2376 independent review of 20e687a..8ab281a (finding V6/M3): the
 * configured series of another type is compared trimmed, so surrounding
 * spaces in the configuration do not let a simplified document into it.
 */

beforeEach(function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);
    $this->customer = TestUser::factory()->create();
});

it('refuses a simplified invoice in a series configured for another type with surrounding spaces (V6)', function (array $numbering) {
    config($numbering);

    expect(fn () => app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'series'           => 'FAC',
        'billable_user_id' => (string) test()->customer->id,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]))->toThrow(InvalidSimplifiedInvoiceRequestException::class);
    expect(Invoice::query()->count())->toBe(0);
})->with([
    'configured series' => [['larabill.invoice_numbering.series.invoice' => ' FAC ']],
    'legacy prefix'     => [['larabill.invoice_numbering.series.invoice' => null, 'larabill.invoice_numbering.invoice_prefix' => ' FAC ']],
]);
