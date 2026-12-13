<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * One validation problem: a field name and a stable code. It never holds the
 * submitted value (ADR-022 section 3).
 *
 * The field is a plain name, a dotted path or an RFC 6901 JSON pointer (for
 * example `/fields/summary`). The code is an {@see ErrorCode} or, for a
 * field-level code that has no enum case (a validation rule of a module), a
 * lowercase dotted string such as `field.max_length`.
 */
final readonly class FieldError
{
    private const string FIELD = '/\A[A-Za-z0-9_.\[\]\/~-]{1,512}\z/D';
    private const string CODE = '/\A[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)+\z/D';

    /**
     * @throws \InvalidArgumentException when the field name is not a plain identifier, path or pointer, or a string code is malformed
     */
    public function __construct(
        public string $field,
        public ErrorCode|string $code,
    ) {
        if (preg_match(self::FIELD, $field) !== 1) {
            throw new \InvalidArgumentException('Invalid field name.');
        }
        if (is_string($code) && preg_match(self::CODE, $code) !== 1) {
            throw new \InvalidArgumentException('Invalid field error code.');
        }
    }

    /** The stable code as text. */
    public function codeValue(): string
    {
        return $this->code instanceof ErrorCode ? (string) $this->code->value : $this->code;
    }
}
