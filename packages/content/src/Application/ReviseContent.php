<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Type\ContentTypeRegistry;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\AccessDenied;

/**
 * Saves a new revision of an item (ADR-024 section 6, `POST /contents/{id}/revisions`).
 *
 * The principal needs `content.item.update` (or `content.item.update_own` on an own item); an item it cannot read is
 * `content.item.not_found`. The principal becomes the author of the revision (NULL for the operator) and the change is
 * audited as `content.item.revise` in the same transaction.
 *
 * The caller passes the `lock_version` it read. The item row is updated first
 * with a guard on that version, which locks the row: of two writers with the
 * same version, one succeeds and the other fails with `content.item.stale`. Only then
 * the revision number (highest plus one) is computed, so numbers have no gaps
 * and no two revisions share one. The current pointer moves and `lock_version`
 * grows by one. Earlier revisions are never touched.
 */
final class ReviseContent
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
        private readonly ContentTypeRegistry $types,
        private readonly ContentPayloadValidator $validator,
        private readonly ContentAccess $access,
        private readonly ContentAudit $audit,
    ) {}

    /**
     * @throws AccessDenied
     * @throws ContentException `content.item.not_found`, `content.item.stale`, `content.type.unknown` (the type of the item is no longer defined)
     */
    public function execute(Principal $actor, Uuid $id, int $expectedLockVersion, NewRevision $request): ContentView
    {
        return $this->access->guard($actor, $id, fn(): ContentView => $this->transactions->run(function (Connection $connection) use ($actor, $id, $expectedLockVersion, $request): ContentView {
            $repos = $this->repositories->create($connection);
            $current = $repos->items->find($id) ?? throw new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.');
            $this->access->authorizeOn($actor, ContentAccess::ITEM_UPDATE, $current);
            if ($current->lockVersion !== $expectedLockVersion) {
                throw new ContentException(ContentErrorCode::ItemStale, 'The content item has another lock version.');
            }
            $type = $this->types->get($current->type)
                ?? throw new ContentException(ContentErrorCode::TypeUnknown, 'The content type is not defined.', ['type' => $current->type]);
            $payload = $this->validator->validate($type, $request->fields, $request->document);

            $revisionId = Uuid::generate();
            $item = $repos->items->pointTo($id, $revisionId, $expectedLockVersion);
            if ($item === null) {
                // Another writer won between the read and the update, or deleted the item.
                throw self::lostRace($repos, $id);
            }
            $number = $repos->revisions->nextNumber($id);
            $revision = $repos->revisions->insert($revisionId, $id, $number, $request->title, $payload->fields, $payload->document, $payload->documentHash, ContentAccess::userUuid($actor));
            $this->audit->record($connection, $actor, 'content.item.revise', $id->toString(), ['revision' => $number]);

            return new ContentView($item, $revision);
        }));
    }

    private static function lostRace(ContentRepositories $repos, Uuid $id): ContentException
    {
        return $repos->items->find($id) === null
            ? new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.')
            : new ContentException(ContentErrorCode::ItemStale, 'The content item has another lock version.');
    }
}
