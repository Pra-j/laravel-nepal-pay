<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use NepalPay\Events\PaymentAmountMismatch;
use NepalPay\Events\PaymentCompleted;
use NepalPay\Events\PaymentStatusChanged;
use NepalPay\Facades\NepalPay;
use NepalPay\Models\Payment;
use NepalPay\PaymentStatus;

/*
 * Regression tests for findings from the first security review.
 */

it('still delivers PaymentCompleted when a PaymentStatusChanged listener throws', function () {
    $completed = 0;
    Event::listen(PaymentCompleted::class, function () use (&$completed) {
        $completed++;
    });
    Event::listen(PaymentStatusChanged::class, fn () => throw new RuntimeException('listener bug'));

    $payment = makePayment();
    fakeEsewaStatus($payment, 'COMPLETE');

    $this->get("/nepal-pay/esewa/{$payment->uuid}/return")->assertRedirect("https://shop.test/?payment={$payment->uuid}");

    expect($completed)->toBe(1)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Completed)
        ->and($payment->fresh()->completion_dispatched_at)->not->toBeNull();
});

it('redelivers PaymentCompleted from reconcile when its listener failed', function () {
    $calls = 0;
    Event::listen(PaymentCompleted::class, function () use (&$calls) {
        if (++$calls === 1) {
            throw new RuntimeException('mail server down');
        }
    });

    $payment = makePayment();
    fakeEsewaStatus($payment, 'COMPLETE');

    // The customer is still redirected to the success page, not shown a 500.
    $this->get("/nepal-pay/esewa/{$payment->uuid}/return")->assertRedirect("https://shop.test/?payment={$payment->uuid}");
    expect($payment->fresh()->completion_dispatched_at)->toBeNull();

    $this->artisan('nepal-pay:reconcile')->assertSuccessful();
    expect($calls)->toBe(1); // too soon: the original dispatch may still be running

    $this->travel(6)->minutes();
    $this->artisan('nepal-pay:reconcile')->expectsOutputToContain('Redelivered PaymentCompleted for 1')->assertSuccessful();
    $this->artisan('nepal-pay:reconcile')->assertSuccessful();

    expect($calls)->toBe(2)
        ->and($payment->fresh()->completion_dispatched_at)->not->toBeNull();
});

it('reconciles an eSewa payment that expired locally but completed later', function () {
    $payment = makePayment();
    $payment->forceFill(['created_at' => now()->subMinutes(61)])->save();

    Http::fakeSequence('rc.esewa.com.np/*')
        ->push(esewaStatus($payment, 'NOT_FOUND'))
        ->push(esewaStatus($payment, 'COMPLETE'));

    $this->artisan('nepal-pay:reconcile');
    expect($payment->fresh()->status)->toBe(PaymentStatus::Expired);

    $this->artisan('nepal-pay:reconcile');
    expect($payment->fresh()->status)->toBe(PaymentStatus::Completed);
});

it('does not dispatch events for a verify inside a transaction that rolls back', function () {
    Event::fake([PaymentCompleted::class]);
    $payment = makePayment();
    fakeEsewaStatus($payment, 'COMPLETE');

    try {
        DB::transaction(function () use ($payment) {
            NepalPay::verify($payment);

            throw new RuntimeException('app rolled back');
        });
    } catch (RuntimeException) {
    }

    Event::assertNotDispatched(PaymentCompleted::class);
    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);

    NepalPay::verify($payment->fresh());
    Event::assertDispatchedTimes(PaymentCompleted::class, 1);
});

it('flags a genuinely signed eSewa callback that reports a different amount', function () {
    Event::fake([PaymentAmountMismatch::class, PaymentCompleted::class]);
    Http::fake();
    $payment = makePayment(['amount' => 100000]);

    $this->get("/nepal-pay/esewa/{$payment->uuid}/return?".http_build_query([
        'data' => esewaCallbackData($payment, ['total_amount' => '10.0']),
    ]))->assertStatus(400);

    expect($payment->fresh()->amount_mismatch_at)->not->toBeNull();
    Event::assertDispatched(PaymentAmountMismatch::class, fn ($e) => $e->reportedAmount === 1000);

    // From now on nobody completes it automatically, even if the status API says COMPLETE.
    fakeEsewaStatus($payment, 'COMPLETE');
    NepalPay::verify($payment->fresh());
    $this->artisan('nepal-pay:reconcile', ['--older-than' => 0]);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
    Event::assertNotDispatched(PaymentCompleted::class);
    Http::assertNothingSent();
});

it('alerts about an amount mismatch once and then stops checking', function () {
    Event::fake([PaymentAmountMismatch::class]);
    $payment = makePayment(['gateway' => 'khalti', 'gateway_token' => 'pidx-1', 'amount' => 100000]);
    Http::fake(['dev.khalti.com/*' => Http::response(['pidx' => 'pidx-1', 'total_amount' => 1000, 'status' => 'Completed'])]);

    NepalPay::verify($payment);
    NepalPay::verify($payment);
    $this->get("/nepal-pay/khalti/{$payment->uuid}/return");

    Event::assertDispatchedTimes(PaymentAmountMismatch::class, 1);
    Http::assertSentCount(1);
});

it('checks the least recently verified payments first', function () {
    $checkedRecently = makePayment();
    $checkedRecently->forceFill(['created_at' => now()->subMinutes(30), 'verified_at' => now()->subMinute()])->save();
    $neverChecked = makePayment();
    $neverChecked->forceFill(['created_at' => now()->subMinutes(20)])->save();

    Http::fake(['rc.esewa.com.np/*' => fn ($request) => Http::response(esewaStatus(
        Payment::where('uuid', $request['transaction_uuid'])->sole(),
        'PENDING',
    ))]);

    $this->artisan('nepal-pay:reconcile', ['--limit' => 1])->assertSuccessful();

    Http::assertSent(fn ($request) => $request['transaction_uuid'] === $neverChecked->uuid);
    Http::assertSentCount(1);
});

it('keeps sandbox mode off unless it is turned on', function () {
    expect((require __DIR__.'/../../config/nepal-pay.php')['sandbox'])->toBeFalse();
});
