<?php

declare(strict_types=1);

use AichaDigital\Larabill\Enums\InvoiceDocumentStatus;
use AichaDigital\Larabill\Enums\InvoiceSerieType;
use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Services\InvoiceService;
use AichaDigital\Larabill\Tests\Integration\Mysql\MysqlIntegrationTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * AID-2376 (gate round 3, D1/D2) — concurrent simplified issuance on a real
 * engine. issue() takes a locking read on the lines of a SIMPLIFIED row.
 *
 * D1: N processes on an absolute-time barrier, each converting and issuing
 * ONE distinct proforma as simplified in a series already in use (warmed by
 * one committed issue): every process succeeds, numbers are consecutive, and
 * the engine counts no deadlock — retried inside issue() or not — on either
 * path (the D1 baseline runs the same conversions as ordinary invoices). The
 * first use of a series is numbering's own race and not what this file
 * measures.
 *
 * D2 (declared limit, C-215): processes that each issue TWO simplified
 * invoices inside ONE transaction may be chosen as deadlock victims (native
 * error 1213 only). The invariant still holds: a committed process has
 * exactly one ISSUED numbered child per proforma, a rolled-back one leaves
 * no child of any status, and the issued numbers have no gap and no
 * duplicate, and at least one process commits.
 *
 * Calibration (gate round 5, V2b): a forced two-row lock cycle has exactly
 * one 1213 victim and the counter D1 reads sees it, so a zero in D1 comes
 * from a live counter on the server the workers use.
 *
 * Children report to files (STD-004). Same harness rules as the other fork
 * tests: no RefreshDatabase, triple-gated.
 */
beforeEach(function () {
    if (getenv('RUN_CONCURRENCY_IT') !== '1') {
        test()->markTestSkipped('concurrency IT disabled (set RUN_CONCURRENCY_IT=1)');
    }

    // Anti-skip guard (gate round 4, V3; AID-264/AID-258): once armed, a
    // missing precondition fails loud, as AdvanceBackedCreditConcurrencyTest.
    if (! function_exists('pcntl_fork')) {
        test()->fail('RUN_CONCURRENCY_IT=1 armed but the pcntl extension is unavailable — the concurrency gate would silently prove nothing.');
    }

    if (! MysqlIntegrationTestCase::mysqlEnvAvailable()) {
        test()->fail('RUN_CONCURRENCY_IT=1 armed but the LARABILL_TEST_MYSQL_* env is not configured — the concurrency gate would silently prove nothing.');
    }

    $this->bootstrap();
});

/**
 * Fork one process per entry of $batches (a list of proforma ids). Each
 * process converts and issues its proformas as $type, inside ONE
 * transaction when it has more than one. Returns one report per process:
 * ['batch' => its proforma ids, 'result' => 'ok:<n>' or
 * 'err:<class>:<native engine error number>'] (gate round 4, V2).
 *
 * @param  list<list<string>>  $batches
 * @return list<array{batch: list<string>, result: string}>
 */
function aid2376ForkSimplifiedIssue(array $batches, string $type = 'simplified'): array
{
    $resultDir = sys_get_temp_dir().'/larabill_aid2376d_'.Str::random(8);
    mkdir($resultDir, 0755, true);
    $start = microtime(true) + 1.0;

    $pids = [];
    foreach ($batches as $ids) {
        $pid = pcntl_fork();

        if ($pid === -1) {
            test()->fail('pcntl_fork failed');
        }

        if ($pid === 0) {
            DB::purge('testing');
            time_sleep_until($start);

            $report = fn (string $result): int|false => file_put_contents(
                $resultDir.'/'.getmypid().'.out',
                (string) json_encode(['batch' => $ids, 'result' => $result]),
            );

            try {
                $run = function () use ($ids, $type): void {
                    foreach ($ids as $id) {
                        app(InvoiceService::class)->convertAndIssue(Invoice::query()->findOrFail($id), ['type' => $type]);
                    }
                };
                count($ids) > 1 ? DB::transaction($run) : $run();
                $report('ok:'.count($ids));
            } catch (Throwable $e) {
                // The engine code travels in the exception or in the one it wraps
                // (Laravel's DeadlockException wraps the QueryException).
                $state = '-';
                for ($x = $e; $x !== null; $x = $x->getPrevious()) {
                    if (($x instanceof PDOException || $x instanceof QueryException) && isset($x->errorInfo[1])) {
                        $state = (string) $x->errorInfo[1];

                        break;
                    }
                }
                $report('err:'.$e::class.':'.$state);
            }
            exit(0);
        }

        $pids[] = $pid;
    }

    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $out = [];
    foreach (glob($resultDir.'/*.out') ?: [] as $file) {
        /** @var array{batch: list<string>, result: string} $decoded */
        $decoded = json_decode((string) file_get_contents($file), true);
        $out[]   = $decoded;
        unlink($file);
    }
    rmdir($resultDir);

    return $out;
}

