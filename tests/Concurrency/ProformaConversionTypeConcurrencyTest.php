<?php

declare(strict_types=1);

use AichaDigital\Larabill\Exceptions\ConversionTypeMismatchException;
use AichaDigital\Larabill\Models\CompanyFiscalConfig;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Services\InvoiceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * AID-2376 (gate round 1, S1) — concurrent conversions of ONE proforma that
 * ask for DIFFERENT fiscal types. Under the proforma lock exactly one child
 * is created; the requests of the winner's type converge on it and the
 * requests of the other type are refused with ConversionTypeMismatchException.
 * Children start together on an absolute-time barrier and report their
 * outcome to files (STD-004). Same harness rules as
 * ProformaConversionConcurrencyTest: no RefreshDatabase, triple-gated.
 */
beforeEach(function () {
    if (getenv('RUN_CONCURRENCY_IT') !== '1') {
        test()->markTestSkipped('concurrency IT disabled (set RUN_CONCURRENCY_IT=1)');
    }

    // Anti-skip guard (gate round 4, V3): once armed, a missing pcntl fails loud.
    if (! function_exists('pcntl_fork')) {
        test()->fail('RUN_CONCURRENCY_IT=1 armed but the pcntl extension is unavailable — the concurrency gate would silently prove nothing.');
    }

    // Schema committed via artisan migrate (no RefreshDatabase wraps this).
    $this->bootstrap();
});

/**
 * AID-2376 (gate round 1, S1): forked conversions of ONE proforma asking for
 * DIFFERENT fiscal types. Child $i asks for $types[$i]. Returns, per child,
 * 'ok:<id>:<serie>' or 'err:<class>'.
 *
 * @param  list<string>  $types
 * @return list<string>
 */
function aid2376ForkMixedConvert(string $proformaId, array $types): array
{
    $resultDir = sys_get_temp_dir().'/larabill_aid2376_'.Str::random(8);
    mkdir($resultDir, 0755, true);
    $start = microtime(true) + 1.0; // barrier: every child starts together

    $pids = [];
    foreach ($types as $type) {
        $pid = pcntl_fork();

        if ($pid === -1) {
            test()->fail('pcntl_fork failed');
        }

        if ($pid === 0) {
            DB::purge('testing');
            time_sleep_until($start);

            try {
                $proforma = Invoice::query()->findOrFail($proformaId);
                $invoice  = app(InvoiceService::class)->convertProformaToInvoice($proforma, ['type' => $type])->invoice;
                file_put_contents($resultDir.'/'.getmypid().'.out', $type.'|ok:'.$invoice->id.':'.$invoice->serie->label());
            } catch (Throwable $e) {
                file_put_contents($resultDir.'/'.getmypid().'.out', $type.'|err:'.$e::class);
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
        $out[] = (string) file_get_contents($file);
        unlink($file);
    }
    rmdir($resultDir);

    return $out;
}

it('concurrent conversions asking for different fiscal types leave ONE child; the other type gets the mismatch refusal', function () {
    CompanyFiscalConfig::factory()->create(['is_active' => true, 'valid_until' => null]);

    $userId   = $this->seedUser();
    $proforma = app(InvoiceService::class)->createProforma([
        'billable_user_id' => $userId,
        'items'            => [],
    ]);

    $types   = ['invoice', 'simplified', 'invoice', 'simplified', 'invoice', 'simplified'];
    $results = aid2376ForkMixedConvert((string) $proforma->id, $types);

    expect($results)->toHaveCount(count($types));

    DB::purge('testing');

    $children = Invoice::query()->where('proforma_id', $proforma->id)->get();
    expect($children)->toHaveCount(1);

    $child  = $children->first();
    $winner = $child->serie->label();

    // Gate round 2, S2: each report carries the type its process REQUESTED.
    // A success must have asked for the child's type and got that child; a
    // mismatch refusal must have asked for the other type. Nothing else.
    $successes = $refusals = 0;
    foreach ($results as $line) {
        [$requested, $outcome] = explode('|', $line, 2);

        if (str_starts_with($outcome, 'ok:')) {
            expect($requested)->toBe($winner)
                ->and($outcome)->toBe('ok:'.$child->id.':'.$winner);
            $successes++;

            continue;
        }

        expect($requested)->not->toBe($winner)
            ->and($outcome)->toBe('err:'.ConversionTypeMismatchException::class);
        $refusals++;
    }

    expect($successes)->toBe(3)->and($refusals)->toBe(3);
})->group('concurrency');
