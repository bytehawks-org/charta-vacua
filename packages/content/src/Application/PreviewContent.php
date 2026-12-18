<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Content\RevisionKind;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;

/**
 * Reads the draft of an item for rendering (ADR-027 section 5, `GET /contents/{id}/preview`): the current revision, or
 * the revision with the given number, with its document. The principal needs `content.draft.read`, or
 * `content.draft.read_own` on an own item; anyone else gets `content.item.not_found` (TM-13: no unauthenticated or
 * unauthorized preview of drafts). The HTTP layer adds `Cache-Control: private, no-store`.
 */
final class PreviewContent
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
        private readonly ContentAccess $access,
    ) {}

    /**
     * @param int|null $revisionNumber null previews the current revision
     *
     * @throws ContentException `content.item.not_found`, `content.revision.not_found`
     */
    public function execute(Principal $actor, Uuid $id, ?int $revisionNumber = null): ContentView
    {
        return $this->access->guard($actor, $id, fn(): ContentView => $this->transactions->run(function (Connection $connection) use ($actor, $id, $revisionNumber): ContentView {
            $repos = $this->repositories->create($connection);
            $item = $repos->items->find($id) ?? throw new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.');
            $this->access->requireDraftRead($actor, $item);

            $revision = $revisionNumber === null
                ? ($item->currentRevisionId === null ? null : $repos->revisions->find($item->currentRevisionId))
                : $repos->revisions->findByNumber($id, $revisionNumber);
            if ($revision === null) {
                throw new ContentException(ContentErrorCode::RevisionNotFound, 'The revision does not exist.');
            }
            $kind = match (true) {
                $item->currentRevisionId !== null && $revision->id->equals($item->currentRevisionId) => RevisionKind::Current,
                $item->publishedRevisionId !== null && $revision->id->equals($item->publishedRevisionId) => RevisionKind::Published,
                default => RevisionKind::Historic,
            };

            return new ContentView($item, $revision, $kind);
        }));
    }
}
