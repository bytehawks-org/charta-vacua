<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

/**
 * Fields and document that passed validation, with the normalized document
 * and its hash.
 */
final readonly class ValidatedPayload
{
    /**
     * @param array<array-key, mixed> $fields
     * @param array<array-key, mixed> $document normalized (NFC, mark order), unknown blocks untouched
     * @param string $documentHash SHA-256 of the canonical form of `$document`
     */
    public function __construct(
        public array $fields,
        public array $document,
        public string $documentHash,
    ) {}
}
