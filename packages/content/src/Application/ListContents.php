<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Content\ContentItem;
use ChartaVacua\Content\Domain\Locale\ContentLocale;
use ChartaVacua\Content\Domain\Pagination\Page;
use ChartaVacua\Content\Domain\Pagination\PageRequest;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;

/**
 * Lists items ordered by ID (UUIDv7, so oldest first) with cursor pagination
 * and the filters `type`, `locale` and `translationGroup` (`GET /contents`).
 *
 * The principal sees the items its read scope allows (ADR-027 section 4); the repository applies the scope in SQL
 * before the page limit. A principal that may read nothing gets an empty page, not an error.
 *
 * The filter values are only bound parameters. A filter does not need a known
 * type or an allowed locale: it can find content of a type that was removed.
 */
final class ListContents
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
        private readonly ContentAccess $access,
    ) {}

    /**
     * @return Page<ListedItem>
     *
     * @throws ContentException `content.locale.invalid`, `content.pagination.invalid_cursor`
     * @throws DatabaseException
     */
    public function execute(Principal $actor, PageRequest $page, ?string $type = null, ?string $locale = null, ?Uuid $translationGroupId = null): Page
    {
        $localeFilter = $locale === null ? null : ContentLocale::fromString($locale);
        $after = null;
        if ($page->key !== null) {
            $after = Uuid::tryParse($page->key)
                ?? throw new ContentException(ContentErrorCode::PaginationInvalidCursor, 'The page cursor is not valid.');
        }
        $scope = $this->access->scopeFor($actor);
        if ($scope->isEmpty()) {
            return new Page([], null);
        }

        /** @var list<ContentItem> $rows */
        $rows = $this->transactions->run(fn(Connection $connection): array => $this->repositories->create($connection)->items->list($type, $localeFilter, $translationGroupId, $after, $page->limit, $scope));
        $items = array_slice($rows, 0, $page->limit);
        $last = $items === [] ? null : $items[array_key_last($items)];

        return new Page(
            array_map(static fn(ContentItem $item): ListedItem => new ListedItem($item, $scope->seesDraft($item)), $items),
            count($rows) > $page->limit && $last !== null ? PageRequest::encode($last->id->toString()) : null,
        );
    }
}
