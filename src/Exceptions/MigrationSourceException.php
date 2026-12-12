<?php

declare(strict_types=1);

namespace AichaDigital\Larabill\Exceptions;

use RuntimeException;

/**
 * `migrate` was stopped before its first migration because larabill's migrations
 * would run twice, or one of them would be left out (AID-2653). The message names
 * the files and the way out.
 *
 * @api Supported public surface (AID-413; see docs/api-surface.md).
 */
final class MigrationSourceException extends RuntimeException
{
    /**
     * @param  non-empty-list<array{pending: list<string>, ran: list<string>, package: bool}>  $repeated
     */
    public static function wouldRunTwice(array $repeated): self
    {
        $lines       = [];
        $fromCopy    = false;
        $copiesOfRan = [];
        $neverRan    = false;

        foreach ($repeated as $migration) {
            $hasRun  = $migration['ran'] !== [];
            $lines[] = '  - '.implode(', ', $migration['pending']).(
                $hasRun ? ' (already ran as '.implode(', ', $migration['ran']).')' : ' (the same migration)'
            );
            $fromCopy  = $fromCopy  || $migration['package'];
            $neverRan  = $neverRan  || (! $hasRun && ! $migration['package']);

            if ($hasRun && ! $migration['package']) {
                $copiesOfRan = [...$copiesOfRan, ...$migration['pending']];
            }
        }

        $wayOut = [];

        if ($fromCopy) {
            $wayOut[] = 'The application has published copies that are not in database/migrations. If they are in '
                .'another directory, move them to database/migrations without renaming them. If they are lost, '
                .'`php artisan larabill:install --no-migrate` restores them under the names this database records.';
        }

        if ($copiesOfRan !== []) {
            $wayOut[] = 'Delete these repeated copies: '.implode(', ', $copiesOfRan).'. '
                .'Only on a disposable database, you can keep them and rebuild the database instead.';
        }

        if ($neverRan) {
            $wayOut[] = 'Where several files are the same migration and none ran, keep one file of each and delete the rest.';
        }

        return new self(
            'larabill: these migrations would run twice. No migration ran.'.PHP_EOL
            .implode(PHP_EOL, $lines).PHP_EOL
            .implode(PHP_EOL, $wayOut)
        );
    }

    /**
     * @param  non-empty-list<string>  $migrations
     */
    public static function notPublished(array $migrations): self
    {
        return new self(
            'larabill: this application runs on published copies of the migrations, and these were never published. '
            .'No migration ran.'.PHP_EOL
            .implode(PHP_EOL, array_map(fn (string $name): string => '  - '.$name, $migrations)).PHP_EOL
            .'Run `php artisan larabill:install --no-migrate` to publish them (it keeps the copies you have), then migrate again.'
        );
    }
}
