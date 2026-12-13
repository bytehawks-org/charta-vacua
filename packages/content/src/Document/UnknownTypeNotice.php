<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Document;

/**
 * Info record for a block or mark whose type is not registered.
 *
 * Such content is preserved verbatim (ADR-006). It is reported, but it is not a violation.
 */
final readonly class UnknownTypeNotice
{
    public function __construct(
        public string $kind,
        public string $type,
        public string $pointer,
    ) {}
}
