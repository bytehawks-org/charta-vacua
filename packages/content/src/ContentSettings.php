<?php

declare(strict_types=1);

namespace ChartaVacua\Content;

use ChartaVacua\Content\Domain\Locale\ContentLocale;
use ChartaVacua\Content\Domain\Locale\LocalePolicy;
use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Configuration\Configuration;
use ChartaVacua\Kernel\Configuration\ConfigViolation;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Kernel\Configuration\KernelConfigSchema;

/**
 * Validated content settings (ADR-024 section 4): the keys `content.locales`,
 * `content.default_locale` and `content.fallback`.
 *
 * `content.fallback` is an object from a source locale to its ordered chain
 * of fallback locales, for example `{"it-CH": ["it", "en"]}`. In the
 * environment it is a JSON object. Keys and chain items are configured
 * content locales, a chain has no repeat and never holds its own source.
 * Two keys that differ only in case count as one source (a repeat).
 */
final readonly class ContentSettings
{
    public function __construct(public LocalePolicy $policy) {}

    /**
     * @throws InvalidConfiguration with codes and key names only, never values
     */
    public static function fromConfiguration(Configuration $config): self
    {
        $violations = [];

        /** @var array<string, ContentLocale> $locales */
        $locales = [];
        foreach ($config->stringList(KernelConfigSchema::CONTENT_LOCALES) as $raw) {
            $locale = ContentLocale::tryFrom($raw);
            if ($locale === null || isset($locales[$locale->value])) {
                $violations[KernelConfigSchema::CONTENT_LOCALES] = self::invalid($config, KernelConfigSchema::CONTENT_LOCALES);
                continue;
            }
            $locales[$locale->value] = $locale;
        }
        if ($locales === [] && !isset($violations[KernelConfigSchema::CONTENT_LOCALES])) {
            $violations[KernelConfigSchema::CONTENT_LOCALES] = self::invalid($config, KernelConfigSchema::CONTENT_LOCALES);
        }

        $default = ContentLocale::tryFrom($config->string(KernelConfigSchema::CONTENT_DEFAULT_LOCALE));
        if ($default === null || !isset($locales[$default->value])) {
            $violations[KernelConfigSchema::CONTENT_DEFAULT_LOCALE] = self::invalid($config, KernelConfigSchema::CONTENT_DEFAULT_LOCALE);
        }

        $fallback = [];
        foreach ($config->stringListMap(KernelConfigSchema::CONTENT_FALLBACK) as $source => $targets) {
            $chain = self::parseChain($source, $targets, $locales);
            if ($chain === null || isset($fallback[$chain[0]])) {
                $violations[KernelConfigSchema::CONTENT_FALLBACK] = self::invalid($config, KernelConfigSchema::CONTENT_FALLBACK);
                continue;
            }
            $fallback[$chain[0]] = $chain[1];
        }

        if ($violations !== [] || $default === null) {
            throw new InvalidConfiguration(array_values($violations));
        }

        return new self(new LocalePolicy(array_values($locales), $default, $fallback));
    }

    /**
     * @param list<string> $targets
     * @param array<string, ContentLocale> $locales the configured locales by tag
     *
     * @return array{string, list<ContentLocale>}|null source tag and chain, or null when the entry is not valid
     */
    private static function parseChain(string $rawSource, array $targets, array $locales): ?array
    {
        $source = ContentLocale::tryFrom($rawSource);
        if ($source === null || !isset($locales[$source->value])) {
            return null;
        }
        $chain = [];
        foreach ($targets as $raw) {
            $target = ContentLocale::tryFrom($raw);
            if ($target === null || !isset($locales[$target->value]) || $target->equals($source) || isset($chain[$target->value])) {
                return null;
            }
            $chain[$target->value] = $target;
        }

        return [$source->value, array_values($chain)];
    }

    private static function invalid(Configuration $config, string $key): ConfigViolation
    {
        return new ConfigViolation(ConfigErrorCode::NotAllowed, $key, $config->source($key));
    }
}
