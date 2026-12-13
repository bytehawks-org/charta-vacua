<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Locale;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;

/**
 * Picks the locale to serve from the translations that exist (ADR-024 section 4).
 *
 * It applies only the configured chain of the requested locale. Public
 * delivery uses it from M4. The API never calls it: a missing translation is a
 * 404 `content.translation_missing`, never a silent fallback.
 */
final readonly class FallbackResolver
{
    public function __construct(private LocalePolicy $policy) {}

    /**
     * @param list<ContentLocale> $available the locales of the existing translations of one group
     *
     * @return ContentLocale|null the first locale of the chain that exists, or null when none does
     *
     * @throws ContentException with {@see ContentErrorCode::LocaleNotAllowed} when the requested locale is not configured
     */
    public function resolve(ContentLocale $requested, array $available): ?ContentLocale
    {
        foreach ($this->policy->chain($requested) as $candidate) {
            if (array_any($available, static fn(ContentLocale $locale): bool => $locale->equals($candidate))) {
                return $candidate;
            }
        }

        return null;
    }
}
