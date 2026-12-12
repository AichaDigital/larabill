<?php

declare(strict_types=1);

namespace AichaDigital\Larabill\Console;

use AichaDigital\Larabill\Support\MigrationSource;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\MigrationRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * @api Supported public surface (AID-413; see docs/api-surface.md).
 */
class LarabillInstallCommand extends Command
{
    protected $signature = 'larabill:install
                            {--force : Overwrite the published config and migration copies, and publish copies in any environment}
                            {--no-migrate : Skip running migrations}';

    protected $description = 'Install Larabill package with proper configuration';

    /**
     * Orden correcto de migraciones para evitar errores de FK
     *
     * @var array<string, string>
     */
    protected array $migrationOrder = [
        // === BASE TABLES (no FK to other package tables) ===
        '001' => 'create_legal_entity_types_table',
        '002' => 'create_tax_rates_table',
        '003' => 'create_tax_groups_table',
        '004' => 'create_tax_group_tax_rate_table',
        '005' => 'create_tax_categories_table',
        '006' => 'create_unit_measures_table',
        '007' => 'create_country_vat_rates_table',
        '008' => 'create_vat_categories_table',
        // === TABLES WITH FK TO USERS ===
        '009' => 'create_user_tax_infos_table',
        '010' => 'create_user_tax_profiles_table',
        '011' => 'create_company_fiscal_configs_table',
        // === MAIN TABLES ===
        '012' => 'create_invoice_series_control_table',
        '013' => 'create_invoices_table',
        '014' => 'create_invoice_items_table',
        '015' => 'create_articles_table',
        '016' => 'create_article_prices_table',
        '017' => 'create_article_overrides_table',
        '018' => 'create_article_service_status_table',
        '019' => 'create_commissions_table',
        '021' => 'create_invoice_templates_table',
        '022' => 'create_company_template_settings_table',
        // === ROI/VAT ===
        '023' => 'create_eu_sales_thresholds_table',
        // === ALTERATIONS (after creating tables) ===
        '026' => 'add_fiscal_relations_to_invoices',
        '027' => 'drop_fiscal_settings_table',
        '028' => 'add_v040_fields_to_invoices_table',
        '029' => 'add_converted_fields_to_invoices_table',
        '030' => 'add_invoices_foreign_keys',
        '031' => 'make_articles_translatable',
        '032' => 'add_article_id_to_invoice_items_table',
        // === GROUPED PAYMENTS (AID-30) ===
        '033' => 'create_grouped_payments_table',
        '034' => 'create_grouped_payment_invoice_table',
        // === NUMBERING HARDENING (AID-390) ===
        '035' => 'backfill_invoice_series_control_global_scope',
        // === FISCAL SERIES SEPARATION (AID-307) ===
        '036' => 'replace_invoices_series_unique_index',
        // === SERIES WIDTH TO THE AEAT LIMIT (AID-429) ===
        '037' => 'widen_invoices_prefix_to_aeat_limit',
        // === PHANTOM TEMPLATE CLEANUP (AID-450) ===
        '038' => 'remove_phantom_proforma_simple_invoice_template',
        // === PROFORMA LINK BACKFILL (AID-555) ===
        '039' => 'backfill_invoice_proforma_link',
        // === CADENCE RE-KEY (ADR-015 / AID-952) ===
        '040' => 'rekey_article_prices_cadence',
        '041' => 'rekey_article_service_status_cadence',
        // === CAUSE VOCABULARY (ADR-015 / AID-949) — table first, then its FK ===
        '042' => 'create_agreement_causes',
        '043' => 'add_closure_cause_id_to_article_service_status_table',
        // === STATUS PROGRAM (ADR-015 / AID-949) — after causes/FK: the §4.2 mapping reads the vocabulary ===
        '044' => 'apply_agreement_status_program',
        // === MODALITY (ADR-015 / AID-953) — after the status program: modality derives from the slice-2b cadence columns ===
        '045' => 'add_modality_to_article_service_status',
        // === GUARANTEE (ADR-015 / AID-953) — capability + snapshot + registry + settlement key ===
        '046' => 'add_guarantee_capability_and_registry',
        // === IMPORT SUPPORT (ADR-015 / AID-895) — invoices.is_historical + agreement origin_key UNIQUE ===
        '047' => 'add_import_support_columns',
        '048' => 'drop_customer_article_instance_unique',
        // === INVOICE NUMBERING LIFECYCLE (ADR-016 / AID-1627) ===
        // Preflight first (read-only, loud-abort), then the schema columns,
        // then the backfill — which adds the named CHECK over healed data.
        '049' => 'preflight_invoice_numbering_lifecycle',
        '050' => 'add_invoice_document_lifecycle_columns',
        '051' => 'backfill_invoice_document_status',
        // === MONEY COLUMNS WIDENING (AID-1527) ===
        // int → signed bigint + AEAT domain CHECKs; resumable by introspection.
        '052' => 'convert_money_columns_to_bigint',
        // === PAYMENT ALLOCATIONS + CUSTOMER CREDIT (AID-962) ===
        '053' => 'add_allocations_and_credit_movements',
        // === EXIT BANDS (AID-1778) — position of an exit on its entry's cent tape ===
        // Additive nullable column first, then the 8.3.0 backfill (E1+E2+E3,
        // conservative reconstruction or declared-unresolvable NULL) — one file.
        '054' => 'add_band_start_to_credit_movements',
        // AID-1825 (9.2): voucher sales — credit_operations, voucher_sale_claims,
        // credit_movements.sale_invoice_id/credit_operation_id/service_*,
        // invoices.sale_claim_id. Additive; no backfill.
        '055' => 'add_voucher_sales',
        // AID-1997 (9.6): one-off sales — sale_reservations, sale_refunds,
        // invoices.sale_reservation_id/sale_refund_id. Additive; no backfill.
        '056' => 'add_one_off_sales',
    ];

