<?php

declare(strict_types=1);

namespace AichaDigital\Larabill\Exceptions;

/**
 * A request for a SIMPLIFIED document that the package refuses before any
 * write (AID-2376): a simplified invoice that would also rectify another
 * invoice, or an explicit series that the installation configured for
 * another fiscal type (its counter is separate, so the printed numbers
 * would repeat those of the other type).
 *
 * Extends `InvalidArgumentException` (the shape of the request, not domain
 * state).
 *
 * @api Supported public surface (AID-413; see docs/api-surface.md).
 */
final class InvalidSimplifiedInvoiceRequestException extends \InvalidArgumentException
{
    public static function rectifies(): self
    {
        return new self('A simplified invoice cannot carry rectifies_invoice_id: a correction is a rectificative (type => \'rectificative\'), never a simplified invoice. Nothing was written.');
    }

    public static function seriesOfAnotherType(string $series, string $otherType): self
    {
        return new self(sprintf(
            'The series \'%s\' is configured for the fiscal type \'%s\' (larabill.invoice_numbering): a simplified invoice in it would repeat that type\'s printed numbers. Use the simplified series. Nothing was written.',
            $series,
            $otherType,
        ));
    }
}
