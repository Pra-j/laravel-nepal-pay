<?php

use NepalPay\Support\FlatJson;

it('keeps numbers exactly as written', function () {
    expect(FlatJson::decode('{"total_amount":1000.0,"count":3,"x":-1.50}'))
        ->toBe(['total_amount' => '1000.0', 'count' => '3', 'x' => '-1.50']);
});

it('decodes strings, escapes and null', function () {
    expect(FlatJson::decode(' { "a" : "b\"c" , "u":"é", "n": null, "t": true } '))
        ->toBe(['a' => 'b"c', 'u' => 'é', 'n' => null, 't' => 'true']);
});

it('decodes an empty object', function () {
    expect(FlatJson::decode('{}'))->toBe([]);
});

it('rejects anything that is not a flat object', function (string $json) {
    FlatJson::decode($json);
})->with([
    '',
    '[]',
    '"x"',
    '{"a":{"b":1}}',
    '{"a":[1]}',
    '{"a":1',
    '{"a":1}garbage',
    '{"a":1}{"b":2}',
    '{"a":1,}',
    '{a:1}',
    '{"a":1,"a":2}',
    '{"a":01x}',
])->throws(JsonException::class);
