<?php

declare(strict_types=1);

use AichaDigital\Larabill\Enums\PaymentMethod;
use AichaDigital\Larabill\Models\GroupedPayment;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Services\GroupedPaymentService;
use Illuminate\Support\Facades\DB;

/*
 * AID-2398: the new PaymentMethod value needs no schema change. Both method
 * columns are unsigned tinyints without a CHECK (migration
 * 2026_10_24_000001), so a direct debit is stored as 4 and read back as
 * DirectDebit on the real engine through register().
 */
describe('AID-2398 — direct debit on the real engine', function () {

    it('stores a register() direct debit as 4 in an unsigned tinyint column without a CHECK', function () {
        $this->bootstrap();

        expect($this->getMysqlColumnType('grouped_payments', 'method'))->toBe('tinyint')
            ->and($this->getMysqlColumnType('credit_movements', 'method'))->toBe('tinyint');

        $checks = DB::select(
            "SELECT cc.CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS cc
             JOIN information_schema.TABLE_CONSTRAINTS tc
               ON tc.CONSTRAINT_SCHEMA = cc.CONSTRAINT_SCHEMA AND tc.CONSTRAINT_NAME = cc.CONSTRAINT_NAME
             WHERE cc.CONSTRAINT_SCHEMA = ? AND tc.TABLE_NAME IN ('grouped_payments', 'credit_movements')
               AND cc.CHECK_CLAUSE LIKE '%method%'",
            [env('LARABILL_TEST_MYSQL_DATABASE')],
        );
        expect($checks)->toBe([]);

        $owner    = $this->seedUser();
        $billable = $this->seedUser();
        $invoice  = Invoice::factory()->sent()->create([
            'user_id'      => $owner, 'billable_user_id' => $billable,
            'total_amount' => cents(4200), 'is_immutable' => false, 'paid_at' => null, 'due_date' => null,
        ]);

        $payment = app(GroupedPaymentService::class)->register(
            billableUserId: $billable, invoiceIds: [(string) $invoice->id], paidAt: now()->startOfSecond(),
            amount: cents(4200), currency: 'EUR', reference: 'SEPA-ENGINE', method: PaymentMethod::DirectDebit,
        );

        expect((int) DB::table('grouped_payments')->where('id', $payment->id)->value('method'))->toBe(4)
            ->and(GroupedPayment::query()->whereKey($payment->id)->firstOrFail()->method)->toBe(PaymentMethod::DirectDebit);
    });
});
