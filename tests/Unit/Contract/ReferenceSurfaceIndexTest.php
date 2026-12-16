<?php

declare(strict_types=1);

use AichaDigital\Larabill\Tests\Support\Contract\ReferenceSurfaceIndex;

/*
 * REFERENCE.md surface gate (AID-2429).
 *
 * REFERENCE.md ships in the dist and is what a consumer's agent reads in
 * vendor/aichadigital/larabill/ to learn what larabill does. Its surface
 * index must list exactly the public entries the code has: an entry that
 * appears, disappears or changes its signature without the document
 * changing turns this test red.
 *
 * The signatures come from the contract snapshot serializer, the same one
 * the service snapshots use. Pure reflection and one file read: no git, no
 * network, no database.
 *
 * What it does NOT cover (AID-2429, second review):
 *
 * - public constants and public properties of the indexed classes;
 * - methods a class inherits (only those it declares are indexed);
 * - a class swapped for another with the same short name: lines drop
 *   namespaces, so the swap is invisible while the signatures match;
 * - any class outside ReferenceSurfaceIndex::SERVICES, ENUMS and
 *   SCOPED_MODELS, configuration keys, and behaviour behind an unchanged
 *   signature;
 * - the prose of REFERENCE.md: only its index is compared.
 */

function larabillReferencePath(): string
{
    return dirname(__DIR__, 3).'/REFERENCE.md';
}

/**
 * @param  list<string>  $documented
 * @param  list<string>  $actual
 * @return array{add: list<string>, remove: list<string>}
 */
function larabillReferenceDelta(array $documented, array $actual): array
{
    return [
        'add'    => array_values(array_diff($actual, $documented)),
        'remove' => array_values(array_diff($documented, $actual)),
    ];
}

it('ships REFERENCE.md with a surface index', function () {
    expect(larabillReferencePath())->toBeFile();

    $documented = ReferenceSurfaceIndex::fromDocument((string) file_get_contents(larabillReferencePath()));

    expect($documented)->not->toBeNull('REFERENCE.md has lost its surface-index markers.')
        ->and($documented)->not->toBeEmpty();
});

it('lists exactly the public surface the code has', function () {
    $documented = ReferenceSurfaceIndex::fromDocument((string) file_get_contents(larabillReferencePath())) ?? [];
    $delta      = larabillReferenceDelta($documented, ReferenceSurfaceIndex::fromCode());

    expect($delta)->toBe(
        ['add' => [], 'remove' => []],
        "REFERENCE.md no longer matches the public surface. Update its surface index (and the prose if the promise changed).\n"
        ."Add:\n  ".implode("\n  ", $delta['add'])."\nRemove:\n  ".implode("\n  ", $delta['remove'])
    );
});

it('keeps the surface index free of duplicates', function () {
    $documented = ReferenceSurfaceIndex::fromDocument((string) file_get_contents(larabillReferencePath())) ?? [];

    expect(count($documented))->toBe(count(array_unique($documented)));
});

/*
 * Sensitivity, run on every pass: the three ways the surface can move, each
 * against the real document, must be caught.
 */
it('detects a public entry that appears, disappears or changes its signature', function () {
    $documented = ReferenceSurfaceIndex::fromDocument((string) file_get_contents(larabillReferencePath())) ?? [];
    $actual     = ReferenceSurfaceIndex::fromCode();

    // Appears: a class with one extra public method joins the indexed surface.
    $appeared = ReferenceSurfaceIndex::fromCode([AidReferenceSensitivityProbe::class]);
    expect(larabillReferenceDelta($documented, $appeared)['add'])
        ->toBe(['AidReferenceSensitivityProbe::extra(int $amount): bool']);

    // Disappears: an entry the document lists is gone from the code.
    $gone = array_values(array_filter($actual, fn (string $line): bool => $line !== 'InvoiceService::issue(Invoice $invoice): Invoice'));
    expect(larabillReferenceDelta($documented, $gone)['remove'])
        ->toBe(['InvoiceService::issue(Invoice $invoice): Invoice']);

    // Changes its signature: the same entry, one more parameter.
    $changed = array_map(
        fn (string $line): string => $line === 'InvoiceSeriesResolver::resolve(InvoiceSerieType $type, ?string $requested = null): string'
            ? 'InvoiceSeriesResolver::resolve(InvoiceSerieType $type, ?string $requested = null, bool $strict = false): string'
            : $line,
        $actual,
    );
    expect(larabillReferenceDelta($documented, $changed))->toBe([
        'add'    => ['InvoiceSeriesResolver::resolve(InvoiceSerieType $type, ?string $requested = null, bool $strict = false): string'],
        'remove' => ['InvoiceSeriesResolver::resolve(InvoiceSerieType $type, ?string $requested = null): string'],
    ]);
});

final class AidReferenceSensitivityProbe
{
    public function extra(int $amount): bool
    {
        return $amount > 0;
    }
}

it('marks by-reference parameters and returns, and renders a non-empty array default', function () {
    $lines = array_values(array_filter(
        ReferenceSurfaceIndex::fromCode([AidReferenceByRefProbe::class]),
        fn (string $line): bool => str_starts_with($line, 'AidReferenceByRefProbe::'),
    ));

    expect($lines)->toBe([
        'AidReferenceByRefProbe::&byRefReturn(): array',
        'AidReferenceByRefProbe::byRefParam(array &$items): void',
        "AidReferenceByRefProbe::withArrayDefault(array \$options = ['mode' => 'strict', 'retries' => [1, 2]]): void",
    ]);

    // A by-value twin of each by-reference entry is a different line.
    expect($lines)->not->toContain('AidReferenceByRefProbe::byRefReturn(): array')
        ->and($lines)->not->toContain('AidReferenceByRefProbe::byRefParam(array $items): void');
});

final class AidReferenceByRefProbe
{
    /** @var array<int, int> */
    private array $store = [];

    /** @return array<int, int> */
    public function &byRefReturn(): array
    {
        return $this->store;
    }

    /** @param  array<int, int>  $items */
    public function byRefParam(array &$items): void
    {
        $items[] = 1;
    }

    /** @param  array<string, mixed>  $options */
    public function withArrayDefault(array $options = ['mode' => 'strict', 'retries' => [1, 2]]): void {}
}
