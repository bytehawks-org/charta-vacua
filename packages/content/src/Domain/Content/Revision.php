<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Content;

use ChartaVacua\Database\Uuid;

/**
 * One immutable revision of a content item (ADR-024 section 2).
 *
 * The document is stored normalized (ADR-006) and `documentHash` is the SHA-256
 * of its canonical form. A revision is never changed after it is saved.
 */
final readonly class Revision
{
    /**
     * @param int $number 1 for the first revision, then growing by one per item
     * @param array<array-key, mixed> $fields decoded `fields` object (empty array for `{}`)
     * @param array<array-key, mixed> $document decoded `charta.content` document
     */
    public function __construct(
        public Uuid $id,
        public Uuid $itemId,
        public int $number,
        public string $title,
        public array $fields,
        public array $document,
        public string $documentHash,
        public \DateTimeImmutable $createdAt,
        public ?Uuid $authorId,
    ) {}

    public function summary(): RevisionSummary
    {
        return new RevisionSummary($this->id, $this->itemId, $this->number, $this->title, $this->documentHash, $this->createdAt, $this->authorId);
    }
}
