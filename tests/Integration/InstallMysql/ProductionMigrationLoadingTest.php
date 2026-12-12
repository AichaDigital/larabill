<?php

declare(strict_types=1);

use AichaDigital\Larabill\Exceptions\MigrationSourceException;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// TestCase is bound to this directory in tests/Pest.php
// (InstallCommandMysqlTestCase → environment=production + redirected database_path).

/** @return list<string> */
function aid2653Ledger(): array
{
    return DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
}

/** The newest shipped migration: what a package update adds. */
const AID2653_NEWEST = 'add_one_off_sales';

describe('migrations in production (AID-2653)', function () {

    beforeEach(function () {
        expect(app()->environment('production'))->toBeTrue();
        $this->createUsersTable();
    });

    it('creates the whole schema when nothing was published', function () {
        $this->migrateInNewProcess();

        expect($this->appliedMigrationCount())->toBe(53)
            ->and($this->mysqlTableExists('legal_entity_types'))->toBeTrue()
            ->and($this->mysqlTableExists('sale_refunds'))->toBeTrue()
            ->and($this->foreignKeyConstraintCount())->toBeGreaterThan(0);

        $this->migrateInNewProcess();

        expect($this->appliedMigrationCount())->toBe(53);
    });

    it('does not run the package files over a published and migrated install', function () {
        $this->installInNewProcess();
        $this->migrateInNewProcess();
        $ledger = aid2653Ledger();

        $seeded = (string) Str::uuid7();
        DB::table('users')->insert(['id' => $seeded, 'name' => 'Kept', 'email' => 'kept@example.test']);

        // What an upgrade does: the documented ritual, twice.
        foreach ([1, 2] as $ignored) {
            $this->installInNewProcess();
            $this->migrateInNewProcess();
        }

        expect(aid2653Ledger())->toBe($ledger)
            ->and($this->publishedCopies())->toBe($ledger)
            ->and($ledger)->toHaveCount(53)
            ->and(DB::table('users')->where('id', $seeded)->exists())->toBeTrue();
    });

    it('refuses to migrate a partly published install, and larabill:install completes it', function (bool $migratedBefore) {
        $this->installInNewProcess();
        File::delete(File::glob(database_path('migrations/*_'.AID2653_NEWEST.'.php')));

        if ($migratedBefore) {
            // The older larabill: no package path and no guard (no events).
            $this->newProcess();
            app('migration.repository')->createRepository();
            (new Migrator(app('migration.repository'), app('db'), app('files')))->run([database_path('migrations')]);
            expect($this->appliedMigrationCount())->toBe(52);
        }

        expect(fn () => $this->migrateInNewProcess())
            ->toThrow(MigrationSourceException::class, AID2653_NEWEST);
        expect($this->mysqlTableExists('sale_refunds'))->toBeFalse()
            ->and($this->mysqlTableExists('invoices'))->toBe($migratedBefore);

        $this->installInNewProcess();
        $this->migrateInNewProcess();

        expect($this->appliedMigrationCount())->toBe(53)
            ->and($this->mysqlTableExists('sale_refunds'))->toBeTrue();
    })->with(['older copies already ran' => true, 'nothing ran yet' => false]);

    it('completes a partly published install on a database without a users table yet', function () {
        $this->installInNewProcess();
        File::delete(File::glob(database_path('migrations/*_'.AID2653_NEWEST.'.php')));
        // A rebuild from zero: the application's users migration has not run,
        // and the guard stops the whole batch, that migration included.
        Schema::drop('users');

        expect(fn () => $this->migrateInNewProcess())->toThrow(MigrationSourceException::class, AID2653_NEWEST);

        $this->installInNewProcess();
        expect($this->publishedCopies())->toHaveCount(53);

        $this->createUsersTable();
        $this->migrateInNewProcess();
        expect($this->appliedMigrationCount())->toBe(53);
    });

    it('refuses to migrate when the copies that ran are gone, and larabill:install restores them', function () {
        $this->installInNewProcess();
        $this->migrateInNewProcess();
        $ledger = aid2653Ledger();
        File::cleanDirectory(database_path('migrations'));

        expect(fn () => $this->migrateInNewProcess())->toThrow(MigrationSourceException::class, 'already ran');
        expect(aid2653Ledger())->toBe($ledger);

        $this->installInNewProcess();
        expect($this->publishedCopies())->toBe($ledger);

        $this->migrateInNewProcess();
        expect(aid2653Ledger())->toBe($ledger);
    });

    it('publishes nothing once the package files ran', function () {
        $this->migrateInNewProcess();
        $this->installInNewProcess();

        expect($this->publishedCopies())->toBe([]);

        $this->migrateInNewProcess();
        expect($this->appliedMigrationCount())->toBe(53);
    });

    it('refuses copies published over a database the package files already built', function () {
        $this->migrateInNewProcess();
        $this->newProcess();
        $this->artisan('larabill:install', ['--force' => true, '--no-interaction' => true])->assertExitCode(0);

        expect(fn () => $this->migrateInNewProcess())->toThrow(MigrationSourceException::class, 'already ran');
        expect($this->appliedMigrationCount())->toBe(53);
    });

    it('refuses copies kept in another registered directory', function () {
        $this->installInNewProcess();
        $this->migrateInNewProcess();
        $elsewhere = $this->app->databasePath('billing');
        File::moveDirectory(database_path('migrations'), $elsewhere);
        File::ensureDirectoryExists(database_path('migrations'));

        $this->newProcess();
        app('migrator')->path($elsewhere);

        expect(fn () => $this->artisan('migrate', ['--force' => true, '--database' => 'testing'])->run())
            ->toThrow(MigrationSourceException::class, 'already ran');
        expect($this->appliedMigrationCount())->toBe(53);
    });

    it('keeps the file names when --force overwrites the copies', function () {
        $this->installInNewProcess();
        $this->migrateInNewProcess();
        $ledger = aid2653Ledger();

        $this->newProcess();
        $this->artisan('larabill:install', ['--force' => true, '--no-interaction' => true])->assertExitCode(0);
        expect($this->publishedCopies())->toBe($ledger);

        $this->migrateInNewProcess();
        expect(aid2653Ledger())->toBe($ledger);
    });
});
