<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Content\Revision;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;

/**
 * Reads one revision of an item by number (`GET /contents/{id}/revisions/{number}`). Revisions are drafts: the
 * principal needs `content.draft.read`, or `content.draft.read_own` on an own item (ADR-027 section 4). Anyone else
 * gets `content.item.not_found`.
 */
final class GetRevision
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
        private readonly ContentAccess $access,
    ) {}

    /**
     * @throws ContentException `content.item.not_found` or `content.revision.not_found`
     */
    public function execute(Principal $actor, Uuid $itemId, int $number): Revision
    {
        return $this->access->guard($actor, $itemId, fn(): Revision => $this->transactions->run(function (Connection $connection) use ($actor, $itemId, $number): Revision {
            $repos = $this->repositories->create($connection);
            $item = $repos->items->find($itemId) ?? throw new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.');
            $this->access->requireDraftRead($actor, $item);

            return $repos->revisions->findByNumber($itemId, $number)
                ?? throw new ContentException(ContentErrorCode::RevisionNotFound, 'The revision does not exist.');
        }));
    }
}
