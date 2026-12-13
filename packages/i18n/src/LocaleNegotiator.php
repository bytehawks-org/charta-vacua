<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * Picks a supported locale from an `Accept-Language` header (RFC 9110 12.5.4).
 *
 * The header is untrusted input. It is capped in size and in entry count; an
 * entry with an invalid tag or q-value is skipped. Entries are tried by
 * descending q-value (stable for equal values). Each tag goes through
 * `Locale::lookup()`, so `pt-BR` matches a supported `pt`. A wildcard or no
 * match gives the default locale. `q=0` means "not acceptable" and is skipped.
 */
final class LocaleNegotiator
{
    public const int MAX_HEADER_BYTES = 512;
    public const int MAX_ENTRIES = 32;

    private function __construct() {}

    /**
     * @param list<LocaleTag> $supported
     */
    public static function fromAcceptLanguage(string $header, array $supported, LocaleTag $default): LocaleTag
    {
        if ($header === '' || strlen($header) > self::MAX_HEADER_BYTES || $supported === []) {
            return $default;
        }

        $byValue = [];
        foreach ($supported as $tag) {
            $byValue[$tag->value] = $tag;
        }
        $list = array_keys($byValue);

        $entries = [];
        foreach (array_slice(explode(',', $header), 0, self::MAX_ENTRIES) as $position => $raw) {
            $entry = self::parseEntry($raw);
            if ($entry === null || $entry[1] <= 0.0) {
                continue;
            }
            $entries[] = [$entry[0], $entry[1], $position];
        }
        usort($entries, static fn(array $a, array $b): int => [$b[1], $a[2]] <=> [$a[1], $b[2]]);

        foreach ($entries as [$tag]) {
            if ($tag === '*') {
                return $default;
            }
            $match = \Locale::lookup($list, $tag, false, '');
            if (is_string($match) && isset($byValue[$match])) {
                return $byValue[$match];
            }
        }

        return $default;
    }

    /**
     * @return array{string, float}|null tag (or `*`) and q-value
     */
    private static function parseEntry(string $raw): ?array
    {
        $parts = explode(';', trim($raw));
        $tag = trim($parts[0]);
        if ($tag !== '*') {
            $parsed = LocaleTag::tryFrom($tag);
            if ($parsed === null) {
                return null;
            }
            $tag = $parsed->value;
        }
        $q = 1.0;
        if (count($parts) > 2) {
            return null;
        }
        if (count($parts) === 2) {
            if (preg_match('/\A\s*[qQ]=(0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?)\s*\z/D', $parts[1], $m) !== 1) {
                return null;
            }
            $q = (float) $m[1];
        }

        return [$tag, $q];
    }
}
