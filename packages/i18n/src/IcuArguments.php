<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * Extracts argument names from an ICU MessageFormat pattern.
 *
 * `\MessageFormatter` does not expose the names, and ADR-021 section 3 needs
 * them to compare a translation with its `en` source. This scanner is
 * iterative with an explicit stack and a nesting limit of {@see MAX_DEPTH}.
 *
 * Supported: simple arguments `{name}`; typed arguments `{n, number}`,
 * `{d, date, short}` (types number, date, time, spellout, ordinal, duration);
 * `plural`, `selectordinal` and `select`, including the selector argument and
 * arguments inside sub-messages. `#` in plural is not an argument. Not
 * supported: `choice` (rejected as malformed).
 *
 * Quoting follows ICU ApostropheMode DOUBLE_OPTIONAL: `''` is a literal
 * apostrophe; a single apostrophe starts quoted text only before `{` or `}`,
 * and before `#` or `|` inside a plural or selectordinal sub-message. Quoted
 * text ends at the next single apostrophe or at the end of the pattern.
 * A `}` at the top level is literal text, as in ICU.
 *
 * Numbered arguments (`{0}`) are returned as names; the validator rejects them.
 * Syntax that the scanner accepts is not proof that ICU accepts it: the
 * parser also compiles each pattern with `\MessageFormatter`.
 */
final class IcuArguments
{
    public const int MAX_DEPTH = 16;

    private const string NAME_PATTERN = '/\G[\p{L}\p{N}_]+/u';
    private const array SIMPLE_TYPES = ['number', 'date', 'time', 'spellout', 'ordinal', 'duration'];

