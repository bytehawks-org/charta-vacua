<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Locale;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\I18n\LocaleTag;

/**
 * Locale of a content item (ADR-024 section 4): a BCP 47 tag in canonical case.
 *
 * It is a separate type from the interface locale on purpose: the two sets are
 * configured separately. Whether a locale is allowed is a matter of the
 * {@see LocalePolicy}, not of this value.
 */
final readonly class ContentLocale implements \Stringable
{
    public string $value;

    private function __construct(public LocaleTag $tag)
    {
        $this->value = $tag->value;
    }

    /**
     * @throws ContentException with {@see ContentErrorCode::LocaleInvalid} when the tag is not supported
     */
    public static function fromString(string $tag): self
    {
        return self::tryFrom($tag) ?? throw new ContentException(ContentErrorCode::LocaleInvalid, 'The content locale is not a supported BCP 47 tag.');
    }

    public static function tryFrom(string $tag): ?self
    {
        $parsed = LocaleTag::tryFrom($tag);

        return $parsed === null ? null : new self($parsed);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
