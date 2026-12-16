<?php

declare(strict_types=1);

use AichaDigital\Larabill\Enums\PaymentMethod;

it('pins the payment method values', function () {
    expect(PaymentMethod::BankTransfer->value)->toBe(0)
        ->and(PaymentMethod::Card->value)->toBe(1)
        ->and(PaymentMethod::Cash->value)->toBe(2)
        ->and(PaymentMethod::Other->value)->toBe(3)
        ->and(PaymentMethod::DirectDebit->value)->toBe(4);
});

it('exposes non-empty labels and a 5-entry array', function () {
    foreach (PaymentMethod::cases() as $case) {
        expect($case->label())->toBeString()->not->toBeEmpty()->not->toContain('larabill::');
    }
    expect(PaymentMethod::toArray())->toHaveKeys([0, 1, 2, 3, 4])->toHaveCount(5);
});

it('labels a direct debit in both shipped locales (AID-2398)', function () {
    app()->setLocale('en');
    expect(PaymentMethod::DirectDebit->label())->toBe('Direct debit');
    app()->setLocale('es');
    expect(PaymentMethod::DirectDebit->label())->toBe('Domiciliación bancaria');
});
