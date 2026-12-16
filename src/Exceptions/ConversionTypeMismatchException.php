<?php

declare(strict_types=1);

namespace AichaDigital\Larabill\Exceptions;

use AichaDigital\Larabill\Enums\InvoiceSerieType;
use AichaDigital\Larabill\Models\Invoice;

/**
 * A conversion replay asked EXPLICITLY for a fiscal type other than the one
 * of the child the proforma already has (AID-2376, gate round 1 F3). The
 * existing child is never returned under the wrong type and never changed.
 * Without the `type` option the existing child is returned as before.
 *
 * Extends `RuntimeException` (domain state, not argument shape).
 *
 * @api Supported public surface (AID-413; see docs/api-surface.md).
 */
final class ConversionTypeMismatchException extends \RuntimeException
{
    public static function forChild(Invoice $proforma, Invoice $child, InvoiceSerieType $requested): self
    {
        return new self(sprintf(
            'Proforma [%s] was already converted into [%s] of type \'%s\'; the request asked for \'%s\'. Nothing was written.',
            (string) $proforma->getKey(),
            (string) $child->getKey(),
            $child->serie->label(),
            $requested->label(),
        ));
    }
}
