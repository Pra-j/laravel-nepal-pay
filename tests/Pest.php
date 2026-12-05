<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use NepalPay\Gateways\EsewaGateway;
use NepalPay\Models\Payment;
use NepalPay\PaymentStatus;
use NepalPay\Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Sandbox');

/**
 * Build the base64 `data` query value eSewa sends to the success URL,
 * signed with the sandbox secret unless told otherwise.
 *
 * @param  array<string, string>  $overrides
 */
function esewaCallbackData(Payment $payment, array $overrides = [], ?string $secret = null, ?string $signedFieldNames = null): string
{
    $fields = array_merge([
        'transaction_code' => '000AWEO',
        'status' => 'COMPLETE',
        'total_amount' => '1000.0',
        'transaction_uuid' => $payment->uuid,
        'product_code' => EsewaGateway::TEST_PRODUCT_CODE,
        'signed_field_names' => $signedFieldNames ?? 'transaction_code,status,total_amount,transaction_uuid,product_code,signed_field_names',
    ], $overrides);

    $message = implode(',', array_map(
        fn (string $name) => $name.'='.$fields[$name],
        explode(',', $fields['signed_field_names']),
    ));
    $fields['signature'] = base64_encode(hash_hmac('sha256', $message, $secret ?? EsewaGateway::TEST_SECRET_KEY, true));

    // eSewa sends total_amount as a bare JSON number.
    $json = json_encode($fields, JSON_UNESCAPED_SLASHES);
    $json = str_replace('"total_amount":"'.$fields['total_amount'].'"', '"total_amount":'.$fields['total_amount'], $json);

    return base64_encode($json);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function makePayment(array $attributes = []): Payment
{
    $payment = new Payment;
    $payment->forceFill(array_merge([
        'uuid' => (string) Str::uuid7(),
        'gateway' => 'esewa',
        'livemode' => false,
        'amount' => 100000,
        'status' => PaymentStatus::Pending,
        'description' => 'Order #1',
    ], $attributes))->save();

    return $payment;
}

function esewaStatus(Payment $payment, string $status, string|float $amount = 1000.0): array
{
    return [
        'product_code' => EsewaGateway::TEST_PRODUCT_CODE,
        'transaction_uuid' => $payment->uuid,
        'total_amount' => $amount,
        'status' => $status,
        'ref_id' => $status === 'COMPLETE' ? '0007G36' : null,
    ];
}

function fakeEsewaStatus(Payment $payment, string $status, string|float $amount = 1000.0): void
{
    Http::fake(['rc.esewa.com.np/*' => Http::response(esewaStatus($payment, $status, $amount))]);
}
