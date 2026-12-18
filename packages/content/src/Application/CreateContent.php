<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Locale\ContentLocale;
use ChartaVacua\Content\Domain\Locale\LocalePolicy;
use ChartaVacua\Content\Domain\Slug\Slug;
use ChartaVacua\Content\Domain\Type\ContentTypeRegistry;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\AccessDenied;

/**
 * Creates a content item and its first revision (ADR-024 section 6,
 * `POST /contents`) in one transaction.
 *
 * Authorization comes first (`content.item.create`, ADR-027 section 3); then, before the transaction (no I/O): type known, locale allowed, slug
 * (explicit and valid, or derived from the title), fields and document. In the
 * transaction: a new translation group, or an existing one that must not hold
 * the locale yet; then the item and revision 1. A slug collision is an error,
 * never a suffix.
 *
 * The author of revision 1 is the principal (NULL for the operator); it becomes the owner of the item for the `_own`
 * permissions. Side effects: three rows at most (group, item, revision) and one audit row `content.item.create`, all or none.
 */
final class CreateContent
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
        private readonly ContentTypeRegistry $types,
        private readonly LocalePolicy $locales,
        private readonly ContentPayloadValidator $validator,
        private readonly ContentAccess $access,
        private readonly ContentAudit $audit,
    ) {}

    /**
     * @throws AccessDenied the principal lacks `content.item.create`
     * @throws ContentException `content.type.unknown`, `content.locale.invalid`, `content.locale.not_allowed`, `content.slug.*`,
     *         `content.slug.conflict`, `content.translation.exists`, `content.translation.group_unknown`
     * @throws ValidationFailedException the fields or the document are not valid
     * @throws DatabaseException
     */
    public function execute(Principal $actor, NewContent $request): ContentView
    {
        $this->access->guard($actor, null, fn() => $this->access->authorize($actor, ContentAccess::ITEM_CREATE));
        $type = $this->types->get($request->type)
            ?? throw new ContentException(ContentErrorCode::TypeUnknown, 'The content type is not defined.');
        $locale = ContentLocale::fromString($request->locale);
        $this->locales->assertAllowed($locale);
        $slug = $request->slug === null ? Slug::fromTitle($request->title) : Slug::fromString($request->slug);
        $payload = $this->validator->validate($type, $request->fields, $request->document);

        return $this->transactions->run(function (Connection $connection) use ($actor, $request, $type, $locale, $slug, $payload): ContentView {
            $repos = $this->repositories->create($connection);
            if ($request->translationGroupId === null) {
                $groupId = Uuid::generate();
                $repos->items->createGroup($groupId);
            } else {
                $groupId = $request->translationGroupId;
                if (!$repos->items->lockGroup($groupId)) {
                    throw new ContentException(ContentErrorCode::TranslationGroupUnknown, 'The translation group does not exist.');
                }
            }
            $revisionId = Uuid::generate();
            $item = $repos->items->insert(Uuid::generate(), $groupId, $type->id, $locale, $slug, $revisionId);
            $revision = $repos->revisions->insert($revisionId, $item->id, 1, $request->title, $payload->fields, $payload->document, $payload->documentHash, ContentAccess::userUuid($actor));
            $this->audit->record($connection, $actor, 'content.item.create', $item->id->toString(), ['type' => $type->id, 'locale' => $locale->value, 'revision' => 1]);

            // Read the item again: its owner (the author of revision 1) exists only now.
            return new ContentView($repos->items->find($item->id) ?? $item, $revision);
        });
    }
}
