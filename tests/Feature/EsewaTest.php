<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use NepalPay\Events\PaymentCompleted;
use NepalPay\Events\PaymentStatusChanged;
use NepalPay\Exceptions\ConfigurationException;
use NepalPay\Exceptions\GatewayException;
use NepalPay\Facades\NepalPay;
use NepalPay\Gateways\EsewaGateway;
use NepalPay\PaymentStatus;

it('builds a signed eSewa form for a new pending payment', function () {
    $checkout = NepalPay::checkout('esewa', 11050, 'Order #42');
    $payment = $checkout->payment;
    $fields = $checkout->fields();

    expect($payment->status)->toBe(PaymentStatus::Pending)
        ->and($payment->livemode)->toBeFalse()
        ->and($payment->amount)->toBe(11050)
        ->and($checkout->isRedirect())->toBeFalse()
        ->and($checkout->url())->toBe('https://rc-epay.esewa.com.np/api/epay/main/v2/form')
        ->and($fields['total_amount'])->toBe('110.50')
        ->and($fields['amount'])->toBe('110.50')
        ->and($fields['transaction_uuid'])->toBe($payment->uuid)
        ->and($fields['product_code'])->toBe('EPAYTEST')
        ->and($fields['success_url'])->toBe("https://shop.test/nepal-pay/esewa/{$payment->uuid}/return")
        ->and($fields['failure_url'])->toBe("https://shop.test/nepal-pay/esewa/{$payment->uuid}/cancel");

    $message = "total_amount=110.50,transaction_uuid={$payment->uuid},product_code=EPAYTEST";
    expect($fields['signature'])->toBe(base64_encode(hash_hmac('sha256', $message, EsewaGateway::TEST_SECRET_KEY, true)));
});

it('renders an auto-submitting form that is not cached', function () {
    $checkout = NepalPay::checkout('esewa', 10000, 'Order <b>1</b>');

    $response = $checkout->toResponse(request());

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->getContent())
        ->toContain('action="https://rc-epay.esewa.com.np/api/epay/main/v2/form"')
        ->toContain('name="signature"')
        ->not->toContain('<b>1</b>');
});

it('matches the signature from the eSewa documentation', function () {
    $gateway = NepalPay::gateway('esewa');
    $fields = [
        'transaction_code' => '000AWEO',
        'status' => 'COMPLETE',
        'total_amount' => '1000.0',
        'transaction_uuid' => '250610-162413',
        'product_code' => 'EPAYTEST',
        'signed_field_names' => 'transaction_code,status,total_amount,transaction_uuid,product_code,signed_field_names',
    ];

    expect($gateway->sign($fields, array_keys($fields)))->toBe('62GcfZTmVkzhtUeh+QJ1AqiJrjoWWGof3U+eTPTZ7fA=');
});

it('completes a payment only when the status API confirms it', function () {
    Event::fake([PaymentCompleted::class, PaymentStatusChanged::class]);
    $payment = makePayment(['amount' => 11050]);
    fakeEsewaStatus($payment, 'COMPLETE', 110.5);

    NepalPay::verify($payment);

    expect($payment->status)->toBe(PaymentStatus::Completed)
        ->and($payment->gateway_transaction_id)->toBe('0007G36')
        ->and($payment->completed_at)->not->toBeNull();

    Http::assertSent(fn (Request $request) => $request->url() === 'https://rc.esewa.com.np/api/epay/transaction/status/?'.http_build_query([
        'product_code' => 'EPAYTEST',
        'total_amount' => '110.50',
        'transaction_uuid' => $payment->uuid,
    ]));
    Event::assertDispatchedTimes(PaymentCompleted::class, 1);
    Event::assertDispatched(PaymentStatusChanged::class, fn ($e) => $e->from === PaymentStatus::Pending);
});

it('fires PaymentCompleted once no matter how often it is verified', function () {
    Event::fake([PaymentCompleted::class]);
    $payment = makePayment();
    fakeEsewaStatus($payment, 'COMPLETE');

    NepalPay::verify($payment);
    NepalPay::verify($payment);
    NepalPay::verify($payment->fresh());

    Event::assertDispatchedTimes(PaymentCompleted::class, 1);
});

it('maps eSewa statuses', function (string $esewa, PaymentStatus $expected) {
    $payment = makePayment();
    fakeEsewaStatus($payment, $esewa);

    expect(NepalPay::verify($payment)->status)->toBe($expected);
})->with([
    ['PENDING', PaymentStatus::Pending],
    ['AMBIGUOUS', PaymentStatus::Pending],
    ['NOT_FOUND', PaymentStatus::Pending],
    ['CANCELED', PaymentStatus::Canceled],
    ['FULL_REFUND', PaymentStatus::Refunded],
    ['PARTIAL_REFUND', PaymentStatus::PartiallyRefunded],
]);

it('expires a payment eSewa never saw, but still completes it if eSewa confirms later', function () {
    $payment = makePayment();
    $payment->forceFill(['created_at' => now()->subMinutes(61)])->save();

    Http::fakeSequence('rc.esewa.com.np/*')
        ->push(esewaStatus($payment, 'NOT_FOUND'))
        ->push(esewaStatus($payment, 'COMPLETE'));

    expect(NepalPay::verify($payment)->status)->toBe(PaymentStatus::Expired);
    expect(NepalPay::verify($payment)->status)->toBe(PaymentStatus::Completed);
});

it('never un-completes a payment', function () {
    $payment = makePayment(['status' => PaymentStatus::Completed]);
    fakeEsewaStatus($payment, 'CANCELED');

    expect(NepalPay::verify($payment)->status)->toBe(PaymentStatus::Completed);
});

it('refuses a status response for another payment or merchant', function (array $override) {
    $payment = makePayment();
    Http::fake(['rc.esewa.com.np/*' => Http::response(array_merge(esewaStatus($payment, 'COMPLETE'), $override))]);

    expect(fn () => NepalPay::verify($payment))->toThrow(GatewayException::class);
    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
})->with([
    'other uuid' => [['transaction_uuid' => 'someone-else']],
    'other merchant' => [['product_code' => 'OTHER']],
]);

it('fails closed on unknown statuses, errors and garbage', function (Closure $response) {
    $payment = makePayment();
    Http::fake(['rc.esewa.com.np/*' => $response($payment)]);

    expect(fn () => NepalPay::verify($payment))->toThrow(GatewayException::class);
    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
})->with([
    'unknown status' => fn ($payment) => Http::response(['status' => 'SUCCESS'] + esewaStatus($payment, 'x')),
    'server error' => fn () => Http::response('oops', 500),
    'html' => fn () => Http::response('<html>maintenance</html>', 200),
]);

it('refuses live mode with missing or test credentials', function (array $config) {
    config(['nepal-pay.sandbox' => false, 'nepal-pay.gateways.esewa' => $config]);

    NepalPay::gateway('esewa');
})->with([
    'missing' => [[]],
    'test product code' => [['product_code' => 'EPAYTEST', 'secret_key' => 'real-secret']],
    'test secret' => [['product_code' => 'NP-MERCHANT', 'secret_key' => EsewaGateway::TEST_SECRET_KEY]],
])->throws(ConfigurationException::class);
