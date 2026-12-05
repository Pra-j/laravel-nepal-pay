<?php

use NepalPay\Facades\NepalPay;
use NepalPay\PaymentStatus;

/*
 * These tests call Khalti's real sandbox with the public test key from
 * Khalti's documentation. Run them with:
 *   NEPAL_PAY_SANDBOX_TESTS=1 vendor/bin/pest --group=sandbox
 */

beforeEach(function () {
    if (! getenv('NEPAL_PAY_SANDBOX_TESTS')) {
        $this->markTestSkipped('Set NEPAL_PAY_SANDBOX_TESTS=1 to call the Khalti sandbox.');
    }

    config(['nepal-pay.gateways.khalti.secret_key' => getenv('KHALTI_SANDBOX_KEY') ?: 'live_secret_key_68791341fdd94846a146f0457ff7b455']);
});

it('starts a payment the Khalti sandbox accepts', function () {
    $checkout = NepalPay::checkout('khalti', 15000, 'Sandbox check');

    expect($checkout->url())->toStartWith('https://test-pay.khalti.com/')
        ->and($checkout->payment->fresh()->gateway_token)->not->toBeEmpty();
})->group('sandbox');

it('looks up an unpaid payment as pending', function () {
    $payment = NepalPay::checkout('khalti', 15000, 'Sandbox check')->payment->fresh();

    expect(NepalPay::verify($payment)->status)->toBe(PaymentStatus::Pending)
        ->and($payment->gateway_response['status'])->toBeIn(['Initiated', 'Pending']);
})->group('sandbox');
