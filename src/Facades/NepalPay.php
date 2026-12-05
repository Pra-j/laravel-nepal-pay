<?php

namespace NepalPay\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \NepalPay\Checkout checkout(string $gateway, int $amount, string $description, ?\Illuminate\Database\Eloquent\Model $payable = null, ?string $successUrl = null, ?string $failureUrl = null, array<string, mixed> $meta = [])
 * @method static \NepalPay\Models\Payment verify(\NepalPay\Models\Payment $payment)
 * @method static string redirectUrl(\NepalPay\Models\Payment $payment)
 * @method static \NepalPay\Contracts\Gateway gateway(string $name, ?bool $sandbox = null)
 * @method static bool isSandbox()
 *
 * @see \NepalPay\NepalPay
 */
final class NepalPay extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \NepalPay\NepalPay::class;
    }
}
