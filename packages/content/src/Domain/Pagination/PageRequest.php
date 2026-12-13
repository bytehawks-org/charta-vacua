<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Pagination;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;

/**
 * Validated paging parameters (ADR-024 section 6): `limit` 1 to 100 (default
 * 20) and an opaque cursor.
 *
 * The cursor is the base64url text (no padding) of the last key of the previous
 * page: a UUID for items, a revision number for revisions. Clients must treat it
 * as opaque. A cursor is not a secret and carries no authorization.
 */
final readonly class PageRequest
{
    public const int DEFAULT_LIMIT = 20;
    public const int MAX_LIMIT = 100;

    /**
     * @param string|null $key decoded cursor, the last key of the previous page
     */
    private function __construct(
        public int $limit,
        public ?string $key,
    ) {}

    /**
     * @param string|null $cursor the opaque cursor as received
     *
     * @throws ContentException `content.pagination.invalid_limit` or `content.pagination.invalid_cursor`
     */
    public static function of(?int $limit, ?string $cursor): self
    {
        $limit ??= self::DEFAULT_LIMIT;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new ContentException(ContentErrorCode::PaginationInvalidLimit, 'The page limit is out of range.');
        }
        if ($cursor === null) {
            return new self($limit, null);
        }
        if ($cursor === '' || preg_match('/\A[A-Za-z0-9_-]{1,200}\z/D', $cursor) !== 1) {
            throw new ContentException(ContentErrorCode::PaginationInvalidCursor, 'The page cursor is not valid.');
        }
        $key = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($key === false || $key === '' || self::encode($key) !== $cursor) {
            throw new ContentException(ContentErrorCode::PaginationInvalidCursor, 'The page cursor is not valid.');
        }

        return new self($limit, $key);
    }

    /** Encodes a key as an opaque cursor. */
    public static function encode(string $key): string
    {
        return rtrim(strtr(base64_encode($key), '+/', '-_'), '=');
    }
}
