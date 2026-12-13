<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * Fallback chain of locales (ADR-021 section 4).
 *
 * Order: the requested tag, its truncations (`pt-BR` -> `pt`), the default
 * locale, its truncations, then `en`. Duplicates are removed; the first
 * occurrence keeps its place.
 */
final class LocaleChain
{
    private function __construct() {}

    /**
     * @return non-empty-list<LocaleTag>
     */
    public static function for(LocaleTag $requested, LocaleTag $default): array
    {
        $candidates = [$requested, ...$requested->truncations(), $default, ...$default->truncations(), LocaleTag::fromString('en')];
        $seen = [];
        $chain = [];
        foreach ($candidates as $tag) {
            if (isset($seen[$tag->value])) {
                continue;
            }
            $seen[$tag->value] = true;
            $chain[] = $tag;
        }

        return $chain;
    }
}