    /**
     * @return list<string> sorted, unique argument names
     *
     * @throws MalformedIcuPattern when the pattern is malformed, not valid UTF-8 or nested deeper than the limit
     */
    public static function names(string $pattern): array
    {
        if (!mb_check_encoding($pattern, 'UTF-8')) {
            throw new MalformedIcuPattern('invalid UTF-8', 0);
        }

        /** @var array<string, true> $seen */
        $seen = [];
        $length = strlen($pattern);
        // Frame kinds: 'm' message body, 's' selector list of a plural or select argument.
        // $plural tells whether a frame belongs to plural or selectordinal.
        /** @var list<string> $kinds */
        $kinds = ['m'];
        /** @var list<bool> $plural */
        $plural = [false];
        $i = 0;

        while ($i < $length) {
            $top = count($kinds) - 1;
            if ($kinds[$top] === 's') {
                $i = self::skipSpace($pattern, $i);
                if ($i >= $length) {
                    throw new MalformedIcuPattern('unclosed argument', $i);
                }
                if ($pattern[$i] === '}') {
                    array_pop($kinds);
                    array_pop($plural);
                    ++$i;
                    continue;
                }
                $start = $i;
                while ($i < $length && !in_array($pattern[$i], [' ', "\t", "\r", "\n", '{', '}'], true)) {
                    ++$i;
                }
                if ($i === $start) {
                    throw new MalformedIcuPattern('missing selector', $i);
                }
                $selector = substr($pattern, $start, $i - $start);
                $i = self::skipSpace($pattern, $i);
                if ($plural[$top] && preg_match('/\Aoffset:\d+\z/D', $selector) === 1) {
                    continue;
                }
                if ($i >= $length || $pattern[$i] !== '{') {
                    throw new MalformedIcuPattern('selector without message', $i);
                }
                ++$i;
                if (count($kinds) >= self::MAX_DEPTH * 2) {
                    throw new MalformedIcuPattern('nesting too deep', $i);
                }
                $kinds[] = 'm';
                $plural[] = $plural[$top];
                continue;
            }

            $c = $pattern[$i];
            if ($c === "'") {
                $i = self::skipQuote($pattern, $i, $plural[$top]);
            } elseif ($c === '}') {
                if (count($kinds) > 1) {
                    array_pop($kinds);
                    array_pop($plural);
                }
                ++$i;
            } elseif ($c === '{') {
                $i = self::argument($pattern, $i + 1, $seen, $kinds, $plural);
            } else {
                ++$i;
            }
        }
        if (count($kinds) !== 1) {
            throw new MalformedIcuPattern('unclosed argument', $length);
        }

        $names = array_map('strval', array_keys($seen));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * Parses an argument after its `{`. Pushes a selector frame for plural,
     * selectordinal and select. Returns the offset after the consumed text.
     *
     * @param array<string, true> $seen
     * @param list<string> $kinds
     * @param list<bool> $plural
     */
    private static function argument(string $pattern, int $i, array &$seen, array &$kinds, array &$plural): int
    {
        $length = strlen($pattern);
        $i = self::skipSpace($pattern, $i);
        if (preg_match(self::NAME_PATTERN, $pattern, $m, 0, $i) !== 1) {
            throw new MalformedIcuPattern('invalid argument name', $i);
        }
        $seen[$m[0]] = true;
        $i = self::skipSpace($pattern, $i + strlen($m[0]));
        if ($i >= $length) {
            throw new MalformedIcuPattern('unclosed argument', $i);
        }
        if ($pattern[$i] === '}') {
            return $i + 1;
        }
        if ($pattern[$i] !== ',') {
            throw new MalformedIcuPattern('unexpected character in argument', $i);
        }
        $i = self::skipSpace($pattern, $i + 1);
        if (preg_match('/\G[a-z]+/', $pattern, $t, 0, $i) !== 1) {
            throw new MalformedIcuPattern('missing argument type', $i);
        }
        $type = $t[0];
        $i = self::skipSpace($pattern, $i + strlen($type));
        if ($i >= $length) {
            throw new MalformedIcuPattern('unclosed argument', $i);
        }

        if (in_array($type, self::SIMPLE_TYPES, true)) {
            if ($pattern[$i] === '}') {
                return $i + 1;
            }
            if ($pattern[$i] !== ',') {
                throw new MalformedIcuPattern('unexpected character in argument', $i);
            }

            return self::skipStyle($pattern, $i + 1);
        }
        if ($type === 'plural' || $type === 'selectordinal' || $type === 'select') {
            if ($pattern[$i] !== ',') {
                throw new MalformedIcuPattern('missing selector list', $i);
            }
            $kinds[] = 's';
            $plural[] = $type !== 'select';

            return $i + 1;
        }

        throw new MalformedIcuPattern('unsupported argument type', $i);
    }

    /**
     * Skips a style text up to and including the closing `}`.
     */
    private static function skipStyle(string $pattern, int $i): int
    {
        $length = strlen($pattern);
        while ($i < $length) {
            $c = $pattern[$i];
            if ($c === "'") {
                $i = self::skipQuote($pattern, $i, false);
            } elseif ($c === '}') {
                return $i + 1;
            } elseif ($c === '{') {
                throw new MalformedIcuPattern('unexpected brace in argument style', $i);
            } else {
                ++$i;
            }
        }

        throw new MalformedIcuPattern('unclosed argument', $length);
    }

    /**
     * Handles an apostrophe at offset $i. Returns the offset after the
     * apostrophe, the doubled apostrophe or the whole quoted run.
     */
    private static function skipQuote(string $pattern, int $i, bool $inPlural): int
    {
        $length = strlen($pattern);
        $next = $pattern[$i + 1] ?? '';
        if ($next === "'") {
            return $i + 2;
        }
        if ($next === '{' || $next === '}' || ($inPlural && ($next === '#' || $next === '|'))) {
            $i += 2;
            while ($i < $length) {
                if ($pattern[$i] === "'") {
                    if (($pattern[$i + 1] ?? '') === "'") {
                        $i += 2;
                        continue;
                    }

                    return $i + 1;
                }
                ++$i;
            }

            return $length;
        }

        return $i + 1;
    }

    private static function skipSpace(string $pattern, int $i): int
    {
        $length = strlen($pattern);
        while ($i < $length && in_array($pattern[$i], [' ', "\t", "\r", "\n"], true)) {
            ++$i;
        }

        return $i;
    }
}
