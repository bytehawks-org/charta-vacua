<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\AccessDenied;

/**
 * Deletes an item with its revisions (ADR-024 section 2: in M1 deletion is
 * physical; retention follows the data policy later) and its translation group
 * when this was the last item. It needs the expected `lock_version`.
 *
 * The principal needs `content.item.delete`, or `content.item.delete_own` on an own item that was never published
 * (ADR-027 section 3). An item it cannot read is `content.item.not_found`. The delete is audited as `content.item.delete`.
 */
final class DeleteContent
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
        private readonly ContentAccess $access,
        private readonly ContentAudit $audit,
    ) {}

    /**
     * @throws AccessDenied
     * @throws ContentException `content.item.not_found` or `content.item.stale`
     */
    public function execute(Principal $actor, Uuid $id, int $expectedLockVersion): void
    {
        $this->access->guard($actor, $id, function () use ($actor, $id, $expectedLockVersion): void {
            $this->transactions->run(function (Connection $connection) use ($actor, $id, $expectedLockVersion): void {
                $items = $this->repositories->create($connection)->items;
                $item = $items->find($id) ?? throw new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.');
                $this->access->authorizeOn($actor, ContentAccess::ITEM_DELETE, $item);
                if ($items->delete($id, $expectedLockVersion)) {
                    $this->audit->record($connection, $actor, 'content.item.delete', $id->toString(), ['type' => $item->type]);

                    return;
                }
                throw new ContentException(ContentErrorCode::ItemStale, 'The content item has another lock version.');
            });
        });
    }
}
