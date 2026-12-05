<?php

namespace NepalPay\Events;

use NepalPay\Models\Payment;

/**
 * The gateway reported a paid amount different from the one we asked for.
 * The payment's status is left unchanged. Investigate these by hand.
 */
final class PaymentAmountMismatch
{
    public function __construct(
        public readonly Payment $payment,
        public readonly ?int $reportedAmount,
    ) {}
}
