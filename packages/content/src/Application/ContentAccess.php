<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Content\ContentItem;
use ChartaVacua\Content\Domain\Content\ReadScope;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Authz\Authorizer;
use ChartaVacua\Identity\Authz\DecisionReason;
use ChartaVacua\Identity\Authz\ResourceRef;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * The authorization rules of the content use cases (ADR-026 section 3, ADR-027 sections 3 and 4), on top of the identity
 * {@see Authorizer}. Every use case calls it first, in the application layer, before any change.
 *
 * Rules:
 *  - Read scope ({@see self::scopeFor()}): `content.draft.read` sees every item; `content.draft.read_own` the own items; `content.item.read` the
 *    published items. The listing applies the scope in SQL.
 *  - Writes need the permission on the item ({@see self::authorizeOn()}); the authorizer applies the `_own` variant when the
 *    item belongs to the principal (owner = author of the first revision, `Revision::authorId`).
 *  - An item the principal cannot read does not exist for it: {@see HiddenItem}, answered as 404. An item it can read but may not change gives 403.
 *  - The delete rule: `content.item.delete_own` never reaches an item that was ever published ({@see ContentItem::wasPublished()}).
 *  - Every denial is audited in `cv_content_audit` in its own transaction ({@see self::guard()}).
 *
 * The operator principal (CLI) holds every active permission, so it passes every rule and sees every item.
 */
final readonly class ContentAccess
{
    public const string ITEM_READ = 'content.item.read';
    public const string DRAFT_READ = 'content.draft.read';
    public const string DRAFT_READ_OWN = 'content.draft.read_own';
    public const string ITEM_CREATE = 'content.item.create';
    public const string ITEM_UPDATE = 'content.item.update';
    public const string ITEM_DELETE = 'content.item.delete';
    public const string ITEM_PUBLISH = 'content.item.publish';

    public function __construct(
        private Authorizer $authorizer,
        private ContentAudit $audit,
    ) {}

    /**
     * The id stored as actor, author or publisher: the user id, or null for the operator. The nil UUID of the operator
     * principal is a placeholder and is never stored.
     */
    public static function userUuid(Principal $actor): ?Uuid
    {
        return $actor->isOperator() ? null : $actor->userId->uuid;
    }

    /**
     * What the principal may read. Ownership of a single item is not known here, so an `_own` permission is detected by
     * its denial reason: {@see DecisionReason::NotOwner} means "held, but the resource names no owner".
     */
    public function scopeFor(Principal $principal): ReadScope
    {
        if ($this->authorizer->decide($principal, self::DRAFT_READ)->allowed) {
            return ReadScope::drafts();
        }
        $own = $this->authorizer->decide($principal, self::DRAFT_READ_OWN)->reason === DecisionReason::NotOwner;
        $published = $this->authorizer->decide($principal, self::ITEM_READ)->allowed;
        $user = $principal->userId->uuid;

        return match (true) {
            $own && $published => ReadScope::publishedAndOwn($user),
            $own => ReadScope::ownOnly($user),
            $published => ReadScope::published(),
            default => ReadScope::none(),
        };
    }

    /**
     * Cheap pre-check of the API before it reads a body or a precondition header: the principal holds the permission or its
     * `_own` variant for SOME item. It does not look at an item. A denial is audited and rethrown.
     *
     * @throws AccessDenied
     */
    public function requireHeld(Principal $principal, string $permission, ?Uuid $itemId = null): void
    {
        $this->guard($principal, $itemId, function () use ($principal, $permission): void {
            $decision = $this->authorizer->decide($principal, $permission);
            // Without a resource, an `_own` permission that is held answers "not owner".
            if (!$decision->allowed && $decision->reason !== DecisionReason::NotOwner) {
                throw new AccessDenied($permission, $decision->reason);
            }
        });
    }

    /**
     * Authorizes a permission on the item. The item must be visible first: an invisible item is {@see HiddenItem}.
     *
     * @throws HiddenItem the principal cannot read the item
     * @throws AccessDenied the principal can read the item but lacks the permission
     */
    public function authorizeOn(Principal $principal, string $permission, ContentItem $item): void
    {
        $this->requireVisible($principal, $item, $permission);
        $resource = self::resource($item);
        $this->authorizer->authorize($principal, $permission, $resource);
        if ($permission === self::ITEM_DELETE && $item->wasPublished() && !$this->authorizer->decide($principal, self::ITEM_DELETE)->allowed) {
            // Granted through `delete_own` only: not valid for an item that was ever published (ADR-027 section 3).
            throw new AccessDenied($permission, DecisionReason::NotGranted);
        }
    }

    /**
     * @throws HiddenItem the principal may read neither the draft nor the published revision
     */
    public function requireVisible(Principal $principal, ContentItem $item, string $permission): void
    {
        if (!$this->scopeFor($principal)->sees($item)) {
            throw new HiddenItem(new AccessDenied($permission, DecisionReason::NotGranted));
        }
    }

    /**
     * @throws HiddenItem the principal may not read the draft state of the item
     */
    public function requireDraftRead(Principal $principal, ContentItem $item, string $permission = self::DRAFT_READ): void
    {
        if (!$this->scopeFor($principal)->seesDraft($item)) {
            throw new HiddenItem(new AccessDenied($permission, DecisionReason::NotGranted));
        }
    }

    /**
     * Runs the work of a use case. A {@see HiddenItem} becomes `content.item.not_found`, an {@see AccessDenied} stays;
     * both are audited as denials in their own transaction, AFTER the work (and its transaction) ended.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     *
     * @throws ContentException `content.item.not_found` for a hidden item
     * @throws AccessDenied
     */
    public function guard(Principal $principal, ?Uuid $itemId, \Closure $work): mixed
    {
        try {
            return $work();
        } catch (HiddenItem $hidden) {
            $this->audit->denied($principal, $hidden->denial, $itemId, true);

            throw new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.', previous: $hidden);
        } catch (AccessDenied $denied) {
            $this->audit->denied($principal, $denied, $itemId);

            throw $denied;
        }
    }

    private static function resource(ContentItem $item): ResourceRef
    {
        return new ResourceRef('content', $item->id->toString(), $item->ownerId === null ? null : UserId::fromUuid($item->ownerId));
    }

    /**
     * @throws AccessDenied
     */
    public function authorize(Principal $principal, string $permission): void
    {
        $this->authorizer->authorize($principal, $permission);
    }
}
