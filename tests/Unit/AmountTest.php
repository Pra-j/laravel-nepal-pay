<?php

use NepalPay\Support\Amount;

it('formats paisa as the rupee string eSewa signs', function (int $paisa, string $expected) {
    expect(Amount::toRupees($paisa))->toBe($expected);
})->with([
    [100, '1'],
    [11000, '110'],
    [11050, '110.50'],
    [11005, '110.05'],
    [5, '0.05'],
    [123456789, '1234567.89'],
]);

it('parses gateway amounts into paisa without floats', function (mixed $value, ?int $expected) {
    expect(Amount::parseRupees($value))->toBe($expected);
})->with([
    ['100', 10000],
    ['100.0', 10000],
    ['100.5', 10050],
    ['100.50', 10050],
    ['1,000.0', 100000],
    [100.0, 10000],
    [0.1 + 0.2, 30],
    [110, 11000],
    ['', null],
    ['abc', null],
    ['1.234', null],
    ['-5', null],
    ['1e3', null],
    [-1.0, null],
    [INF, null],
    [110.505, null],
    [110.499, null],
    [null, null],
]);
