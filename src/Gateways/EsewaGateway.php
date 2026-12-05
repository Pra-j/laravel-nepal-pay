<?php

namespace NepalPay\Gateways;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use JsonException;
use NepalPay\Checkout;
use NepalPay\Exceptions\AmountMismatchException;
use NepalPay\Exceptions\ConfigurationException;
use NepalPay\Exceptions\GatewayException;
use NepalPay\Exceptions\InvalidCallbackException;
use NepalPay\Models\Payment;
use NepalPay\PaymentStatus;
use NepalPay\Support\Amount;
use NepalPay\Support\FlatJson;
use NepalPay\Verification;

/**
 * eSewa ePay v2.
 *
 * @see https://developer.esewa.com.np/pages/Epay
 */
final class EsewaGateway extends HttpGateway
{
    /** eSewa's public test merchant. Only ever used in sandbox mode. */
    public const TEST_PRODUCT_CODE = 'EPAYTEST';

    public const TEST_SECRET_KEY = '8gBm/:&EnhH.1/q';

    private const URLS = [
        'sandbox' => [
            'form' => 'https://rc-epay.esewa.com.np/api/epay/main/v2/form',
            'status' => 'https://rc.esewa.com.np/api/epay/transaction/status/',
        ],
        'live' => [
            'form' => 'https://epay.esewa.com.np/api/epay/main/v2/form',
            'status' => 'https://epay.esewa.com.np/api/epay/transaction/status/',
        ],
    ];

    private const REQUEST_SIGNED_FIELDS = ['total_amount', 'transaction_uuid', 'product_code'];

    /** Fields a callback signature must cover before we accept it. */
    private const CALLBACK_SIGNED_FIELDS = ['transaction_code', 'status', 'total_amount', 'transaction_uuid', 'product_code', 'signed_field_names'];

    private const MAX_CALLBACK_LENGTH = 4096;

    private readonly string $productCode;

    private readonly string $secretKey;

    /**
     * @param  array{product_code?: ?string, secret_key?: ?string}  $config
     * @param  array{timeout: int, retries: int}  $httpOptions
     */
    public function __construct(
        array $config,
        Factory $http,
        bool $sandbox,
        array $httpOptions,
        private readonly int $expiryMinutes,
    ) {
        parent::__construct($http, $sandbox, $httpOptions);

        $productCode = (string) ($config['product_code'] ?? '');
        $secretKey = (string) ($config['secret_key'] ?? '');

        if ($sandbox && $productCode === '' && $secretKey === '') {
            $productCode = self::TEST_PRODUCT_CODE;
            $secretKey = self::TEST_SECRET_KEY;
        }

        if ($productCode === '' || $secretKey === '') {
            throw new ConfigurationException('Set ESEWA_PRODUCT_CODE and ESEWA_SECRET_KEY to use eSewa outside sandbox mode.');
        }

        if (! $sandbox && ($productCode === self::TEST_PRODUCT_CODE || $secretKey === self::TEST_SECRET_KEY)) {
            throw new ConfigurationException('eSewa test credentials cannot be used in live mode.');
        }

        $this->productCode = $productCode;
        $this->secretKey = $secretKey;
    }

    public function minimumAmount(): int
    {
        return 100;
    }

    public function initiate(Payment $payment, string $returnUrl, string $cancelUrl): Checkout
    {
        $total = Amount::toRupees($payment->amount);

        $fields = [
            'amount' => $total,
            'tax_amount' => '0',
            'product_service_charge' => '0',
            'product_delivery_charge' => '0',
            'total_amount' => $total,
            'transaction_uuid' => $payment->uuid,
            'product_code' => $this->productCode,
            'success_url' => $returnUrl,
            'failure_url' => $cancelUrl,
            'signed_field_names' => implode(',', self::REQUEST_SIGNED_FIELDS),
        ];

        $fields['signature'] = $this->sign($fields, self::REQUEST_SIGNED_FIELDS);

        return Checkout::form($payment, $this->url('form'), $fields);
    }

