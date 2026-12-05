<?php

namespace NepalPay\Events;

use NepalPay\Models\Payment;
use NepalPay\PaymentStatus;

/**
 * Dispatched for every status change, after it is committed.
 */
final class PaymentStatusChanged
{
    public function __construct(
        public readonly Payment $payment,
        public readonly PaymentStatus $from,
    ) {}
}