/** @return list<string> ids of $count fresh 30.00 proformas */
function aid2376FreshProformas(string $userId, int $count): array
{
    $ids = [];
    for ($i = 0; $i < $count; $i++) {
        $ids[] = (string) app(InvoiceService::class)->createProforma([
            'billable_user_id' => $userId,
            'items'            => [['description' => 'Hosting '.$i, 'quantity' => 100, 'base_price' => 3000]],
        ])->id;
    }

    return $ids;
}

/** @return list<int> issued series numbers of $serie, sorted */
function aid2376IssuedNumbers(InvoiceSerieType $serie = InvoiceSerieType::SIMPLIFIED): array
{
    DB::purge('testing');

    $numbers = Invoice::query()
        ->where('serie', $serie->value)
        ->whereNotNull('series_number')
        ->pluck('series_number')
        ->map(fn ($n): int => (int) $n)
        ->sort()
        ->values()
        ->all();

    return $numbers;
}

/**
 * The engine's own deadlock counter (gate round 4, S1; C-218): issue() runs
 * DB::transaction(..., 3), so a deadlock retried inside it never reaches a
 * child's report. The counter is server-wide, read before and after the forks.
 *
 * Path 1: INNODB_METRICS `lock_deadlocks` on the test connection (MariaDB as
 * the test user; CI's root user). Path 2, only on error 1227 (no PROCESS
 * privilege): an optional metrics connection, same host and port, from
 * LARABILL_TEST_MYSQL_METRICS_USER / _PASSWORD, used for this SELECT only.
 * Neither readable while armed → fail, never skip.
 *
 * @return array{count: int, path: string}
 */
function aid2376DeadlockCounter(): array
{
    $sql = "SELECT `COUNT` AS c FROM information_schema.INNODB_METRICS WHERE NAME = 'lock_deadlocks'";

    try {
        $row = DB::connection('testing')->selectOne($sql);
        if ($row === null) {
            test()->fail('The engine exposes no INNODB_METRICS lock_deadlocks counter.');
        }

        return ['count' => (int) $row->c, 'path' => 'test connection'];
    } catch (QueryException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) !== 1227) {
            throw $e;
        }
    }

    $user = env('LARABILL_TEST_MYSQL_METRICS_USER');
    if (! is_string($user) || $user === '') {
        test()->fail('The test user cannot read INNODB_METRICS (1227) and LARABILL_TEST_MYSQL_METRICS_USER / LARABILL_TEST_MYSQL_METRICS_PASSWORD are not set — the deadlock assertion would silently prove nothing.');
    }

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s', config('database.connections.testing.host'), config('database.connections.testing.port')),
        $user,
        (string) env('LARABILL_TEST_MYSQL_METRICS_PASSWORD', ''),
    );
    $count = $pdo->query($sql)?->fetchColumn();
    if ($count === false || $count === null) {
        test()->fail('The engine exposes no INNODB_METRICS lock_deadlocks counter.');
    }

    return ['count' => (int) $count, 'path' => 'metrics connection'];
}

/**
 * Warm the series (C-222): convert and issue ONE proforma of $type and
 * commit, so the series control row exists before the forks. The first use
 * of a series is numbering's own race, not what this file measures.
 */
function aid2376WarmSeries(string $userId, string $type): void
{
    [$id] = aid2376FreshProformas($userId, 1);
    $warm = app(InvoiceService::class)->convertAndIssue(Invoice::query()->findOrFail($id), ['type' => $type]);

    expect((int) $warm->invoice->series_number)->toBe(1);
}

/** @param list<array{batch: list<string>, result: string}> $reports */
function aid2376Trace(string $label, array $reports, int $delta, string $path): void
{
    if (getenv('AID2376_D_REPORT') === '1') {
        fwrite(STDERR, sprintf("\n[%s] deadlocks=%d via %s | %s\n", $label, $delta, $path, implode(' ', array_column($reports, 'result'))));
    }
}

it('D1: six concurrent simplified issues of distinct proformas all succeed with consecutive numbers', function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null]);
    $user = $this->seedUser();
    aid2376WarmSeries($user, 'simplified');
    $ids = aid2376FreshProformas($user, 6);

    $before  = aid2376DeadlockCounter();
    $reports = aid2376ForkSimplifiedIssue(array_map(fn (string $id): array => [$id], $ids));
    $after   = aid2376DeadlockCounter();
    $delta   = $after['count'] - $before['count'];
    aid2376Trace('D1', $reports, $delta, $after['path']);

    expect(array_column($reports, 'result'))->toBe(array_fill(0, 6, 'ok:1'))
        ->and(aid2376IssuedNumbers())->toBe(range(1, 7))
        ->and($delta)->toBe(0);
})->group('concurrency');

it('D1 baseline: the same six conversions as ordinary invoices (no locking read)', function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null]);
    $user = $this->seedUser();
    aid2376WarmSeries($user, 'invoice');
    $ids = aid2376FreshProformas($user, 6);

    $before  = aid2376DeadlockCounter();
    $reports = aid2376ForkSimplifiedIssue(array_map(fn (string $id): array => [$id], $ids), 'invoice');
    $after   = aid2376DeadlockCounter();
    $delta   = $after['count'] - $before['count'];
    aid2376Trace('D1-baseline', $reports, $delta, $after['path']);

    expect(array_column($reports, 'result'))->toBe(array_fill(0, 6, 'ok:1'))
        ->and(aid2376IssuedNumbers(InvoiceSerieType::INVOICE))->toBe(range(1, 7))
        ->and($delta)->toBe(0);
})->group('concurrency');

