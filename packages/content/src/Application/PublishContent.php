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
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Authz\DecisionReason;

/**
 * Publishes a revision of an item (ADR-027 section 2, `POST /contents/{id}/publish`).
 *
 * The principal needs `content.item.publish` and the right to read the draft of the item (a publisher sees what it
 * publishes). The caller passes the `lock_version` it read; a different version is `content.item.stale`. The revision is the
 * current one, or the one with the given number; a number that does not exist for this item is
 * `content.publish.invalid_revision`. The pointer change is ONE `UPDATE` of one row (revision, time, publisher, first
 * publication time, lock version) in the same transaction as the audit row `content.item.publish` with the revision
 * number, so readers see the old or the new published revision, never a mix. Revisions are not changed.
 *
 * Publishing again moves the pointer to another revision, or to the same one (the lock version still grows).
 */
final class PublishContent
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
        private readonly ContentAccess $access,
        private readonly ContentAudit $audit,
    ) {}

    /**
     * @param int|null $revisionNumber the revision to publish; null publishes the current revision
     *
     * @throws AccessDenied
     * @throws ContentException `content.item.not_found`, `content.item.stale`, `content.publish.invalid_revision`
     */
    public function execute(Principal $actor, Uuid $id, int $expectedLockVersion, ?int $revisionNumber = null): ContentView
    {
        return $this->access->guard($actor, $id, fn(): ContentView => $this->transactions->run(function (Connection $connection) use ($actor, $id, $expectedLockVersion, $revisionNumber): ContentView {
            $repos = $this->repositories->create($connection);
            $item = $repos->items->find($id) ?? throw new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.');
            $this->access->authorizeOn($actor, ContentAccess::ITEM_PUBLISH, $item);
            // A publisher must be able to see the draft it publishes; this is a 403, the item itself is readable.
            if (!$this->access->scopeFor($actor)->seesDraft($item)) {
                throw new AccessDenied(ContentAccess::DRAFT_READ, DecisionReason::NotGranted);
            }
            if ($item->lockVersion !== $expectedLockVersion) {
                throw new ContentException(ContentErrorCode::ItemStale, 'The content item has another lock version.');
            }

            $revision = $revisionNumber === null
                ? ($item->currentRevisionId === null ? null : $repos->revisions->find($item->currentRevisionId))
                : $repos->revisions->findByNumber($id, $revisionNumber);
            if ($revision === null || !$revision->itemId->equals($id)) {
                throw new ContentException(ContentErrorCode::PublishInvalidRevision, 'The revision does not exist for this item.');
            }

            $published = $repos->items->publish($id, $revision->id, ContentAccess::userUuid($actor), $expectedLockVersion)
                ?? throw new ContentException(ContentErrorCode::ItemStale, 'The content item has another lock version.');
            $this->audit->record($connection, $actor, 'content.item.publish', $id->toString(), ['revision' => $revision->number]);

            $current = $published->currentRevisionId === null ? null : $repos->revisions->find($published->currentRevisionId);
            if ($current === null) {
                throw new \LogicException('The current revision of the item is missing.');
            }

            return new ContentView($published, $current, RevisionKind::Current);
        }));
    }
}
