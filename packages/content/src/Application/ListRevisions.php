<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Content\RevisionSummary;
use ChartaVacua\Content\Domain\Pagination\Page;
use ChartaVacua\Content\Domain\Pagination\PageRequest;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;

/**
 * Lists the revision metadata of an item (`GET /contents/{id}/revisions`),
 * oldest first. The cursor holds the last revision number: the number is the
 * true order of revisions and, unlike the ID, cannot be misordered by two
 * writers in the same millisecond.
 *
 * Revisions are drafts: the principal needs `content.draft.read`, or `content.draft.read_own` on an own item
 * (ADR-027 section 4); anyone else gets `content.item.not_found`.
 */
final class ListRevisions
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
        private readonly ContentAccess $access,
    ) {}

    /**
     * @return Page<RevisionSummary>
     *
     * @throws ContentException `content.item.not_found`, `content.pagination.invalid_cursor`
     * @throws DatabaseException
     */
    public function execute(Principal $actor, Uuid $itemId, PageRequest $page): Page
    {
        $after = null;
        if ($page->key !== null) {
            if (preg_match('/\A[1-9][0-9]{0,8}\z/D', $page->key) !== 1) {
                throw new ContentException(ContentErrorCode::PaginationInvalidCursor, 'The page cursor is not valid.');
            }
            $after = (int) $page->key;
        }

        /** @var list<RevisionSummary> $rows */
        $rows = $this->access->guard($actor, $itemId, fn(): array => $this->transactions->run(function (Connection $connection) use ($actor, $itemId, $after, $page): array {
            $repos = $this->repositories->create($connection);
            $item = $repos->items->find($itemId) ?? throw new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.');
            $this->access->requireDraftRead($actor, $item);

            return $repos->revisions->list($itemId, $after, $page->limit);
        }));
        $items = array_slice($rows, 0, $page->limit);
        $last = $items === [] ? null : $items[array_key_last($items)];

        return new Page($items, count($rows) > $page->limit && $last !== null ? PageRequest::encode((string) $last->number) : null);
    }
}
