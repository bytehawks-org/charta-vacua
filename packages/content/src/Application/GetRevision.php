<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Content\Revision;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;

/**
 * Reads one revision of an item by number (`GET /contents/{id}/revisions/{number}`).
 */
final class GetRevision
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
    ) {}

    /**
     * @throws ContentException `content.item.not_found` or `content.revision.not_found`
     * @throws DatabaseException
     */
    public function execute(Uuid $itemId, int $number): Revision
    {
        return $this->transactions->run(function (Connection $connection) use ($itemId, $number): Revision {
            $repos = $this->repositories->create($connection);
            if ($repos->items->find($itemId) === null) {
                throw new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.');
            }

            return $repos->revisions->findByNumber($itemId, $number)
                ?? throw new ContentException(ContentErrorCode::RevisionNotFound, 'The revision does not exist.');
        });
    }
}
