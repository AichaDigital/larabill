<?php

declare(strict_types=1);

use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Services\InvoiceService;
use AichaDigital\Larabill\Tests\Integration\Mysql\MysqlIntegrationTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * AID-2376 gate round 5, S1, deterministic and on a real engine (no fork):
 * the conversion pre-check of a simplified child is a PLAIN read of the
 * proforma's lines (gate round 3, V2: a range locking read followed by
 * inserting the child's lines is the gap-lock deadlock pattern). issue() is
 * the single point that reads the lines with a locking read — exactly once.
 * Counted with a query listener on the test connection, so a reintroduced
 * locking read in the conversion turns this red in every run, which the
 * fork race D1 cannot promise. A second case runs the wrapper
 * convertAndIssue() under the same listener: exactly one locking read in the
 * whole call (gate round 6, S1).
 *
 * Reach of the listener: it counts statements on the framework's
 * connections. A statement on a raw PDO handle (or a lock spelled so the
 * pattern misses it) is outside its reach; D1 remains the engine-level
 * measurement of the conversion's locks.
 */

beforeEach(function () {
    if (! MysqlIntegrationTestCase::mysqlEnvAvailable()) {
        test()->markTestSkipped('LARABILL_TEST_MYSQL_* env not configured');
    }

    $this->bootstrap();
    $this->customer = $this->seedUser();
});

it('converts a proforma to a simplified child with zero locking reads of invoice_items, and issue() takes exactly one', function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);
    $proforma = app(InvoiceService::class)->createProforma([
        'billable_user_id' => test()->customer,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);

    /** @var list<string> $locking */
    $locking = [];
    DB::connection('testing')->listen(function (QueryExecuted $query) use (&$locking): void {
        if (preg_match('/\binvoice_items\b/i', $query->sql)                                                === 1
            && preg_match('/\bfor\s+update\b|\bfor\s+share\b|\block\s+in\s+share\s+mode\b/i', $query->sql) === 1) {
            $locking[] = $query->sql;
        }
    });

    $child = app(InvoiceService::class)
        ->convertProformaToInvoice(Invoice::query()->findOrFail($proforma->id), ['type' => 'simplified'])
        ->invoice;
    $duringConversion = $locking;

    $locking     = [];
    $issued      = app(InvoiceService::class)->issue($child);
    $duringIssue = $locking;

    if (getenv('AID2376_D_REPORT') === '1') {
        fwrite(STDERR, sprintf("\n[S1] conversion=%d issue=%d\n", count($duringConversion), count($duringIssue)));
    }

    expect($duringConversion)->toBe([])
        ->and($duringIssue)->toHaveCount(1)
        ->and($issued->series_number)->not->toBeNull();
});

it('runs convertAndIssue() for a simplified child with exactly one locking read of invoice_items in the whole call (gate r6 S1)', function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null, 'currency' => 'EUR']);
    $proforma = app(InvoiceService::class)->createProforma([
        'billable_user_id' => test()->customer,
        'items'            => [['description' => 'Hosting', 'quantity' => 100, 'base_price' => 3000]],
    ]);

    /** @var list<string> $locking */
    $locking = [];
    DB::connection('testing')->listen(function (QueryExecuted $query) use (&$locking): void {
        if (preg_match('/\binvoice_items\b/i', $query->sql)                                                === 1
            && preg_match('/\bfor\s+update\b|\bfor\s+share\b|\block\s+in\s+share\s+mode\b/i', $query->sql) === 1) {
            $locking[] = $query->sql;
        }
    });

    $issued = app(InvoiceService::class)
        ->convertAndIssue(Invoice::query()->findOrFail($proforma->id), ['type' => 'simplified'])
        ->invoice;

    if (getenv('AID2376_D_REPORT') === '1') {
        fwrite(STDERR, sprintf("\n[S1 wrapper] locking=%d\n", count($locking)));
    }

    expect($locking)->toHaveCount(1)
        ->and($issued->series_number)->not->toBeNull();
});
