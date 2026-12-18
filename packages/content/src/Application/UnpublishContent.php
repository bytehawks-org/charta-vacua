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
 * Unpublishes an item (ADR-027 section 2, `POST /contents/{id}/unpublish`): clears the published pointer, the time and the
 * publisher in ONE `UPDATE` with the `lock_version` increment and the audit row `content.item.unpublish` (details: the
 * revision number that was published). The item becomes a draft again; its first publication time stays, so
 * `delete_own` does not reopen. Same permission rules as {@see PublishContent}. An item that is not published is
 * `content.publish.not_published`.
 */
final class UnpublishContent
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
        private readonly ContentAccess $access,
        private readonly ContentAudit $audit,
    ) {}

    /**
     * @throws AccessDenied
     * @throws ContentException `content.item.not_found`, `content.item.stale`, `content.publish.not_published`
     */
    public function execute(Principal $actor, Uuid $id, int $expectedLockVersion): ContentView
    {
        return $this->access->guard($actor, $id, fn(): ContentView => $this->transactions->run(function (Connection $connection) use ($actor, $id, $expectedLockVersion): ContentView {
            $repos = $this->repositories->create($connection);
            $item = $repos->items->find($id) ?? throw new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.');
            $this->access->authorizeOn($actor, ContentAccess::ITEM_PUBLISH, $item);
            if (!$this->access->scopeFor($actor)->seesDraft($item)) {
                throw new AccessDenied(ContentAccess::DRAFT_READ, DecisionReason::NotGranted);
            }
            if ($item->lockVersion !== $expectedLockVersion) {
                throw new ContentException(ContentErrorCode::ItemStale, 'The content item has another lock version.');
            }
            if ($item->publishedRevisionId === null) {
                throw new ContentException(ContentErrorCode::PublishNotPublished, 'The content item is not published.');
            }
            $was = $repos->revisions->find($item->publishedRevisionId);

            $draft = $repos->items->unpublish($id, $expectedLockVersion)
                ?? throw new ContentException(ContentErrorCode::ItemStale, 'The content item has another lock version.');
            $this->audit->record($connection, $actor, 'content.item.unpublish', $id->toString(), ['revision' => $was?->number]);

            $current = $draft->currentRevisionId === null ? null : $repos->revisions->find($draft->currentRevisionId);
            if ($current === null) {
                throw new \LogicException('The current revision of the item is missing.');
            }

            return new ContentView($draft, $current, RevisionKind::Current);
        }));
    }
}
