<?php

declare(strict_types=1);

use AichaDigital\Larabill\Console\LarabillInstallCommand;
use AichaDigital\Larabill\Exceptions\MigrationSourceException;
use AichaDigital\Larabill\Support\MigrationSource;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

// The suite's database is built by the package's own files, so every shipped
// migration is recorded under its package name. The engine cases, with real
// installs, live in tests/Integration/InstallMysql (AID-2653).

/** @return list<string> */
function aid2653PublishedNames(): array
{
    $property = new ReflectionProperty(LarabillInstallCommand::class, 'migrationOrder');

    return array_values($property->getValue(new LarabillInstallCommand));
}

/** @return list<string> */
function aid2653ShippedFiles(): array
{
    return array_map(
        fn (string $file): string => basename($file, '.php'),
        File::glob(MigrationSource::packagePath().'/*.php') ?: [],
    );
}

function aid2653Publish(string $migration, string $timestamp = '2026_01_01_000001'): string
{
    File::put(MigrationSource::publishPath()."/{$timestamp}_{$migration}.php", '<?php return new class {};');

    return "{$timestamp}_{$migration}";
}

/** The suite registers the package path itself; a published install has none. */
function aid2653MigratorWithoutPackagePath(): Migrator
{
    return new Migrator(app('migration.repository'), app('db'), app('files'));
}

beforeEach(function () {
    $path = sys_get_temp_dir().'/larabill_source_'.uniqid('', true);
    File::ensureDirectoryExists($path.'/migrations');
    app()->useDatabasePath($path);
});

afterEach(function () {
    if (str_contains(database_path(), 'larabill_source_')) {
        File::deleteDirectory(database_path());
    }
});

it('recognises every published name as one shipped migration', function () {
    $shipped   = array_map(MigrationSource::migrationOf(...), aid2653ShippedFiles());
    $published = array_map(
        fn (string $name): string => MigrationSource::migrationOf("2026_12_12_101500_{$name}"),
        aid2653PublishedNames(),
    );

    expect(array_unique($shipped))->toHaveCount(count(aid2653ShippedFiles()))
        ->and($published)->toEqualCanonicalizing($shipped);
});

it('takes only copies of shipped migrations for a published install', function () {
    aid2653Publish('create_orders_table');
    expect(MigrationSource::hasPublishedCopies())->toBeFalse();

    aid2653Publish('create_invoices_table');
    expect(MigrationSource::hasPublishedCopies())->toBeTrue();
});

it('lets a database built by the package migrate', function () {
    MigrationSource::assertSafeToMigrate(app('migrator'));

    expect(MigrationSource::recordedCopies(app('migration.repository')))->toBe([])
        ->and(MigrationSource::recordedFromPackage(app('migration.repository')))->toHaveCount(count(aid2653ShippedFiles()));
});

it('refuses a copy of a migration the package already ran', function () {
    $copy = aid2653Publish('create_invoices_table');

    expect(fn () => MigrationSource::assertSafeToMigrate(app('migrator')))->toThrow(
        MigrationSourceException::class,
        "{$copy} (already ran as 2024_12_01_000003_create_invoices_table)",
    )->and(fn () => MigrationSource::assertSafeToMigrate(app('migrator')))->toThrow(
        MigrationSourceException::class,
        "Delete these repeated copies: {$copy}.",
    );
});

it('points to larabill:install when the copies that ran are gone', function () {
    DB::table('migrations')->where('migration', '2024_12_01_000003_create_invoices_table')
        ->update(['migration' => '2026_01_01_000013_create_invoices_table']);

    expect(fn () => MigrationSource::assertSafeToMigrate(app('migrator')))
        ->toThrow(MigrationSourceException::class, 'larabill:install --no-migrate` restores them')
        ->and(MigrationSource::recordedCopies(app('migration.repository')))
        ->toBe(['create_invoices_table' => '2026_01_01_000013_create_invoices_table']);

    // Only that one comes back: the package ran the rest.
    $this->artisan('larabill:install', ['--no-migrate' => true])->assertSuccessful();
    expect(array_map(basename(...), File::glob(MigrationSource::publishPath().'/*.php') ?: []))
        ->toBe(['2026_01_01_000013_create_invoices_table.php']);
});

it('refuses two copies of one migration that never ran', function () {
    DB::table('migrations')->where('migration', 'like', '%_create_invoices_table')->delete();
    aid2653Publish('create_invoices_table');
    aid2653Publish('create_invoices_table', '2026_01_02_000001');

    expect(fn () => MigrationSource::assertSafeToMigrate(aid2653MigratorWithoutPackagePath()))
        ->toThrow(MigrationSourceException::class, 'keep one file of each');
});

it('refuses to leave out a migration that was never published', function () {
    aid2653Publish('create_invoices_table', '2024_12_01_000003');
    DB::table('migrations')->where('migration', 'like', '%_add_one_off_sales')->delete();

    expect(fn () => MigrationSource::assertSafeToMigrate(aid2653MigratorWithoutPackagePath()))
        ->toThrow(MigrationSourceException::class, 'add_one_off_sales');
});
