<?php

declare(strict_types=1);

namespace ChartaVacua\Cli;

use ChartaVacua\I18n\LocaleTag;

/**
 * Chooses the output locale from the environment (ADR-022 section 5).
 *
 * Order: `CHARTA_LOCALE`, then `LC_ALL`, `LC_MESSAGES`, `LANG`. The first
 * non-empty value that is a valid {@see LocaleTag} wins after normalization
 * (`it_IT.UTF-8` becomes `it-IT`). Invalid values (`C`, `POSIX`) are skipped.
 * The library never reads the process environment: the caller passes it.
 */
final class LocaleResolver
{
    private const array VARIABLES = ['CHARTA_LOCALE', 'LC_ALL', 'LC_MESSAGES', 'LANG'];

    /**
     * @param array<string, string> $env
     */
    public static function resolve(array $env, LocaleTag $default): LocaleTag
    {
        foreach (self::VARIABLES as $variable) {
            $raw = $env[$variable] ?? '';
            if ($raw === '') {
                continue;
            }
            $normalized = str_replace('_', '-', (string) preg_replace('/[.@].*\z/s', '', $raw));
            $tag = LocaleTag::tryFrom($normalized);
            if ($tag !== null) {
                return $tag;
            }
        }

        return $default;
    }

    private function __construct() {}
}
