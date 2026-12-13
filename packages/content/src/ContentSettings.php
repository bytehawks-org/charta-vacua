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
 * A fallback rule is the string `<locale>=<fallback>[,<fallback>...]`, for
 * example `it-CH=it,en`. A locale appears as the source of one rule at most.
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
        foreach ($config->stringList(KernelConfigSchema::CONTENT_FALLBACK) as $rule) {
            $parsed = self::parseRule($rule, $locales);
            if ($parsed === null || isset($fallback[$parsed[0]])) {
                $violations[KernelConfigSchema::CONTENT_FALLBACK] = self::invalid($config, KernelConfigSchema::CONTENT_FALLBACK);
                continue;
            }
            $fallback[$parsed[0]] = $parsed[1];
        }

        if ($violations !== [] || $default === null) {
            throw new InvalidConfiguration(array_values($violations));
        }

        return new self(new LocalePolicy(array_values($locales), $default, $fallback));
    }

    /**
     * @param array<string, ContentLocale> $locales the configured locales by tag
     *
     * @return array{string, list<ContentLocale>}|null source tag and chain, or null when the rule is not valid
     */
    private static function parseRule(string $rule, array $locales): ?array
    {
        $parts = explode('=', $rule);
        if (count($parts) !== 2) {
            return null;
        }
        $source = ContentLocale::tryFrom($parts[0]);
        if ($source === null || !isset($locales[$source->value]) || $parts[1] === '') {
            return null;
        }
        $chain = [];
        foreach (explode(',', $parts[1]) as $raw) {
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
