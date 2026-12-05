<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use NepalPay\Events\PaymentAmountMismatch;
use NepalPay\Events\PaymentCompleted;
use NepalPay\Exceptions\ConfigurationException;
use NepalPay\Exceptions\GatewayException;
use NepalPay\Facades\NepalPay;
use NepalPay\Models\Payment;
use NepalPay\PaymentStatus;

function fakeKhaltiInitiate(array $body = [], int $status = 200): void
{
    Http::fake(['dev.khalti.com/api/v2/epayment/initiate/' => Http::response($body + [
        'pidx' => 'bZQLD9wRVWo4CdESSfuSsB',
        'payment_url' => 'https://test-pay.khalti.com/?pidx=bZQLD9wRVWo4CdESSfuSsB',
        'expires_at' => '2026-12-05T16:26:16.471649+05:45',
        'expires_in' => 1800,
    ], $status)]);
}

function fakeKhaltiLookup(string $status, int $amount = 100000, int $http = 200, string $pidx = 'pidx-1'): void
{
    Http::fake(['dev.khalti.com/api/v2/epayment/lookup/' => Http::response([
        'pidx' => $pidx,
        'total_amount' => $amount,
        'status' => $status,
        'transaction_id' => $status === 'Completed' ? 'GFq9PFS7b2iYvL8Lir9oXe' : null,
        'fee' => 0,
        'refunded' => false,
    ], $http)]);
}

it('initiates a Khalti payment and redirects to Khalti', function () {
    fakeKhaltiInitiate();

    $checkout = NepalPay::checkout('khalti', 150000, 'Order #7');

    expect($checkout->isRedirect())->toBeTrue()
        ->and($checkout->url())->toBe('https://test-pay.khalti.com/?pidx=bZQLD9wRVWo4CdESSfuSsB')
        ->and($checkout->payment->fresh()->gateway_token)->toBe('bZQLD9wRVWo4CdESSfuSsB')
        ->and($checkout->toResponse(request())->getTargetUrl())->toBe($checkout->url());

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Key test_khalti_secret')
        && $request['amount'] === 150000
        && $request['purchase_order_id'] === $checkout->payment->uuid
        && $request['return_url'] === "https://shop.test/nepal-pay/khalti/{$checkout->payment->uuid}/return"
        && $request['website_url'] === 'https://shop.test');
});

it('enforces the Khalti minimum before calling Khalti', function () {
    Http::fake();

    expect(fn () => NepalPay::checkout('khalti', 999, 'Too cheap'))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('marks the payment failed when Khalti rejects it, without leaking the secret', function () {
    fakeKhaltiInitiate(['error_key' => 'validation_error', 'amount' => ['Amount should be greater than Rs. 10']], 400);

    try {
        NepalPay::checkout('khalti', 150000, 'Order #8');
        $this->fail('Expected a GatewayException.');
    } catch (GatewayException $e) {
        expect($e->getMessage())->toContain('HTTP 400')->toContain('validation_error')->not->toContain('test_khalti_secret');
    }

    expect(Payment::sole()->status)->toBe(PaymentStatus::Failed);
});

it('refuses a payment_url that does not point at Khalti', function (string $url) {
    fakeKhaltiInitiate(['payment_url' => $url]);

    expect(fn () => NepalPay::checkout('khalti', 150000, 'Order #9'))->toThrow(GatewayException::class);
    expect(Payment::sole()->status)->toBe(PaymentStatus::Failed);
})->with([
    'http://test-pay.khalti.com/?pidx=x',
    'https://evil.example/?pidx=x',
    'https://khalti.com.evil.example/',
    'https://evilkhalti.com/',
    'javascript:alert(1)',
]);

it('completes a Khalti payment from the lookup API', function () {
    Event::fake([PaymentCompleted::class]);
    $payment = makePayment(['gateway' => 'khalti', 'gateway_token' => 'pidx-1']);
    fakeKhaltiLookup('Completed');

    NepalPay::verify($payment);

    expect($payment->status)->toBe(PaymentStatus::Completed)
        ->and($payment->gateway_transaction_id)->toBe('GFq9PFS7b2iYvL8Lir9oXe');
    Http::assertSent(fn (Request $request) => $request['pidx'] === 'pidx-1' && $request->hasHeader('Authorization', 'Key test_khalti_secret'));
    Event::assertDispatchedTimes(PaymentCompleted::class, 1);
});

it('does not complete a payment when Khalti reports a different amount', function () {
    Event::fake([PaymentCompleted::class, PaymentAmountMismatch::class]);
    $payment = makePayment(['gateway' => 'khalti', 'gateway_token' => 'pidx-1', 'amount' => 100000]);
    fakeKhaltiLookup('Completed', amount: 1000);

    NepalPay::verify($payment);

    expect($payment->status)->toBe(PaymentStatus::Pending);
    Event::assertNotDispatched(PaymentCompleted::class);
    Event::assertDispatched(PaymentAmountMismatch::class, fn ($e) => $e->reportedAmount === 1000);
});

it('maps Khalti statuses, including the ones sent with HTTP 400', function (string $khalti, int $http, PaymentStatus $expected) {
    $payment = makePayment(['gateway' => 'khalti', 'gateway_token' => 'pidx-1']);
    fakeKhaltiLookup($khalti, http: $http);

    expect(NepalPay::verify($payment)->status)->toBe($expected);
})->with([
    ['Pending', 200, PaymentStatus::Pending],
    ['Initiated', 200, PaymentStatus::Pending],
    ['Expired', 400, PaymentStatus::Expired],
    ['User canceled', 400, PaymentStatus::Canceled],
    ['Refunded', 200, PaymentStatus::Refunded],
    ['Partially Refunded', 200, PaymentStatus::PartiallyRefunded],
]);

it('fails closed on bad lookups', function (Closure $fake) {
    $payment = makePayment(['gateway' => 'khalti', 'gateway_token' => 'pidx-1']);
    $fake();

    expect(fn () => NepalPay::verify($payment))->toThrow(GatewayException::class);
    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
})->with([
    'unknown status' => fn () => fakeKhaltiLookup('Success'),
    'other pidx' => fn () => fakeKhaltiLookup('Completed', pidx: 'pidx-2'),
    'unauthorized' => fn () => Http::fake(['dev.khalti.com/*' => Http::response(['detail' => 'Invalid token.', 'status_code' => 401], 401)]),
    'not found' => fn () => Http::fake(['dev.khalti.com/*' => Http::response(['detail' => 'Not found.', 'error_key' => 'validation_error'], 404)]),
    '400 without status' => fn () => Http::fake(['dev.khalti.com/*' => Http::response(['detail' => 'Not found.'], 400)]),
]);

it('will not attach one Khalti transaction to two payments', function () {
    $first = makePayment(['gateway' => 'khalti', 'gateway_token' => 'pidx-1']);
    $second = makePayment(['gateway' => 'khalti', 'gateway_token' => 'pidx-2']);

    // Both lookups report the same Khalti transaction.
    Http::fake(['dev.khalti.com/*' => fn ($request) => Http::response([
        'pidx' => $request['pidx'],
        'total_amount' => 100000,
        'status' => 'Completed',
        'transaction_id' => 'SAME-TXN',
    ])]);
    NepalPay::verify($first);

    expect(fn () => NepalPay::verify($second))->toThrow(GatewayException::class, 'already attached');
    expect($second->fresh()->status)->toBe(PaymentStatus::Pending);
});

it('requires a Khalti secret key', function () {
    config(['nepal-pay.gateways.khalti.secret_key' => null]);

    NepalPay::gateway('khalti');
})->throws(ConfigurationException::class);
