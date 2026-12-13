<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Locale;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;

/**
 * The content locales of an installation and their explicit fallback chains
 * (ADR-024 section 4).
 *
 * Invariants, checked at construction: at least one locale, no duplicate, the
 * default is one of them, every fallback rule is between configured locales,
 * and a chain has no duplicate and does not contain its own source. A chain is
 * explicit and not transitive: `it-CH => [it, en]` never walks the chain of `it`.
 */
final readonly class LocalePolicy
{
    /** @var list<ContentLocale> */
    public array $locales;

    /** @var array<string, list<ContentLocale>> source locale tag => fallback chain */
    public array $fallback;

    /**
     * @param list<ContentLocale> $locales
     * @param array<string, list<ContentLocale>> $fallback source locale tag => ordered fallback locales
     *
     * @throws \InvalidArgumentException when an invariant does not hold (a configuration check runs before, see ContentSettings)
     */
    public function __construct(
        array $locales,
        public ContentLocale $default,
        array $fallback = [],
    ) {
        $known = [];
        foreach ($locales as $locale) {
            if (isset($known[$locale->value])) {
                throw new \InvalidArgumentException('Duplicate content locale.');
            }
            $known[$locale->value] = true;
        }
        if ($locales === [] || !isset($known[$default->value])) {
            throw new \InvalidArgumentException('The default content locale must be one of the content locales.');
        }
        foreach ($fallback as $source => $chain) {
            if (!isset($known[$source]) || $chain === []) {
                throw new \InvalidArgumentException('A fallback rule needs a configured source locale and a target.');
            }
            $seen = [];
            foreach ($chain as $target) {
                if (!isset($known[$target->value]) || $target->value === $source || isset($seen[$target->value])) {
                    throw new \InvalidArgumentException('A fallback target must be another configured locale, once.');
                }
                $seen[$target->value] = true;
            }
        }
        $this->locales = $locales;
        $this->fallback = $fallback;
    }

    public function isAllowed(ContentLocale $locale): bool
    {
        return array_any($this->locales, static fn(ContentLocale $known): bool => $known->equals($locale));
    }

    /**
     * @throws ContentException with {@see ContentErrorCode::LocaleNotAllowed}
     */
    public function assertAllowed(ContentLocale $locale): void
    {
        if (!$this->isAllowed($locale)) {
            throw new ContentException(ContentErrorCode::LocaleNotAllowed, 'The locale is not a configured content locale.', ['locale' => $locale->value]);
        }
    }

    /**
     * The locale first, then its fallback locales in order.
     *
     * @return list<ContentLocale>
     *
     * @throws ContentException with {@see ContentErrorCode::LocaleNotAllowed}
     */
    public function chain(ContentLocale $locale): array
    {
        $this->assertAllowed($locale);

        return [$locale, ...($this->fallback[$locale->value] ?? [])];
    }
}