    public function verify(Payment $payment): Verification
    {
        $response = $this->lookup('eSewa', fn ($request) => $request->get($this->url('status'), [
            'product_code' => $this->productCode,
            'total_amount' => Amount::toRupees($payment->amount),
            'transaction_uuid' => $payment->uuid,
        ]));

        if (! $response->successful()) {
            throw new GatewayException("eSewa status check failed (HTTP {$response->status()}).");
        }

        $body = $this->decode($response, 'eSewa');

        if (($body['transaction_uuid'] ?? null) !== $payment->uuid || ($body['product_code'] ?? null) !== $this->productCode) {
            throw new GatewayException('eSewa status response does not match the payment.');
        }

        $status = match ($body['status'] ?? null) {
            'COMPLETE' => PaymentStatus::Completed,
            'PENDING', 'AMBIGUOUS' => PaymentStatus::Pending,
            'NOT_FOUND' => $payment->created_at !== null && $payment->created_at->lte(now()->subMinutes($this->expiryMinutes))
                ? PaymentStatus::Expired
                : PaymentStatus::Pending,
            'CANCELED' => PaymentStatus::Canceled,
            'FULL_REFUND' => PaymentStatus::Refunded,
            'PARTIAL_REFUND' => PaymentStatus::PartiallyRefunded,
            default => throw new GatewayException('eSewa returned an unknown payment status.'),
        };

        $amount = $body['total_amount'] ?? null;
        $refId = $body['ref_id'] ?? null;

        return new Verification(
            status: $status,
            amount: is_string($amount) || is_int($amount) || is_float($amount) ? Amount::parseRupees($amount) : null,
            transactionId: is_string($refId) && $refId !== '' ? $refId : null,
            raw: $body,
        );
    }

    public function validateCallback(Payment $payment, Request $request): void
    {
        $data = $request->query('data');

        // The cancel route carries no data, and the status check decides either way.
        if ($data === null) {
            return;
        }

        if (! is_string($data) || $data === '' || strlen($data) > self::MAX_CALLBACK_LENGTH) {
            throw new InvalidCallbackException('Malformed eSewa callback.');
        }

        // Base64 never contains spaces; they come from an unencoded "+" in the query string.
        $json = base64_decode(str_replace(' ', '+', $data), true);

        if ($json === false) {
            throw new InvalidCallbackException('eSewa callback is not valid base64.');
        }

        try {
            $fields = FlatJson::decode($json);
        } catch (JsonException) {
            throw new InvalidCallbackException('eSewa callback is not a flat JSON object.');
        }

        $signature = $fields['signature'] ?? null;
        $signedNames = explode(',', (string) ($fields['signed_field_names'] ?? ''));

        if (! is_string($signature) || array_diff(self::CALLBACK_SIGNED_FIELDS, $signedNames) !== []) {
            throw new InvalidCallbackException('eSewa callback does not sign the required fields.');
        }

        foreach ($signedNames as $name) {
            if (! isset($fields[$name]) || $name === 'signature') {
                throw new InvalidCallbackException('eSewa callback signs a missing field.');
            }
        }

        /** @var array<string, string> $fields */
        if (! hash_equals($this->sign($fields, $signedNames), $signature)) {
            throw new InvalidCallbackException('eSewa callback signature is invalid.');
        }

        if ($fields['transaction_uuid'] !== $payment->uuid || $fields['product_code'] !== $this->productCode) {
            throw new InvalidCallbackException('eSewa callback belongs to a different payment.');
        }

        // eSewa's status API answers for the amount we ask about, so the signed
        // callback is the one place eSewa states the amount it actually charged.
        $charged = Amount::parseRupees($fields['total_amount']);

        if ($charged !== $payment->amount) {
            throw new AmountMismatchException($charged);
        }
    }

    /**
     * @param  array<string, string>  $fields
     * @param  list<string>  $names
     */
    public function sign(array $fields, array $names): string
    {
        $message = implode(',', array_map(fn (string $name) => $name.'='.$fields[$name], $names));

        return base64_encode(hash_hmac('sha256', $message, $this->secretKey, true));
    }

    private function url(string $type): string
    {
        return self::URLS[$this->sandbox ? 'sandbox' : 'live'][$type];
    }
}
