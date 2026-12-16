<?php

declare(strict_types=1);

use AichaDigital\Larabill\Enums\PaymentMethod;
use AichaDigital\Larabill\Exceptions\IdempotencyConflictException;
use AichaDigital\Larabill\Models\GroupedPayment;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Services\GroupedPaymentService;
use AichaDigital\Larabill\Tests\TestCase;

// AID-2398: register() records the method the caller names; Card when none.

function aid2398SentInvoice(int $totalCents): Invoice
{
    return Invoice::factory()->sent()->create([
        'user_id'      => TestCase::USER_UUID_1, 'billable_user_id' => TestCase::USER_UUID_2,
        'total_amount' => cents($totalCents), 'is_immutable' => false, 'paid_at' => null,
    ]);
}

it('records Card when the caller names no method, as before', function () {
    $invoice = aid2398SentInvoice(5000);

    $payment = app(GroupedPaymentService::class)->register(
        TestCase::USER_UUID_2, [$invoice->id], now(), cents(5000), 'EUR', 'TRF-2398',
    );

    expect(GroupedPayment::query()->whereKey($payment->id)->firstOrFail()->method)->toBe(PaymentMethod::Card);
});

it('records the method the caller names, read back from the row', function (PaymentMethod $method) {
    $invoice = aid2398SentInvoice(5000);

    $payment = app(GroupedPaymentService::class)->register(
        billableUserId: TestCase::USER_UUID_2, invoiceIds: [$invoice->id], paidAt: now(),
        amount: cents(5000), currency: 'EUR', reference: 'SEPA-2398', method: $method,
    );

    expect($payment->method)->toBe($method)
        ->and(GroupedPayment::query()->whereKey($payment->id)->firstOrFail()->method)->toBe($method);
})->with(fn (): array => array_map(fn (PaymentMethod $m): array => [$m], PaymentMethod::cases()));

it('records a direct debit as DirectDebit, not as Card', function () {
    $invoice = aid2398SentInvoice(7000);

    $payment = app(GroupedPaymentService::class)->register(
        billableUserId: TestCase::USER_UUID_2, invoiceIds: [$invoice->id], paidAt: now(),
        amount: cents(7000), currency: 'EUR', method: PaymentMethod::DirectDebit,
    );

    $stored = GroupedPayment::query()->whereKey($payment->id)->firstOrFail();
    expect($stored->method)->toBe(PaymentMethod::DirectDebit)
        ->and((int) $stored->getRawOriginal('method'))->toBe(4);
});

it('replays a key under the legacy rule whatever method the retry names', function () {
    // The legacy replay compares payer, currency, amount and invoice ids only
    // (ReplayPolicy::Legacy); the method joins reference and date among the
    // fields it does not compare. A retry returns the recorded payment.
    $invoice = aid2398SentInvoice(3000);
    $service = app(GroupedPaymentService::class);

    $first  = $service->register(TestCase::USER_UUID_2, [$invoice->id], now(), cents(3000), 'EUR', method: PaymentMethod::DirectDebit);
    $replay = $service->register(TestCase::USER_UUID_2, [$invoice->id], now(), cents(3000), 'EUR', method: PaymentMethod::Card);

    expect($replay->id)->toBe($first->id)
        ->and($replay->fresh()->method)->toBe(PaymentMethod::DirectDebit)
        ->and(GroupedPayment::query()->count())->toBe(1);
});

it('reverses a direct debit and keeps its method; the spent key needs a new one to collect again', function () {
    // A returned direct debit (recibo devuelto): the payment is voided, the
    // invoice owes its total again, and collecting it again under the same
    // key is refused — the caller passes a new idempotency key.
    $invoice = aid2398SentInvoice(6000);
    $service = app(GroupedPaymentService::class);

    $payment = $service->register(
        billableUserId: TestCase::USER_UUID_2, invoiceIds: [$invoice->id], paidAt: now(),
        amount: cents(6000), currency: 'EUR', idempotencyKey: 'sepa-2398-r1', method: PaymentMethod::DirectDebit,
    );

    $reversed = $service->reverse($payment, 'returned direct debit');
    $stored   = GroupedPayment::query()->whereKey($payment->id)->firstOrFail();

    expect($reversed->isReversed())->toBeTrue()
        ->and($stored->isReversed())->toBeTrue()
        ->and($stored->method)->toBe(PaymentMethod::DirectDebit)
        ->and($invoice->fresh()->amountOutstanding()->unscaledValue())->toBe(6000);

    expect(fn () => $service->register(
        billableUserId: TestCase::USER_UUID_2, invoiceIds: [$invoice->id], paidAt: now(),
        amount: cents(6000), currency: 'EUR', idempotencyKey: 'sepa-2398-r1', method: PaymentMethod::DirectDebit,
    ))->toThrow(IdempotencyConflictException::class);

    $again = $service->register(
        billableUserId: TestCase::USER_UUID_2, invoiceIds: [$invoice->id], paidAt: now(),
        amount: cents(6000), currency: 'EUR', idempotencyKey: 'sepa-2398-r2', method: PaymentMethod::DirectDebit,
    );

    expect($again->id)->not->toBe($payment->id)
        ->and($again->method)->toBe(PaymentMethod::DirectDebit)
        ->and($invoice->fresh()->amountOutstanding()->unscaledValue())->toBe(0);
});
