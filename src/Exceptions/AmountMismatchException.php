<?php

namespace NepalPay\Exceptions;

/**
 * A genuinely signed callback says the gateway charged a different amount.
 */
class AmountMismatchException extends InvalidCallbackException
{
    public function __construct(public readonly ?int $reportedAmount)
    {
        parent::__construct('The gateway reports a different amount than the payment.');
    }
}
