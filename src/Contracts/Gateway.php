<?php

namespace NepalPay\Contracts;

use Illuminate\Http\Request;
use NepalPay\Checkout;
use NepalPay\Exceptions\AmountMismatchException;
use NepalPay\Exceptions\GatewayException;
use NepalPay\Exceptions\InvalidCallbackException;
use NepalPay\Models\Payment;
use NepalPay\Verification;

interface Gateway
{
    /**
     * Smallest amount the gateway accepts, in paisa.
     */
    public function minimumAmount(): int;

    /**
     * Start a payment and tell the customer where to go to pay.
     *
     * @throws GatewayException
     */
    public function initiate(Payment $payment, string $returnUrl, string $cancelUrl): Checkout;

    /**
     * Ask the gateway's server for the payment's real status, using only
     * values stored on our side.
     *
     * @throws GatewayException
     */
    public function verify(Payment $payment): Verification;

    /**
     * Reject callbacks that are malformed or belong to another payment.
     * Passing this check changes nothing by itself; verify() decides.
     *
     * @throws AmountMismatchException When a genuine callback reports a different amount.
     * @throws InvalidCallbackException
     */
    public function validateCallback(Payment $payment, Request $request): void;
}