it('D2: transactions that issue two simplified invoices commit both or neither, with no gap or duplicate', function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null]);
    $ids     = aid2376FreshProformas($this->seedUser(), 8);
    $batches = array_chunk($ids, 2);

    $before  = aid2376DeadlockCounter();
    $reports = aid2376ForkSimplifiedIssue($batches);
    $after   = aid2376DeadlockCounter();
    $delta   = $after['count'] - $before['count'];
    aid2376Trace('D2', $reports, $delta, $after['path']);

    DB::purge('testing');
    expect($reports)->toHaveCount(count($batches));

    $committed = 0;
    $failed    = 0;
    foreach ($reports as $report) {
        if ($report['result'] === 'ok:2') {
            $committed++;

            // Each proforma of a committed batch: exactly ONE child, ISSUED and numbered.
            foreach ($report['batch'] as $proformaId) {
                $children = Invoice::query()->where('proforma_id', $proformaId)->get();
                expect($children)->toHaveCount(1)
                    ->and($children->first()->invoice_document_status)->toBe(InvoiceDocumentStatus::ISSUED)
                    ->and($children->first()->series_number)->not->toBeNull();
            }

            continue;
        }

        $failed++;

        // A failure is accepted only as a deadlock victim: native error 1213.
        expect($report['result'])->toEndWith(':1213');

        // A rolled-back batch leaves no child of any status.
        expect(Invoice::query()->whereIn('proforma_id', $report['batch'])->count())->toBe(0);
    }

    // Progress (gate round 5, V2a): each deadlock cycle the engine breaks
    // loses ONE victim, and the last process standing has no one left to
    // deadlock with, so it cannot be one. Zero committed batches is a defect.
    expect($committed)->toBeGreaterThanOrEqual(1);

    // No gap, no duplicate: the numbers are exactly 1..2k.
    expect(aid2376IssuedNumbers())->toBe(range(1, 2 * $committed));

    // Sensitivity of the counter (C-218): every victim is one deadlock the engine counted.
    expect($delta)->toBeGreaterThanOrEqual($failed);
})->group('concurrency');

it('calibrates the deadlock counter: a forced two-row lock cycle has exactly one 1213 victim and the counter sees it', function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null]);
    [$x, $y] = aid2376FreshProformas($this->seedUser(), 2);

    // Gate round 5, V2b: the counter D1 reads must be alive on the server the
    // workers use, whether or not D2 happens to have a victim. P1 locks X then
    // Y, P2 locks Y then X, each by primary key in ONE transaction (no retry):
    // the engine must break the cycle with one 1213 victim.
    $resultDir = sys_get_temp_dir().'/larabill_aid2376cal_'.Str::random(8);
    mkdir($resultDir, 0755, true);
    $start = microtime(true) + 1.0;

    $before = aid2376DeadlockCounter();
    $pids   = [];
    foreach ([[$x, $y], [$y, $x]] as $order) {
        $pid = pcntl_fork();
        if ($pid === -1) {
            test()->fail('pcntl_fork failed');
        }

        if ($pid === 0) {
            DB::purge('testing');
            time_sleep_until($start);

            $result = 'ok';
            try {
                DB::beginTransaction();
                Invoice::query()->whereKey($order[0])->lockForUpdate()->firstOrFail();
                usleep(300_000);
                Invoice::query()->whereKey($order[1])->lockForUpdate()->firstOrFail();
                DB::commit();
            } catch (Throwable $e) {
                $result = 'err:-';
                for ($ex = $e; $ex !== null; $ex = $ex->getPrevious()) {
                    if (($ex instanceof PDOException || $ex instanceof QueryException) && isset($ex->errorInfo[1])) {
                        $result = 'err:'.$ex->errorInfo[1];

                        break;
                    }
                }
                try {
                    DB::rollBack();
                } catch (Throwable) {
                    // The victim's transaction is already rolled back by the engine.
                }
            }
            file_put_contents($resultDir.'/'.getmypid().'.out', $result);
            exit(0);
        }

        $pids[] = $pid;
    }

    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $results = [];
    foreach (glob($resultDir.'/*.out') ?: [] as $file) {
        $results[] = (string) file_get_contents($file);
        unlink($file);
    }
    rmdir($resultDir);
    sort($results);

    $after = aid2376DeadlockCounter();
    $delta = $after['count'] - $before['count'];
    if (getenv('AID2376_D_REPORT') === '1') {
        fwrite(STDERR, sprintf("\n[calibration] deadlocks=%d via %s | %s\n", $delta, $after['path'], implode(' ', $results)));
    }

    expect($results)->toBe(['err:1213', 'ok'])
        ->and($delta)->toBeGreaterThanOrEqual(1);
})->group('concurrency');