    public function handle(): int
    {
        $this->info('🚀 Installing Larabill...');
        $this->newLine();

        // Completing published copies only writes files, and `migrate` refuses
        // to run until they are complete: on a database built from zero, the
        // users table cannot exist yet (AID-2653)
        if (Schema::hasTable('users') || ! MigrationSource::hasPublishedCopies()) {
            // 1. Validar pre-requisitos básicos (existencia de tabla users)
            if (! $this->validatePrerequisites()) {
                return self::FAILURE;
            }

            // 2. Preflight UUID-first: users.id debe ser UUID compatible
            if (! $this->verifyUsersTableUuid()) {
                return self::FAILURE;
            }
        } else {
            $this->warn('⚠ No users table yet: users.id could not be checked. It must be a UUID (docs/setup-uuid.md).');
        }

        // 3. Publicar configuraciones
        $this->info('📝 Publishing configurations...');
        $this->call('vendor:publish', [
            '--provider' => 'AichaDigital\\Larabill\\LarabillServiceProvider',
            '--tag'      => 'larabill-config',
            '--force'    => $this->option('force'),
        ]);

        // 4. Publicar migraciones EN ORDEN (see shouldPublishMigrations())
        if ($this->shouldPublishMigrations()) {
            $this->info('📄 Publishing migrations in correct order...');
            $published = $this->publishMigrationsInOrder();

            if ($published === 0) {
                $this->comment('⚠ No new migrations to publish (use --force to overwrite)');
            }
        } else {
            $this->info('✓ Migrations auto-loaded from package');
            $this->comment('  `php artisan migrate` runs them from the package — no publishing needed.');
            $published = 0;
        }

        // 5. Ejecutar migraciones si no se especificó --no-migrate
        if (! $this->option('no-migrate')) {
            $this->newLine();

            // En modo no-interactivo o producción, solo informar
            if ($this->option('no-interaction') || app()->environment('production')) {
                $this->info('✓ Migrations ready');
                $this->newLine();
                $this->comment('📋 Next step:');
                $this->line('   Run migrations: php artisan migrate --force');
                $this->newLine();
            } else {
                // En desarrollo, preguntar si quiere migrar ahora
                if ($this->confirm('Run migrations now?', true)) {
                    $this->info('🔄 Running migrations...');
                    $exitCode = $this->call('migrate');

                    if ($exitCode !== 0) {
                        $this->error('❌ Migration failed. Please check the errors above.');

                        return self::FAILURE;
                    }

                    $this->newLine();
                }
            }
        } else {
            $this->newLine();
            $this->comment('⏭ Migrations skipped (--no-migrate flag)');
            $this->line('   Run migrations manually: php artisan migrate --force');
            $this->newLine();
        }

        $this->newLine();
        $this->info('✅ Larabill installed successfully!');
        $this->newLine();

        // Mostrar próximos pasos según el contexto
        if ($this->option('no-migrate') || $this->option('no-interaction') || app()->environment('production')) {
            $this->comment('📋 Next steps:');
            $this->line('  1. Run migrations: php artisan migrate --force');
            $this->line('  2. Configure .env with LARABILL_* variables (optional)');
            $this->line('  3. Optimize cache: php artisan config:cache');
            $this->line('  4. Check documentation: https://github.com/aichadigital/larabill');
        } else {
            $this->comment('📋 Optional steps:');
            $this->line('  - Configure .env with LARABILL_* variables');
            $this->line('  - Run seeders if needed: php artisan db:seed');
            $this->line('  - Check documentation: https://github.com/aichadigital/larabill');
        }

        return self::SUCCESS;
    }

