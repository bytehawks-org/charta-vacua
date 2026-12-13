<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Document;

/**
 * Outcome of a document validation: violations (errors) and unknown-type
 * notices (info). The document is valid when there are no violations.
 */
final readonly class ValidationResult
{
    /**
     * @param list<Violation> $violations
     * @param list<UnknownTypeNotice> $unknownTypes
     */
    public function __construct(
        public array $violations,
        public array $unknownTypes,
    ) {}

    public function isValid(): bool
    {
        return $this->violations === [];
    }
}
