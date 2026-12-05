<?php

namespace NepalPay;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
    case Canceled = 'canceled';
    case Expired = 'expired';
    case Refunded = 'refunded';
    case PartiallyRefunded = 'partially_refunded';

    /**
     * Statuses only ever move forward. A payment never returns to pending,
     * and once money has moved it can only be refunded. Failed, canceled
     * and expired payments can still complete, because the gateway is the
     * source of truth and may confirm a payment after we gave up on it.
     */
    public function canTransitionTo(self $to): bool
    {
        if ($to === $this || $to === self::Pending) {
            return false;
        }

        return match ($this) {
            self::Pending => true,
            self::Failed, self::Canceled, self::Expired => in_array($to, [self::Completed, self::Refunded, self::PartiallyRefunded], true),
            self::Completed => in_array($to, [self::Refunded, self::PartiallyRefunded], true),
            self::PartiallyRefunded => $to === self::Refunded,
            self::Refunded => false,
        };
    }

    public function isPaid(): bool
    {
        return $this === self::Completed;
    }

    public function isFinal(): bool
    {
        return $this === self::Refunded;
    }
}