    /**
     * Preflight check: users.id must be UUID v7 char(36) compatible.
     *
     * Larabill is UUID-first (ADR-006). bigint and ULID are out of scope.
     * Aborts with an actionable message pointing to docs/setup-uuid.md if
     * the column type is not UUID-compatible.
     */
    protected function verifyUsersTableUuid(): bool
    {
        try {
            $type = Schema::getColumnType('users', 'id');
        } catch (\Throwable $e) {
            $this->error('❌ Could not inspect users.id column: '.$e->getMessage());

            return false;
        }

        // Laravel reports varchar/char as 'string'; native uuid columns as 'guid' or 'uuid'.
        if (in_array($type, ['guid', 'uuid'], true)) {
            $this->info('✓ users.id verified UUID compatible');

            return true;
        }

        if (in_array($type, ['string', 'varchar', 'char'], true)) {
            $driver = DB::connection()->getDriverName();

            // SQLite has no fixed-length columns; trust the schema definition.
            if ($driver === 'sqlite') {
                $this->info('✓ users.id verified UUID compatible (sqlite, string column)');

                return true;
            }

            $length = $this->detectStringColumnLength();

            if ($length === 36) {
                $this->info('✓ users.id verified UUID compatible (char(36))');

                return true;
            }

            $this->failPreflight(
                "users.id is a string of length {$length} — Larabill requires a UUID v7 column "
                .'(native uuid, or char/varchar of length 36).'
            );

            return false;
        }

        $this->failPreflight(
            "users.id type is '{$type}' — Larabill requires a UUID v7 column "
            .'(native uuid, or char/varchar of length 36).'
        );

        return false;
    }

    protected function detectStringColumnLength(): ?int
    {
        $driver = DB::connection()->getDriverName();

        try {
            if ($driver === 'mysql') {
                $row = DB::selectOne("SHOW COLUMNS FROM users WHERE Field = 'id'");
                if ($row && preg_match('/\((\d+)\)/', $row->Type, $m)) {
                    return (int) $m[1];
                }
            }

            if ($driver === 'pgsql') {
                $row = DB::selectOne(
                    "SELECT character_maximum_length AS len
                     FROM information_schema.columns
                     WHERE table_name = 'users' AND column_name = 'id'"
                );
                if ($row && $row->len !== null) {
                    return (int) $row->len;
                }
            }

            if ($driver === 'sqlite') {
                // SQLite has no strict types; sample data length as best-effort.
                $row = DB::selectOne('SELECT id FROM users LIMIT 1');
                if ($row && is_string($row->id)) {
                    return strlen($row->id);
                }
            }
        } catch (\Throwable $e) {
            // Fall through.
        }

        return null;
    }

