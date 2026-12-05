<?php

namespace NepalPay\Events;

use NepalPay\Models\Payment;

/**
 * The gateway confirmed the payment and the amount matched. Dispatched
 * once per payment, after the status change is committed. Fulfil the
 * order here.
 */
final class PaymentCompleted
{
    public function __construct(public readonly Payment $payment) {}
}
