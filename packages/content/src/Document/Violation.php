<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Document;

/**
 * One validation failure: a stable code and the RFC 6901 JSON pointer of the
 * offending location. It never carries the submitted value.
 */
final readonly class Violation
{
    public function __construct(
        public DocumentViolationCode $code,
        public string $pointer,
    ) {}
}
