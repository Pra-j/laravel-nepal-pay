<?php

namespace NepalPay\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use NepalPay\Checkout;
use NepalPay\Exceptions\ConfigurationException;
use NepalPay\Exceptions\GatewayException;
use NepalPay\Exceptions\InvalidCallbackException;
use NepalPay\Models\Payment;
use NepalPay\PaymentStatus;
use NepalPay\Verification;

/**
 * Khalti ePayment (KPG-2).
 *
 * @see https://docs.khalti.com/khalti-epayment/
 */
final class KhaltiGateway extends HttpGateway
{
    private const BASE_URLS = [
        'sandbox' => 'https://dev.khalti.com/api/v2/',
        'live' => 'https://khalti.com/api/v2/',
    ];

    private readonly string $secretKey;

    private readonly string $websiteUrl;

    /**
     * @param  array{secret_key?: ?string, website_url?: ?string}  $config
     * @param  array{timeout: int, retries: int}  $httpOptions
     */
    public function __construct(array $config, Factory $http, bool $sandbox, array $httpOptions)
    {
        parent::__construct($http, $sandbox, $httpOptions);

        $this->secretKey = (string) ($config['secret_key'] ?? '');
        $this->websiteUrl = (string) ($config['website_url'] ?? '');

        if ($this->secretKey === '') {
            throw new ConfigurationException('Set KHALTI_SECRET_KEY to use Khalti.');
        }

        if (! filter_var($this->websiteUrl, FILTER_VALIDATE_URL)) {
            throw new ConfigurationException('Set KHALTI_WEBSITE_URL (or APP_URL) to a valid URL to use Khalti.');
        }
    }

    public function minimumAmount(): int
    {
        return 1000;
    }

    public function initiate(Payment $payment, string $returnUrl, string $cancelUrl): Checkout
    {
        try {
            $response = $this->authorized()->post($this->url('epayment/initiate/'), [
                'return_url' => $returnUrl,
                'website_url' => $this->websiteUrl,
                'amount' => $payment->amount,
                'purchase_order_id' => $payment->uuid,
                'purchase_order_name' => Str::limit($payment->description, 100, ''),
            ]);
        } catch (ConnectionException $e) {
            throw new GatewayException('Could not reach Khalti.', previous: $e);
        }

        if (! $response->successful()) {
            throw new GatewayException("Khalti rejected the payment (HTTP {$response->status()}{$this->errorHint($response->json())}).");
        }

        $body = $this->decode($response, 'Khalti');
        $pidx = $body['pidx'] ?? null;
        $paymentUrl = $body['payment_url'] ?? null;

        if (! is_string($pidx) || $pidx === '' || ! is_string($paymentUrl) || ! $this->isKhaltiUrl($paymentUrl)) {
            throw new GatewayException('Khalti returned an unexpected initiation response.');
        }

        return Checkout::redirect($payment, $paymentUrl, $pidx);
    }

    public function verify(Payment $payment): Verification
    {
        if ($payment->gateway_token === null) {
            throw new GatewayException('Payment has no Khalti pidx to look up.');
        }

        $response = $this->lookup('Khalti', fn ($request) => $request
            ->withHeaders(['Authorization' => 'Key '.$this->secretKey])
            ->post($this->url('epayment/lookup/'), ['pidx' => $payment->gateway_token]));

        // Khalti answers expired and canceled payments with HTTP 400 and a status.
        if (! in_array($response->status(), [200, 400], true)) {
            throw new GatewayException("Khalti lookup failed (HTTP {$response->status()}).");
        }

        $body = $this->decode($response, 'Khalti');

        if (($body['pidx'] ?? null) !== $payment->gateway_token) {
            throw new GatewayException("Khalti lookup failed (HTTP {$response->status()}{$this->errorHint($body)}).");
        }

        $status = match ($body['status'] ?? null) {
            'Completed' => PaymentStatus::Completed,
            'Pending', 'Initiated' => PaymentStatus::Pending,
            'Expired' => PaymentStatus::Expired,
            'User canceled' => PaymentStatus::Canceled,
            'Refunded' => PaymentStatus::Refunded,
            'Partially Refunded' => PaymentStatus::PartiallyRefunded,
            default => throw new GatewayException('Khalti returned an unknown payment status.'),
        };

        $amount = $body['total_amount'] ?? null;
        $transactionId = $body['transaction_id'] ?? null;

        return new Verification(
            status: $status,
            amount: is_int($amount) && $amount >= 0 ? $amount : null,
            transactionId: is_string($transactionId) && $transactionId !== '' ? $transactionId : null,
            raw: $body,
        );
    }

    public function validateCallback(Payment $payment, Request $request): void
    {
        $pidx = $request->query('pidx');
        $orderId = $request->query('purchase_order_id');

        if ($pidx !== null && $pidx !== $payment->gateway_token) {
            throw new InvalidCallbackException('Khalti callback pidx does not match the payment.');
        }

        if ($orderId !== null && $orderId !== $payment->uuid) {
            throw new InvalidCallbackException('Khalti callback belongs to a different payment.');
        }
    }

    private function authorized(): PendingRequest
    {
        return $this->client()->asJson()->withHeaders(['Authorization' => 'Key '.$this->secretKey]);
    }

    private function url(string $path): string
    {
        return self::BASE_URLS[$this->sandbox ? 'sandbox' : 'live'].$path;
    }

    private function isKhaltiUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return parse_url($url, PHP_URL_SCHEME) === 'https'
            && is_string($host)
            && ($host === 'khalti.com' || str_ends_with($host, '.khalti.com'));
    }

    /**
     * Names the fields Khalti complained about, without echoing values back.
     */
    private function errorHint(mixed $body): string
    {
        if (! is_array($body)) {
            return '';
        }

        $fields = array_diff(array_keys($body), ['error_key', 'status_code', 'detail', 'pidx', 'status']);
        $key = is_string($body['error_key'] ?? null) ? $body['error_key'] : null;

        $parts = array_filter([$key, $fields !== [] ? 'fields: '.implode(', ', $fields) : null]);

        return $parts === [] ? '' : '; '.implode('; ', $parts);
    }
}
