<?php

use Illuminate\Support\Facades\Http;
use NepalPay\Facades\NepalPay;
use NepalPay\PaymentStatus;

/*
 * These tests call eSewa's real sandbox. Run them with:
 *   NEPAL_PAY_SANDBOX_TESTS=1 vendor/bin/pest --group=sandbox
 */

beforeEach(function () {
    if (! getenv('NEPAL_PAY_SANDBOX_TESTS')) {
        $this->markTestSkipped('Set NEPAL_PAY_SANDBOX_TESTS=1 to call the eSewa sandbox.');
    }
});

it('gets a form that the eSewa sandbox accepts', function () {
    $checkout = NepalPay::checkout('esewa', 11050, 'Sandbox check');

    $response = Http::asForm()->withoutRedirecting()->post($checkout->url(), $checkout->fields());

    // eSewa redirects to its login page for a valid signature and answers 400 "ES104" otherwise.
    expect($response->status())->toBe(302)
        ->and($response->header('Location'))->toContain('esewa.com.np');
})->group('sandbox');

it('gets a status the eSewa sandbox recognises for an unpaid payment', function () {
    $payment = NepalPay::checkout('esewa', 11050, 'Sandbox check')->payment;

    expect(NepalPay::verify($payment)->status)->toBe(PaymentStatus::Pending)
        ->and($payment->gateway_response['status'])->toBe('NOT_FOUND');
})->group('sandbox');
