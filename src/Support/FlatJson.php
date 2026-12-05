<?php

namespace NepalPay\Support;

use JsonException;

/**
 * Decodes a flat JSON object while keeping numbers exactly as written.
 *
 * eSewa signs its callback using the literal text of each value, so an
 * amount sent as 1000.0 must be checked as "1000.0". json_decode() would
 * turn it into the float 1000 and the signature would never match.
 */
final class FlatJson
{
    private const PAIR = '/\G\s*"((?:[^"\\\\]|\\\\.)*)"\s*:\s*("(?:[^"\\\\]|\\\\.)*"|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null)\s*(,|\})/A';

    /**
     * @return array<string, string|null>
     *
     * @throws JsonException
     */
    public static function decode(string $json): array
    {
        $json = trim($json);

        if ($json === '' || $json[0] !== '{') {
            throw new JsonException('Expected a JSON object.');
        }

        if (preg_match('/^\{\s*\}$/', $json)) {
            return [];
        }

        $result = [];
        $offset = 1;
        $length = strlen($json);

        while ($offset < $length) {
            if (! preg_match(self::PAIR, $json, $m, 0, $offset)) {
                throw new JsonException('Expected a flat JSON object.');
            }

            $key = self::decodeString($m[1]);

            if (array_key_exists($key, $result)) {
                throw new JsonException('Duplicate key in JSON object.');
            }

            $raw = $m[2];
            $result[$key] = match (true) {
                $raw === 'null' => null,
                $raw[0] === '"' => self::decodeString(substr($raw, 1, -1)),
                default => $raw,
            };

            $offset += strlen($m[0]);

            if ($m[3] === '}') {
                if ($offset !== $length) {
                    throw new JsonException('Unexpected data after JSON object.');
                }

                return $result;
            }
        }

        throw new JsonException('Unterminated JSON object.');
    }

    private static function decodeString(string $inner): string
    {
        $decoded = json_decode('"'.$inner.'"', false, 1, JSON_THROW_ON_ERROR);

        if (! is_string($decoded)) {
            throw new JsonException('Invalid JSON string.');
        }

        return $decoded;
    }
}
