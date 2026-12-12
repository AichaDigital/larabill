<?php

declare(strict_types=1);

namespace AichaDigital\Larabill;

use AichaDigital\Larabill\Console\BackfillAllocationStatusCommand;
use AichaDigital\Larabill\Console\DiagnosePriceOverlapsCommand;
use AichaDigital\Larabill\Console\LarabillInstallCommand;
use AichaDigital\Larabill\Console\StalledPreparationsCommand;
use AichaDigital\Larabill\Contracts\Services\TaxCalculation\TaxCalculationStrategy;
use AichaDigital\Larabill\Events\RecurringBillingCompleted;
use AichaDigital\Larabill\Events\RecurringBillingFailed;
use AichaDigital\Larabill\Events\RecurringInvoiceGenerated;
use AichaDigital\Larabill\Listeners\AlertBillingFailure;
use AichaDigital\Larabill\Listeners\LogBillingSummary;
use AichaDigital\Larabill\Listeners\SendInvoiceNotification;
use AichaDigital\Larabill\Listeners\SyncLarabillInvoiceVerification;
use AichaDigital\Larabill\Services\TaxCalculation\VatCalculationStrategy;
use AichaDigital\Larabill\Support\MigrationSource;
use AichaDigital\LaraVerifactu\Events\InvoiceRegisteredEvent;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Event;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

/**
 * @internal Implementation detail — may change without a major version (AID-413).
 */
class LarabillServiceProvider extends PackageServiceProvider
{
    /**
     * Event listeners for recurring billing
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected array $listen = [
        RecurringInvoiceGenerated::class => [
            SendInvoiceNotification::class,
        ],
        RecurringBillingCompleted::class => [
            LogBillingSummary::class,
        ],
        RecurringBillingFailed::class => [
            AlertBillingFailure::class,
        ],
        InvoiceRegisteredEvent::class => [
            SyncLarabillInvoiceVerification::class,
        ],
    ];

    public function register(): void
    {
        parent::register();

        $this->app->bind(TaxCalculationStrategy::class, VatCalculationStrategy::class);
    }

    public function boot(): void
    {
        parent::boot();

        // Register event listeners
        $this->registerEventListeners();

        if ($this->app->runningInConsole()) {
            $this->registerMigrations();
        }

        // Register install command manually (package not built with Spatie skeleton)
        if ($this->app->runningInConsole()) {
            $this->commands([
                LarabillInstallCommand::class,
                DiagnosePriceOverlapsCommand::class,
                BackfillAllocationStatusCommand::class,
                StalledPreparationsCommand::class,
            ]);
        }
    }

    /**
     * Load the package's migrations in every environment, unless the application
     * holds published copies of them (AID-2653).
     *
     * Do not add an environment condition here: a deploy must find the schema.
     * The choice is made when the migrator resolves, not at boot, so that a
     * `larabill:install` earlier in the same process counts.
     */
    protected function registerMigrations(): void
    {
        $this->callAfterResolving('migrator', function (Migrator $migrator): void {
            if (! MigrationSource::hasPublishedCopies()) {
                $migrator->path(MigrationSource::packagePath());
            }
        });

        // NoPendingMigrations matters as much as MigrationsStarted: when every
        // published copy ran and a newer migration was never published, Laravel
        // sees nothing to do.
        Event::listen(
            [MigrationsStarted::class, NoPendingMigrations::class],
            function (MigrationsStarted|NoPendingMigrations $event): void {
                if ($event->method === 'up') {
                    MigrationSource::assertSafeToMigrate($this->app->make('migrator'));
                }
            }
        );
    }

    /**
     * Register package event listeners
     */
    protected function registerEventListeners(): void
    {
        foreach ($this->listen as $event => $listeners) {
            foreach ($listeners as $listener) {
                Event::listen($event, $listener);
            }
        }
    }

    public function configurePackage(Package $package): void
    {
        /*
         * This class is a Package Service Provider
         *
         * More info: https://github.com/spatie/laravel-package-tools
         */
        $package
            ->name('larabill')
            ->hasConfigFile()
            ->hasViews()
            ->hasTranslations();

        // Note: migrations are registered in boot(), see registerMigrations()
    }
}
