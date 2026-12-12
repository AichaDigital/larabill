<?php

declare(strict_types=1);

namespace AichaDigital\Larabill\Support;

use AichaDigital\Larabill\Exceptions\MigrationSourceException;
use Illuminate\Database\Migrations\MigrationRepositoryInterface;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\File;

/**
 * Decides which files build larabill's schema: the package's own, or the copies
 * `larabill:install` published into the application (AID-2653).
 *
 * Both carry the same migrations under different file names, and Laravel knows a
 * migration only by its file name. So the two sets must never load together, and
 * a migration recorded under one name must never run under the other.
 *
 * @internal Implementation detail — may change without a major version (AID-413).
 */
final class MigrationSource
{
    /**
     * Published name => package name, where the two were shipped different.
     */
    private const ALIASES = [
        'add_modality_to_article_service_status' => 'add_modality_to_article_service_status_table',
    ];

    public static function packagePath(): string
    {
        return dirname(__DIR__, 2).'/database/migrations';
    }

    public static function publishPath(): string
    {
        return database_path('migrations');
    }

    /**
     * The migration a file or ledger name stands for, whatever its timestamp.
     * Four shipped files carry a 4-digit sequence instead of a 6-digit time.
     */
    public static function migrationOf(string $name): string
    {
        $migration = (string) preg_replace('/^\d{4}_\d{2}_\d{2}_\d+_/', '', basename($name, '.php'));

        return self::ALIASES[$migration] ?? $migration;
    }

    public static function hasPublishedCopies(): bool
    {
        return array_intersect_key(self::namesIn([self::publishPath()]), self::shipped()) !== [];
    }

    /**
     * Migrations the database records only under a published name.
     *
     * @return array<string, string> migration => recorded name
     */
    public static function recordedCopies(MigrationRepositoryInterface $repository): array
    {
        $copies  = [];
        $shipped = self::shipped();

        foreach (self::recorded($repository) as $migration => $names) {
            if (! in_array($shipped[$migration], $names, true)) {
                $copies[$migration] = $names[0];
            }
        }

        return $copies;
    }

    /**
     * Migrations the database records under the package's own name.
     *
     * @return list<string>
     */
    public static function recordedFromPackage(MigrationRepositoryInterface $repository): array
    {
        return array_keys(array_diff_key(self::recorded($repository), self::recordedCopies($repository)));
    }

    /**
     * Stops a `migrate` that would run a migration twice or leave one out.
     *
     * @throws MigrationSourceException
     */
    public static function assertSafeToMigrate(Migrator $migrator): void
    {
        $files    = self::namesIn(array_merge([self::publishPath()], $migrator->paths()));
        $recorded = self::recorded($migrator->getRepository());
        $repeated = [];
        $missing  = [];

        foreach (self::shipped() as $migration => $packageName) {
            $known   = $files[$migration]    ?? [];
            $ran     = $recorded[$migration] ?? [];
            $pending = array_values(array_diff($known, $ran));

            if ($known === [] && $ran === []) {
                $missing[] = $migration;
            } elseif ($pending !== [] && ($ran !== [] || count($known) > 1)) {
                $repeated[] = [
                    'pending' => $pending,
                    'ran'     => $ran,
                    'package' => in_array($packageName, $pending, true),
                ];
            }
        }

        if ($repeated !== []) {
            throw MigrationSourceException::wouldRunTwice($repeated);
        }

        if ($missing !== []) {
            throw MigrationSourceException::notPublished($missing);
        }
    }

    /**
     * @return array<string, string> migration => file name in the package
     */
    private static function shipped(): array
    {
        return array_map(fn (array $names): string => $names[0], self::namesIn([self::packagePath()]));
    }

    /**
     * @return array<string, non-empty-list<string>> shipped migration => names in the ledger
     */
    private static function recorded(MigrationRepositoryInterface $repository): array
    {
        if (! $repository->repositoryExists()) {
            return [];
        }

        return array_intersect_key(self::group($repository->getRan()), self::shipped());
    }

    /**
     * @param  array<int, string>  $paths  directories or single files, as the migrator takes them
     * @return array<string, non-empty-list<string>> migration => file names
     */
    private static function namesIn(array $paths): array
    {
        $names = [];

        foreach ($paths as $path) {
            $files = str_ends_with($path, '.php') ? [$path] : File::glob($path.'/*_*.php');

            foreach ($files as $file) {
                $names[] = basename($file, '.php');
            }
        }

        return self::group(array_unique($names));
    }

    /**
     * @param  array<int, string>  $names
     * @return array<string, non-empty-list<string>>
     */
    private static function group(array $names): array
    {
        $groups = [];

        foreach ($names as $name) {
            $groups[self::migrationOf($name)][] = $name;
        }

        return $groups;
    }
}
