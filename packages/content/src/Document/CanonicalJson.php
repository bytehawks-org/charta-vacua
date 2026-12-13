<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Document;

/**
 * JSON Canonicalization Scheme (RFC 8785) for the value space of content
 * documents: null, booleans, integers, strings, lists, maps and `\stdClass`.
 *
 * - Object members are sorted by the UTF-16 code units of the keys.
 * - Strings use the minimal escaping of ECMAScript `JSON.stringify`.
 * - Integers print as decimal. Only integers within +/-(2^53 - 1) are
 *   allowed, because larger ones are not exact IEEE 754 doubles. Floats are
 *   rejected in M1 (ECMAScript number formatting is not implemented).
 * - An empty PHP array is ambiguous (`[]` or `{}`) and prints as `[]`. Pass an
 *   empty `\stdClass` to print `{}`. `DocumentHasher` does this for `attrs`.
 */
final class CanonicalJson
{
    public const int MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    private const int MAX_DEPTH = 512;

    /**
     * @throws \InvalidArgumentException when the value is outside the supported value space
     *         (float, out-of-range integer, invalid UTF-8, object other than stdClass, excessive depth)
     */
    public static function encode(mixed $value): string
    {
        return self::write($value, 0);
    }

    /**
     * SHA-256 of the canonical form, lowercase hexadecimal.
     *
     * @throws \InvalidArgumentException as for encode()
     */
    public static function hash(mixed $value): string
    {
        return hash('sha256', self::encode($value));
    }

    private static function write(mixed $value, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \InvalidArgumentException('Value is nested too deeply.');
        }
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            if (abs($value) > self::MAX_SAFE_INTEGER) {
                throw new \InvalidArgumentException('Integer is outside the exact IEEE 754 range.');
            }

            return (string) $value;
        }
        if (is_string($value)) {
            return self::string($value);
        }
        if ($value instanceof \stdClass) {
            /** @var array<string, mixed> $members */
            $members = get_object_vars($value);

            return self::object($members, $depth);
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $items = [];
                foreach ($value as $item) {
                    $items[] = self::write($item, $depth + 1);
                }

                return '[' . implode(',', $items) . ']';
            }

            return self::object($value, $depth);
        }

        throw new \InvalidArgumentException('Unsupported value type for canonical JSON.');
    }

    /**
     * @param array<array-key, mixed> $members
     */
    private static function object(array $members, int $depth): string
    {
        $entries = [];
        foreach ($members as $key => $member) {
            $key = (string) $key;
            // Big-endian UTF-16 bytes compare like UTF-16 code units.
            $entries[] = [$key, mb_convert_encoding($key, 'UTF-16BE', 'UTF-8'), $member];
        }
        usort($entries, static fn(array $a, array $b): int => strcmp($a[1], $b[1]));

        $parts = [];
        foreach ($entries as [$key, , $member]) {
            $parts[] = self::string($key) . ':' . self::write($member, $depth + 1);
        }

        return '{' . implode(',', $parts) . '}';
    }

    private static function string(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new \InvalidArgumentException('String is not valid UTF-8.');
        }
        $out = preg_replace_callback(
            '/["\\\\\x00-\x1F]/',
            static fn(array $m): string => match ($m[0]) {
                '"' => '\\"',
                '\\' => '\\\\',
                "\x08" => '\\b',
                "\x09" => '\\t',
                "\x0A" => '\\n',
                "\x0C" => '\\f',
                "\x0D" => '\\r',
                default => sprintf('\\u%04x', ord($m[0])),
            },
            $value,
        );

        return '"' . ($out ?? '') . '"';
    }
}
