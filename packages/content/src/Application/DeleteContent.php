<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;

/**
 * Deletes an item with its revisions (ADR-024 section 2: in M1 deletion is
 * physical; retention follows the data policy later) and its translation group
 * when this was the last item. It needs the expected `lock_version`.
 */
final class DeleteContent
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
    ) {}

    /**
     * @throws ContentException `content.item.not_found` or `content.item.stale`
     * @throws DatabaseException
     */
    public function execute(Uuid $id, int $expectedLockVersion): void
    {
        $this->transactions->run(function (Connection $connection) use ($id, $expectedLockVersion): void {
            $items = $this->repositories->create($connection)->items;
            if ($items->delete($id, $expectedLockVersion)) {
                return;
            }
            throw $items->find($id) === null
                ? new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.')
                : new ContentException(ContentErrorCode::ItemStale, 'The content item has another lock version.');
        });
    }
}
