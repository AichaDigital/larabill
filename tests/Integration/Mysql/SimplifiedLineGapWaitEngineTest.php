<?php

declare(strict_types=1);

use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Services\InvoiceService;
use AichaDigital\Larabill\Tests\Integration\Mysql\MysqlIntegrationTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * AID-2376 gate round 4, S2, on a real engine: while a transaction that
 * issued a SIMPLIFIED invoice stays open, does another connection wait to
 * insert the first line of an unrelated draft B (no lines) whose id sorts
 * after A's in the invoice_id index? Connection A issues draft A and keeps
 * its transaction open; connection B, with
 * innodb_lock_wait_timeout = 2, inserts B's first line; then A commits and B
 * inserts again. The ordinary invoice is the baseline (no locking read).
 *
 * Measured (C-219, 10 runs per engine, MySQL 8.4 and MariaDB 11.4): when no
 * other invoice's lines sit between A and B in the invoice_id index, B waits
 * (1205 at the 2 s timeout) in every run and inserts at once after A commits;
 * when a draft C with lines sits between them, B inserts at once; the
 * ordinary invoice inserts at once. B never gets a line: an earlier fixture
 * deleted B's line, and the delete-marked index entry it left until purge
 * made the outcome vary between runs (C-217: 8 of 13 and 12 of 13 waits).
 */

const AID2376_GAP_SECOND = 'testing_gap_second';

beforeEach(function () {
    if (! MysqlIntegrationTestCase::mysqlEnvAvailable()) {
        test()->markTestSkipped('LARABILL_TEST_MYSQL_* env not configured');
    }

    $this->bootstrap();
    $this->customer = $this->seedUser();

    config(['database.connections.'.AID2376_GAP_SECOND => config('database.connections.testing')]);
    DB::purge(AID2376_GAP_SECOND);
});

afterEach(function () {
    if (! MysqlIntegrationTestCase::mysqlEnvAvailable()) {
        return;
    }
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    DB::purge(AID2376_GAP_SECOND);
});

/** Insert a draft's first line on $connection: 'immediate' or 'err:<native error>'. */
function aid2376InsertFirstLine(string $invoiceId, string $connection = AID2376_GAP_SECOND): string
{
    try {
        DB::connection($connection)->table('invoice_items')->insert([
            'invoice_id'       => $invoiceId,
            'item_type'        => 0,
            'description'      => 'First line of B',
            'quantity'         => 100,
            'unit_price'       => 1000,
            'taxable_amount'   => 1000,
            'total_tax_amount' => 0,
            'total_amount'     => 1000,
            'taxes_applied'    => json_encode([]),
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        return 'immediate';
    } catch (QueryException $e) {
        return 'err:'.($e->errorInfo[1] ?? '-');
    }
}

it('measures the wait of a line insert on a draft that sorts after the issued one while an issue stays open', function (string $type, bool $between, string $whileOpen) {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);

    // Drafts born without lines; the roles come from the engine's own order
    // of the ids (MariaDB's native uuid does not sort like the text): A the
    // lowest, B the highest, C (if any) between them. Lines are then
    // inserted for A (and C) — B never gets one, so no index entry is
    // deleted at its position.
    $drafts = [];
    for ($i = 0; $i < ($between ? 3 : 2); $i++) {
        $drafts[] = (string) app(InvoiceService::class)->createInvoice([
            'type'             => $type,
            'status'           => 'draft',
            'billable_user_id' => test()->customer,
            'items'            => [],
        ])->id;
    }
    $ordered = Invoice::query()->whereIn('id', $drafts)->orderBy('id')->pluck('id')->map(fn ($id): string => (string) $id)->all();
    $aId     = $ordered[0];
    $bId     = (string) end($ordered);

    foreach (array_slice($ordered, 0, -1) as $withLine) {
        expect(aid2376InsertFirstLine($withLine, 'testing'))->toBe('immediate');
    }
    expect(DB::table('invoice_items')->select('invoice_id')->distinct()->orderBy('invoice_id')->pluck('invoice_id')->map(fn ($id): string => (string) $id)->all())
        ->toBe(array_slice($ordered, 0, -1));

    DB::connection(AID2376_GAP_SECOND)->statement('SET SESSION innodb_lock_wait_timeout = 2');

    // Connection A: issue A and keep the transaction open.
    DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    DB::beginTransaction();
    app(InvoiceService::class)->issue(Invoice::query()->findOrFail($aId));

    $started = microtime(true);
    $open    = aid2376InsertFirstLine($bId);
    $waited  = microtime(true) - $started;

    DB::commit();
    $afterCommit = aid2376InsertFirstLine($bId);

    if (getenv('AID2376_D_REPORT') === '1') {
        fwrite(STDERR, sprintf("\n[S2 %s%s] while A open: %s after %.2fs | after A commits: %s\n", $type, $between ? '+C' : '', $open, $waited, $afterCommit));
    }

    expect($open)->toBe($whileOpen)
        ->and($afterCommit)->toBe('immediate');
})->with([
    'simplified, nothing between A and B'          => ['simplified', false, 'err:1205'],
    'simplified, a draft with lines between'       => ['simplified', true, 'immediate'],
    'ordinary invoice (baseline), nothing between' => ['invoice', false, 'immediate'],
]);
