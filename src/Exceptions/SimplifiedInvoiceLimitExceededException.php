<?php

declare(strict_types=1);

namespace AichaDigital\Larabill\Exceptions;

use AichaDigital\Lara100\ValueObjects\FixedDecimal;
use AichaDigital\Larabill\Models\Invoice;

/**
 * A SIMPLIFIED document whose total, VAT included, exceeds the configured
 * limit (`larabill.simplified_invoice.max_total`, default 400.00 — RD
 * 1619/2012 art. 4.1.a, "cuando su importe no exceda de 400 euros, Impuesto
 * sobre el Valor Añadido incluido"). Thrown by `InvoiceService::issue()`
 * before a number is consumed: the issuance writes nothing. Remedy: issue an ordinary
 * invoice with the recipient's tax id. Callers can ask first with
 * `InvoiceService::fitsSimplifiedInvoice()` (AID-2376).
 *
 * Extends `RuntimeException` (domain state, not argument shape).
 *
 * @api Supported public surface (AID-413; see docs/api-surface.md).
 */
final class SimplifiedInvoiceLimitExceededException extends \RuntimeException
{
    public static function forInvoice(Invoice $invoice, FixedDecimal $total, FixedDecimal $limit): self
    {
        return new self(sprintf(
            'Invoice [%s] cannot be issued as a simplified invoice: its total %s exceeds the simplified limit %s (VAT included, RD 1619/2012 art. 4.1.a). Remedy: issue an ordinary invoice with the recipient\'s tax id. The issuance wrote nothing and consumed no number (a draft created earlier stays as it was).',
            (string) $invoice->getKey(),
            $total->toDecimalString(),
            $limit->toDecimalString(),
        ));
    }
}
