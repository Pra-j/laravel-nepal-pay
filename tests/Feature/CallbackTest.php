<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use NepalPay\Events\PaymentCompleted;
use NepalPay\Models\Payment;
use NepalPay\PaymentStatus;

function callbackUrl(Payment $payment, string $outcome = 'return', array $query = []): string
{
    $url = "/nepal-pay/{$payment->gateway}/{$payment->uuid}/{$outcome}";

    return $query === [] ? $url : $url.'?'.http_build_query($query);
}

it('completes an eSewa payment from a genuine callback and redirects to the success URL', function () {
    Event::fake([PaymentCompleted::class]);
    $payment = makePayment(['success_url' => '/orders/42?tab=receipt#top']);
    fakeEsewaStatus($payment, 'COMPLETE');

    $this->get(callbackUrl($payment, query: ['data' => esewaCallbackData($payment)]))
        ->assertRedirect("https://shop.test/orders/42?tab=receipt&payment={$payment->uuid}#top");

    expect($payment->fresh()->status)->toBe(PaymentStatus::Completed);
    Event::assertDispatchedTimes(PaymentCompleted::class, 1);
});

it('accepts eSewa data whose "+" arrived as a space', function () {
    $payment = makePayment();
    fakeEsewaStatus($payment, 'COMPLETE');
    $data = esewaCallbackData($payment);

    // Simulate an unencoded "+" in the query string by sending a literal space.
    $this->get(callbackUrl($payment).'?data='.str_replace('+', '%20', $data))->assertRedirect();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Completed);
});

it('trusts the status API, not the callback, even when the callback is genuinely signed', function () {
    $payment = makePayment();
    fakeEsewaStatus($payment, 'PENDING');

    $this->get(callbackUrl($payment, query: ['data' => esewaCallbackData($payment)]))
        ->assertRedirect("https://shop.test/?payment={$payment->uuid}");

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
});

it('rejects forged or mismatched eSewa callbacks without calling eSewa', function (Closure $data) {
    Http::fake();
    $payment = makePayment();

    $this->get(callbackUrl($payment, query: ['data' => $data($payment)]))->assertStatus(400);

    Http::assertNothingSent();
    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
})->with([
    'wrong secret' => fn ($p) => esewaCallbackData($p, secret: 'attacker-guess'),
    'tampered after signing' => fn ($p) => base64_encode(str_replace('"status":"COMPLETE"', '"status":"COMPLETED"', base64_decode(esewaCallbackData($p)))),
    'signs too few fields' => fn ($p) => esewaCallbackData($p, signedFieldNames: 'transaction_uuid,signed_field_names'),
    'signed for another payment' => fn ($p) => esewaCallbackData($p, ['transaction_uuid' => '0197e3f0-0000-7000-8000-000000000000']),
    'signed for another merchant' => fn ($p) => esewaCallbackData($p, ['product_code' => 'OTHER']),
    'not base64' => fn () => '***',
    'not json' => fn () => base64_encode('hello'),
    'nested json' => fn () => base64_encode('{"a":{"b":1}}'),
    'oversized' => fn () => str_repeat('A', 5000),
]);

it('does not cancel a payment just because the cancel URL was hit', function () {
    $payment = makePayment(['failure_url' => '/checkout']);
    fakeEsewaStatus($payment, 'NOT_FOUND');

    $this->get(callbackUrl($payment, 'cancel'))->assertRedirect("https://shop.test/checkout?payment={$payment->uuid}");

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
});

it('verifies Khalti callbacks with the lookup API', function () {
    $payment = makePayment(['gateway' => 'khalti', 'gateway_token' => 'pidx-1']);
    Http::fake(['dev.khalti.com/*' => Http::response(['pidx' => 'pidx-1', 'total_amount' => 100000, 'status' => 'Completed', 'transaction_id' => 'T1'])]);

    // Query values a customer could edit are ignored; only the lookup counts.
    $this->get(callbackUrl($payment, query: ['pidx' => 'pidx-1', 'status' => 'Completed', 'amount' => 1]))->assertRedirect();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Completed);
});

it('rejects a Khalti callback for a different pidx or order', function (array $query) {
    Http::fake();
    $payment = makePayment(['gateway' => 'khalti', 'gateway_token' => 'pidx-1']);

    $this->get(callbackUrl($payment, query: $query))->assertStatus(400);

    Http::assertNothingSent();
})->with([
    [['pidx' => 'pidx-2']],
    [['pidx' => ['pidx-1']]],
    [['purchase_order_id' => 'other']],
]);

it('returns 404 for unknown payments and gateway mismatches without calling out', function () {
    Http::fake();
    $payment = makePayment(['gateway' => 'esewa']);

    $this->get('/nepal-pay/esewa/0197e3f0-0000-7000-8000-000000000000/return')->assertNotFound();
    $this->get("/nepal-pay/khalti/{$payment->uuid}/return")->assertNotFound();
    $this->get("/nepal-pay/paypal/{$payment->uuid}/return")->assertNotFound();
    $this->get('/nepal-pay/esewa/not-a-uuid/return')->assertNotFound();

    Http::assertNothingSent();
});

it('does not call the gateway again for a completed payment', function () {
    Http::fake();
    $payment = makePayment(['status' => PaymentStatus::Completed, 'success_url' => '/thanks']);

    $this->get(callbackUrl($payment))->assertRedirect("https://shop.test/thanks?payment={$payment->uuid}");

    Http::assertNothingSent();
});

it('leaves the payment alone and still redirects when the gateway is down', function () {
    $payment = makePayment();
    Http::fake(['rc.esewa.com.np/*' => Http::response('', 503)]);

    $this->get(callbackUrl($payment))->assertRedirect("https://shop.test/?payment={$payment->uuid}");

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
});

it('rate limits callbacks', function () {
    config(['nepal-pay.routes.rate_limit' => 3]);
    Http::fake();
    $payment = makePayment(['status' => PaymentStatus::Completed]);

    foreach (range(1, 3) as $_) {
        $this->get(callbackUrl($payment))->assertRedirect();
    }

    $this->get(callbackUrl($payment))->assertStatus(429);
});
