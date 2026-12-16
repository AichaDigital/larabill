<?php

declare(strict_types=1);

use AichaDigital\Lara100\ValueObjects\FixedDecimal;
use AichaDigital\Larabill\Enums\InvoiceSerieType;
use AichaDigital\Larabill\Exceptions\SimplifiedInvoiceLimitExceededException;
use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Models\InvoiceItem;
use AichaDigital\Larabill\Services\InvoiceService;
use AichaDigital\Larabill\Tests\Integration\Mysql\MysqlIntegrationTestCase;
use Illuminate\Support\Facades\DB;

/*
 * AID-2376 gate round 2, S1, on a real engine: a caller whose REPEATABLE READ
 * snapshot was pinned before another connection raised a line of a
 * simplified draft above the limit must not get that draft numbered. The
 * line sum read by the issue-time guard has to see the committed lines.
 * Same two-connection shape as CallerSnapshotGuardEngineTest (AID-1884).
 */

const AID2376_ENGINE_SECOND = 'testing_second';

beforeEach(function () {
    if (! MysqlIntegrationTestCase::mysqlEnvAvailable()) {
        test()->markTestSkipped('LARABILL_TEST_MYSQL_* env not configured');
    }

    $this->bootstrap();
    $this->customer = $this->seedUser();

    config(['database.connections.'.AID2376_ENGINE_SECOND => config('database.connections.testing')]);
    DB::purge(AID2376_ENGINE_SECOND);
});

afterEach(function () {
    if (! MysqlIntegrationTestCase::mysqlEnvAvailable()) {
        return;
    }
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    DB::purge(AID2376_ENGINE_SECOND);
});

it('does not number a simplified draft whose line another connection raised above the limit', function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);

    $draft = app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'status'           => 'draft',
        'billable_user_id' => $this->customer,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);
    $itemId = (string) InvoiceItem::query()->where('invoice_id', $draft->id)->value('id');

    // A pins its snapshot with a plain read inside a transaction.
    DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    DB::beginTransaction();
    InvoiceItem::query()->where('invoice_id', $draft->id)->count();

    // B raises the line to 500.00 through the model and commits.
    $primary = DB::getDefaultConnection();
    DB::setDefaultConnection(AID2376_ENGINE_SECOND);
    try {
        $item               = InvoiceItem::query()->findOrFail($itemId);
        $item->total_amount = FixedDecimal::ofUnscaled(50000, 2);
        $item->save();
    } finally {
        DB::setDefaultConnection($primary);
    }

    // A issues; a call that returns is committed, as a real caller would.
    $thrown = null;
    try {
        app(InvoiceService::class)->issue($draft);
        DB::commit();
    } catch (Throwable $e) {
        $thrown = $e;
        DB::rollBack();
    }

    // Fresh connection: did an over-limit simplified invoice get a number?
    DB::purge(AID2376_ENGINE_SECOND);
    DB::setDefaultConnection(AID2376_ENGINE_SECOND);
    try {
        $fresh   = Invoice::query()->findOrFail($draft->id);
        $lineSum = (int) DB::table('invoice_items')->where('invoice_id', $draft->id)->sum('total_amount');
    } finally {
        DB::setDefaultConnection($primary);
    }

    expect($lineSum)->toBe(50000)
        ->and($fresh->serie)->toBe(InvoiceSerieType::SIMPLIFIED)
        ->and($fresh->series_number)->toBeNull()
        ->and($thrown)->toBeInstanceOf(SimplifiedInvoiceLimitExceededException::class);
});

it('freezes the tax data of the lines it checked, not of the caller snapshot (gate r3 S1 issuance)', function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);

    $draft = app(InvoiceService::class)->createInvoice([
        'type'             => 'simplified',
        'status'           => 'draft',
        'billable_user_id' => $this->customer,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);
    $itemId = (string) InvoiceItem::query()->where('invoice_id', $draft->id)->value('id');

    // A pins its snapshot (untaxed 30.00 line).
    DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    DB::beginTransaction();
    InvoiceItem::query()->where('invoice_id', $draft->id)->get();

    // B adds 6.30 VAT to the line, recalculates the header, commits: 36.30 < 400.00.
    $primary = DB::getDefaultConnection();
    DB::setDefaultConnection(AID2376_ENGINE_SECOND);
    try {
        $item                   = InvoiceItem::query()->findOrFail($itemId);
        $item->total_tax_amount = FixedDecimal::ofUnscaled(630, 2);
        $item->total_amount     = FixedDecimal::ofUnscaled(3630, 2);
        $item->taxes_applied    = [['source_rate_id' => null, 'name' => 'IVA 21%', 'rate' => 2100, 'amount' => 630]];
        $item->save();

        $header = Invoice::query()->findOrFail($draft->id);
        $header->calculateTotals()->save();
    } finally {
        DB::setDefaultConnection($primary);
    }

    $issued = app(InvoiceService::class)->issue($draft);
    DB::commit();

    $rules = $issued->fresh()->getFiscalSnapshotData()['tax_rules_applied'] ?? [];

    expect($issued->fresh()->series_number)->not->toBeNull()
        ->and(array_sum(array_column($rules, 'amount')))->toBe(630);
});
