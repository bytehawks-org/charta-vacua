<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * One validation problem: a field name and a stable code. It never holds the
 * submitted value (ADR-022 section 3).
 */
final readonly class FieldError
{
    private const string FIELD = '/\A[A-Za-z0-9_.\[\]-]{1,128}\z/D';

    /**
     * @throws \InvalidArgumentException when the field name is not a plain identifier or path
     */
    public function __construct(
        public string $field,
        public ErrorCode $code,
    ) {
        if (preg_match(self::FIELD, $field) !== 1) {
            throw new \InvalidArgumentException('Invalid field name.');
        }
    }
}
