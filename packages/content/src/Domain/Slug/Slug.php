<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Slug;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;

/**
 * URL slug of a content item (ADR-024 section 4).
 *
 * Rules: NFC-normalized UTF-8; letters, combining marks and digits of any
 * script, lowercase where the script has case; groups separated by single
 * hyphens; no leading or trailing hyphen; at most 200 bytes. An explicit slug
 * must already follow the rules: it is rejected, never corrected. Only
 * {@see self::fromTitle()} transforms its input. A collision with another item
 * is an error of the caller, never a silent suffix.
 *
 * Uniqueness per (type, locale) is enforced by the database, not here.
 */
final readonly class Slug implements \Stringable
{
    public const int MAX_BYTES = 200;

    private const string PATTERN = '/\A[\p{L}\p{M}\p{N}]+(?:-[\p{L}\p{M}\p{N}]+)*\z/u';

    private function __construct(public string $value) {}

    /**
     * @throws ContentException with {@see ContentErrorCode::SlugEmpty}, {@see ContentErrorCode::SlugTooLong} or {@see ContentErrorCode::SlugInvalid}
     */
    public static function fromString(string $slug): self
    {
        if ($slug === '') {
            throw new ContentException(ContentErrorCode::SlugEmpty, 'The slug is empty.');
        }
        if (strlen($slug) > self::MAX_BYTES) {
            throw new ContentException(ContentErrorCode::SlugTooLong, 'The slug is longer than 200 bytes.');
        }
        if (!self::isValid($slug)) {
            throw new ContentException(ContentErrorCode::SlugInvalid, 'The slug does not follow the slug rules.');
        }

        return new self($slug);
    }

    public static function tryFrom(string $slug): ?self
    {
        return $slug !== '' && strlen($slug) <= self::MAX_BYTES && self::isValid($slug) ? new self($slug) : null;
    }

    /**
     * Derives a slug from a title: NFC, lowercase, every run of characters that
     * are not letters, marks or digits becomes one hyphen, then the result is
     * cut to 200 bytes at a character boundary.
     *
     * @throws ContentException with {@see ContentErrorCode::SlugEmpty} when the title has no letter or digit, or {@see ContentErrorCode::SlugInvalid} when it is not valid UTF-8
     */
    public static function fromTitle(string $title): self
    {
        if (!mb_check_encoding($title, 'UTF-8')) {
            throw new ContentException(ContentErrorCode::SlugInvalid, 'The title is not valid UTF-8.');
        }
        $text = self::nfc(mb_strtolower(self::nfc($title), 'UTF-8'));
        $text = preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '-', $text);
        $text = trim($text ?? '', '-');
        if (strlen($text) > self::MAX_BYTES) {
            $text = rtrim(mb_strcut($text, 0, self::MAX_BYTES, 'UTF-8'), '-');
        }
        if ($text === '') {
            throw new ContentException(ContentErrorCode::SlugEmpty, 'The title gives an empty slug.');
        }
        // Lowercasing can leave a character the pattern rejects (for example a lone mark after a cut): check the result.
        return self::fromString($text);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    private static function isValid(string $slug): bool
    {
        return mb_check_encoding($slug, 'UTF-8')
            && \Normalizer::isNormalized($slug, \Normalizer::FORM_C) === true
            && preg_match(self::PATTERN, $slug) === 1
            && preg_match('/[\p{Lu}\p{Lt}]/u', $slug) !== 1;
    }

    private static function nfc(string $text): string
    {
        $normalized = \Normalizer::normalize($text, \Normalizer::FORM_C);

        return is_string($normalized) ? $normalized : $text;
    }
}
