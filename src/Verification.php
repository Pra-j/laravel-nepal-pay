<?php

namespace NepalPay;

/**
 * What the gateway's server says about a payment. Only ever built from a
 * server-to-server response, never from data the customer's browser sent.
 */
final class Verification
{
    /**
     * @param  int|null  $amount  Amount the gateway reports, in paisa.
     * @param  array<string, mixed>  $raw  The gateway response, stored for auditing.
     */
    public function __construct(
        public readonly PaymentStatus $status,
        public readonly ?int $amount,
        public readonly ?string $transactionId,
        public readonly array $raw,
    ) {}
}
