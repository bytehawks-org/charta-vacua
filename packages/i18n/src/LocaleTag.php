<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * BCP 47 language tag in canonical case: `en`, `pt-BR`, `zh-Hant-TW`, `es-419`.
 *
 * M0 accepts only `language[-script][-region]`: language of 2 or 3 letters,
 * script of 4 letters, region of 2 letters or 3 digits. Variants, extensions,
 * private use and grandfathered tags are rejected. The input case is
 * normalized (language lower, script title, region upper) and the result must
 * also be accepted by `\Locale::parseLocale()` (ext-intl) with the same parts.
 */
final readonly class LocaleTag implements \Stringable
{
    private const string PATTERN = '/\A([A-Za-z]{2,3})(?:-([A-Za-z]{4}))?(?:-([A-Za-z]{2}|[0-9]{3}))?\z/D';

    /** Canonical tag. */
    public string $value;
    public string $language;
    public ?string $script;
    public ?string $region;

    /**
     * @throws \InvalidArgumentException when the tag is not supported
     */
    private function __construct(string $tag)
    {
        $parts = self::split($tag);
        if ($parts === null) {
            throw new \InvalidArgumentException('Invalid locale tag.');
        }
        [$this->language, $this->script, $this->region] = $parts;
        $this->value = implode('-', array_filter([$this->language, $this->script, $this->region], static fn(?string $p): bool => $p !== null));
    }

    /**
     * @throws \InvalidArgumentException when the tag is not supported
     */
    public static function fromString(string $tag): self
    {
        return new self($tag);
    }

    /**
     * Returns the tag or null when the string is not a supported tag.
     */
    public static function tryFrom(string $tag): ?self
    {
        return self::split($tag) === null ? null : new self($tag);
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * Tags obtained by dropping trailing subtags, most specific first.
     * `zh-Hant-TW` gives `zh-Hant` and `zh`; `en` gives an empty list.
     *
     * @return list<LocaleTag>
     */
    public function truncations(): array
    {
        $result = [];
        if ($this->script !== null && $this->region !== null) {
            $result[] = new self($this->language . '-' . $this->script);
        }
        if ($this->script !== null || $this->region !== null) {
            $result[] = new self($this->language);
        }

        return $result;
    }

    /**
     * @return array{string, string|null, string|null}|null language, script, region
     */
    private static function split(string $tag): ?array
    {
        if (strlen($tag) > 16 || preg_match(self::PATTERN, $tag, $m) !== 1) {
            return null;
        }
        $language = strtolower($m[1]);
        $script = isset($m[2]) && $m[2] !== '' ? ucfirst(strtolower($m[2])) : null;
        $region = isset($m[3]) ? strtoupper($m[3]) : null;

        // Cross-check with ICU: it must see the same parts.
        $icu = \Locale::parseLocale(implode('-', array_filter([$language, $script, $region], static fn(?string $p): bool => $p !== null)));
        if (($icu['language'] ?? null) !== $language || ($icu['script'] ?? null) !== $script || ($icu['region'] ?? null) !== $region) {
            return null;
        }

        return [$language, $script, $region];
    }
}
