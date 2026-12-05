<?php

namespace NepalPay;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use NepalPay\Models\Payment;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where to send the customer to pay. Khalti uses a plain redirect, eSewa
 * needs a POSTed form. Return it from a controller and it does the right
 * thing, or read url() / fields() to build your own response (Inertia,
 * SPA, mobile app).
 */
final class Checkout implements Responsable
{
    /**
     * @param  array<string, string>  $fields
     */
    private function __construct(
        public readonly Payment $payment,
        private readonly string $url,
        private readonly string $method,
        private readonly array $fields,
        public readonly ?string $gatewayToken = null,
    ) {}

    public static function redirect(Payment $payment, string $url, ?string $gatewayToken = null): self
    {
        return new self($payment, $url, 'GET', [], $gatewayToken);
    }

    /**
     * @param  array<string, string>  $fields
     */
    public static function form(Payment $payment, string $action, array $fields): self
    {
        return new self($payment, $action, 'POST', $fields);
    }

    public function url(): string
    {
        return $this->url;
    }

    public function method(): string
    {
        return $this->method;
    }

    /**
     * @return array<string, string>
     */
    public function fields(): array
    {
        return $this->fields;
    }

    public function isRedirect(): bool
    {
        return $this->method === 'GET';
    }

    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        if ($this->isRedirect()) {
            return redirect()->away($this->url);
        }

        return response()
            ->view('nepal-pay::redirect-form', [
                'action' => $this->url,
                'fields' => $this->fields,
                'gatewayName' => $this->payment->gateway === 'esewa' ? 'eSewa' : ucfirst($this->payment->gateway),
                'nonce' => Vite::cspNonce(),
            ])
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
