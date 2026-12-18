<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Content;

use ChartaVacua\Database\Uuid;

/**
 * Which items a principal may read (ADR-027 section 4). The repository turns a scope into a WHERE condition, so
 * a listing is filtered in SQL before it is paged; {@see self::sees()} is the same rule for one loaded item.
 *
 * - `drafts()`: every item, current revision (`content.draft.read`).
 * - `published()`: items with a published revision, published revision only (`content.item.read` alone).
 * - `publishedAndOwn($user)`: published items plus the own items of the user, own ones with the current revision
 *   (`content.item.read` with `content.draft.read_own`).
 * - `ownOnly($user)`: only the own items (`content.draft.read_own` without `content.item.read`).
 * - `none()`: nothing.
 */
final readonly class ReadScope
{
    private function __construct(
        public bool $allDrafts,
        public bool $published,
        public ?Uuid $ownerId,
    ) {}

    public static function drafts(): self
    {
        return new self(true, true, null);
    }

    public static function published(): self
    {
        return new self(false, true, null);
    }

    public static function publishedAndOwn(Uuid $user): self
    {
        return new self(false, true, $user);
    }

    public static function ownOnly(Uuid $user): self
    {
        return new self(false, false, $user);
    }

    public static function none(): self
    {
        return new self(false, false, null);
    }

    public function isEmpty(): bool
    {
        return !$this->allDrafts && !$this->published && $this->ownerId === null;
    }

    /** True when the principal may read the current revision (and so the state) of the item. */
    public function seesDraft(ContentItem $item): bool
    {
        return $this->allDrafts || ($this->ownerId !== null && $item->ownerId !== null && $item->ownerId->equals($this->ownerId));
    }

    /** True when the principal may read the item at all: its draft, or its published revision. */
    public function sees(ContentItem $item): bool
    {
        return $this->seesDraft($item) || ($this->published && $item->publishedRevisionId !== null);
    }
}
