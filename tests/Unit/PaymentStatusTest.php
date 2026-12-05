<?php

use NepalPay\PaymentStatus as S;

it('only moves statuses forward', function (S $from, S $to, bool $allowed) {
    expect($from->canTransitionTo($to))->toBe($allowed);
})->with([
    [S::Pending, S::Completed, true],
    [S::Pending, S::Canceled, true],
    [S::Pending, S::Expired, true],
    [S::Pending, S::Pending, false],
    [S::Completed, S::Pending, false],
    [S::Completed, S::Canceled, false],
    [S::Completed, S::Expired, false],
    [S::Completed, S::Failed, false],
    [S::Completed, S::Completed, false],
    [S::Completed, S::Refunded, true],
    [S::Completed, S::PartiallyRefunded, true],
    [S::PartiallyRefunded, S::Refunded, true],
    [S::PartiallyRefunded, S::Completed, false],
    [S::Refunded, S::Completed, false],
    [S::Refunded, S::PartiallyRefunded, false],
    // The gateway is the source of truth: a late confirmation still counts.
    [S::Expired, S::Completed, true],
    [S::Canceled, S::Completed, true],
    [S::Failed, S::Completed, true],
    [S::Expired, S::Canceled, false],
    [S::Canceled, S::Pending, false],
]);
