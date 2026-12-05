<?php

use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;
use NepalPay\Exceptions\ConfigurationException;
use NepalPay\Facades\NepalPay;
use NepalPay\Models\Payment;
use NepalPay\PaymentStatus;

it('refuses sandbox mode in production', function () {
    config(['app.env' => 'production']);

    NepalPay::checkout('esewa', 10000, 'Order');
})->throws(ConfigurationException::class, 'sandbox mode while APP_ENV is production');

it('allows sandbox mode in production only when explicitly enabled', function () {
    config(['app.env' => 'production', 'nepal-pay.allow_sandbox_in_production' => true]);

    expect(NepalPay::checkout('esewa', 10000, 'Order')->payment->livemode)->toBeFalse();
});

it('will not verify a sandbox payment in live mode', function () {
    Http::fake();
    $payment = makePayment(['livemode' => false]);
    config(['nepal-pay.sandbox' => false, 'nepal-pay.gateways.esewa' => ['product_code' => 'NP-REAL', 'secret_key' => 'real']]);

    expect(fn () => NepalPay::verify($payment))->toThrow(ConfigurationException::class);
    Http::assertNothingSent();
});

it('rejects redirect URLs that would make the callback an open redirect', function (string $url) {
    NepalPay::checkout('esewa', 10000, 'Order', successUrl: $url);
})->with([
    'https://evil.example/phish',
    '//evil.example/phish',
    '/\\evil.example',
    "/\tevil",
    'javascript:alert(1)',
    'https://shop.test.evil.example/',
    'https://evil.example\\@shop.test/',
    'ftp://shop.test/',
])->throws(InvalidArgumentException::class);

it('accepts paths and URLs on allowed hosts', function (string $url) {
    config(['nepal-pay.redirects.allowed_hosts' => ['app.shop.test']]);

    expect(NepalPay::checkout('esewa', 10000, 'Order', successUrl: $url)->payment->success_url)->toBe($url);
})->with([
    '/orders/1',
    'https://shop.test/orders/1',
    'https://SHOP.test/orders/1',
    'https://app.shop.test/orders/1',
]);

it('validates amount, description and gateway', function (Closure $call) {
    $call();
})->with([
    'zero' => fn () => NepalPay::checkout('esewa', 0, 'Order'),
    'negative' => fn () => NepalPay::checkout('esewa', -500, 'Order'),
    'blank description' => fn () => NepalPay::checkout('esewa', 10000, '  '),
    'long description' => fn () => NepalPay::checkout('esewa', 10000, str_repeat('a', 256)),
    'unknown gateway' => fn () => NepalPay::checkout('paypal', 10000, 'Order'),
])->throws(InvalidArgumentException::class);

it('links the payment to a saved payable model', function () {
    $payable = new class extends Model
    {
        protected $table = 'nepal_pay_payments';
    };
    $payable->exists = true;
    $payable->id = 99;

    $payment = NepalPay::checkout('esewa', 10000, 'Order', $payable)->payment;

    expect($payment->payable_type)->toBe($payable->getMorphClass())
        ->and((int) $payment->payable_id)->toBe(99)
        ->and(Payment::forPayable($payable)->count())->toBe(1);
});

it('guards every payment attribute against mass assignment', function () {
    expect(fn () => Payment::create(['status' => PaymentStatus::Completed]))
        ->toThrow(MassAssignmentException::class);
});

it('runs the reconcile command over stale pending payments only', function () {
    $stale = makePayment();
    $stale->forceFill(['created_at' => now()->subMinutes(30)])->save();
    $fresh = makePayment();
    $done = makePayment(['status' => PaymentStatus::Completed]);
    $done->forceFill(['created_at' => now()->subMinutes(30)])->save();

    Http::fake(['rc.esewa.com.np/*' => fn ($request) => Http::response(esewaStatus(
        Payment::where('uuid', $request['transaction_uuid'])->sole(),
        'COMPLETE',
    ))]);

    $this->artisan('nepal-pay:reconcile')->expectsOutputToContain('Checked 1 unsettled payment(s).')->assertSuccessful();

    expect($stale->fresh()->status)->toBe(PaymentStatus::Completed)
        ->and($fresh->fresh()->status)->toBe(PaymentStatus::Pending);
    Http::assertSentCount(1);
});
