<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Content;

use ChartaVacua\Database\Uuid;

/**
 * Metadata of a revision without its fields and document (the revision list
 * of ADR-024 section 6 returns metadata only).
 */
final readonly class RevisionSummary
{
    public function __construct(
        public Uuid $id,
        public Uuid $itemId,
        public int $number,
        public string $title,
        public string $documentHash,
        public \DateTimeImmutable $createdAt,
        public ?Uuid $authorId,
    ) {}
}
