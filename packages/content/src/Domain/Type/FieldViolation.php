<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Type;

/**
 * One field validation failure: a stable code and the RFC 6901 JSON pointer of
 * the field, relative to the `fields` object (for example `/summary`). It never
 * carries the submitted value.
 */
final readonly class FieldViolation
{
    public function __construct(
        public FieldViolationCode $code,
        public string $pointer,
    ) {}
}