    protected function failPreflight(string $reason): void
    {
        $this->error('❌ Larabill preflight failed: '.$reason);
        $this->newLine();
        $this->comment('Larabill is UUID-first (ADR-006). bigint and ULID are out of scope.');
        $this->line('See: docs/setup-uuid.md for the consumer setup guide.');
        $this->line('See: docs/ADR-006-uuid-first-no-agnostic.md for the rationale.');
    }

    protected function validatePrerequisites(): bool
    {
        // Verificar que existe tabla users
        if (! Schema::hasTable('users')) {
            $this->error('❌ Table "users" does not exist. Please run Laravel migrations first.');
            $this->comment('Run: php artisan migrate');

            return false;
        }

        return true;
    }

    protected function shouldPublishMigrations(): bool
    {
        // Always publish if --force is explicitly passed
        if ($this->option('force')) {
            return true;
        }

        // An application that runs on published copies keeps them complete
        if (MigrationSource::hasPublishedCopies() || $this->recordedCopies() !== []) {
            return true;
        }

        // A first install in production publishes, unless `migrate` already ran
        // the package's own files: copies of those would run twice (AID-2653)
        return app()->environment('production')
            && MigrationSource::recordedFromPackage($this->migrationRepository()) === [];
    }

    /**
     * @return array<string, string> migration => name the database records
     */
    protected function recordedCopies(): array
    {
        return MigrationSource::recordedCopies($this->migrationRepository());
    }

    protected function migrationRepository(): MigrationRepositoryInterface
    {
        // Not through the migrator: resolving it fixes which files it loads
        return app('migration.repository');
    }

    protected function publishMigrationsInOrder(): int
    {
        $packagePath = dirname(__DIR__, 2).'/database/migrations';
        $targetPath  = database_path('migrations');
        $timestamp   = now();
        $recorded    = $this->recordedCopies();
        $fromPackage = MigrationSource::recordedFromPackage($this->migrationRepository());

        $published = 0;

        foreach ($this->migrationOrder as $order => $migrationName) {
            // Buscar el archivo stub (con o sin .stub)
            $stubFiles = [
                "{$packagePath}/{$migrationName}.php.stub",
                "{$packagePath}/{$migrationName}.php",
            ];

            // Buscar también con prefijos de fecha antiguos (2024_*)
            foreach (File::glob("{$packagePath}/????_??_??_??????_{$migrationName}.php*") as $file) {
                $stubFiles[] = $file;
            }

            $stubFile = null;
            foreach ($stubFiles as $file) {
                if (File::exists($file)) {
                    $stubFile = $file;
                    break;
                }
            }

            if (! $stubFile) {
                $this->warn("⚠ Migration stub not found: {$migrationName}");

                continue;
            }

            // Check if a migration with this name already exists in target (any timestamp)
            $existingFiles = File::glob("{$targetPath}/*_{$migrationName}.php");
            if (! empty($existingFiles) && ! $this->option('force')) {
                continue;
            }

            // Already ran from the package: a copy would run it again
            if (in_array(MigrationSource::migrationOf($migrationName), $fromPackage, true) && ! $this->option('force')) {
                continue;
            }

            // A copy never changes its name: Laravel would run it again. So an
            // existing copy is overwritten in place, and one that ran but is
            // gone comes back under the name the database records.
            $targetFiles  = $existingFiles;
            $recordedName = $recorded[MigrationSource::migrationOf($migrationName)] ?? null;

            if ($targetFiles === []) {
                // Generar timestamp incremental para mantener orden
                $newName       = $timestamp->copy()->addSeconds((int) $order)->format('Y_m_d_His').'_'.$migrationName;
                $targetFiles[] = $targetPath.'/'.($recordedName ?? $newName).'.php';
            }

            // Copiar archivo (strip .stub extension if present)
            foreach ($targetFiles as $targetFile) {
                File::copy($stubFile, $targetFile);
            }
            $published++;
        }

        $this->info("✓ Published {$published} migrations");

        return $published;
    }
}
