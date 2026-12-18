<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Content\RevisionKind;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\AccessDenied;

/**
 * Reads an item (`GET /contents/{id}`) with the revision its reader may see (ADR-027 section 4): the current revision
 * for a principal that can read the draft of the item, the published revision for one that can only read published
 * items. Anyone else gets `content.item.not_found`, as for a missing item. The two reads run in one transaction.
 * The API never falls back to another locale (ADR-024 section 4).
 */
final class GetContent
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
        private readonly ContentAccess $access,
    ) {}

    /**
     * @throws ContentException `content.item.not_found`
     * @throws AccessDenied never for a read: an unreadable item is not found
     * @throws DatabaseException
     */
    public function execute(Principal $actor, Uuid $id): ContentView
    {
        $scope = $this->access->scopeFor($actor);

        return $this->access->guard($actor, $id, fn(): ContentView => $this->transactions->run(function (Connection $connection) use ($id, $scope, $actor): ContentView {
            $repos = $this->repositories->create($connection);
            $item = $repos->items->find($id) ?? throw new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.');
            $this->access->requireVisible($actor, $item, ContentAccess::ITEM_READ);

            $draft = $scope->seesDraft($item);
            $revisionId = $draft ? $item->currentRevisionId : $item->publishedRevisionId;
            $revision = $revisionId === null ? null : $repos->revisions->find($revisionId);
            if ($revision === null) {
                // The application sets the pointer with the revision; a mismatch is a data fault, not a client error.
                throw new \LogicException('The revision of the item is missing.');
            }

            return new ContentView($item, $revision, $draft ? RevisionKind::Current : RevisionKind::Published);
        }));
    }
}
