<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Type;

/**
 * Stable codes of field validation failures. Like the document violation codes,
 * they are not error codes: a caller maps a list of violations to the `errors`
 * member of a 422 response, with code and JSON pointer only, never the value
 * (ADR-022). The string values are part of the public contract.
 */
enum FieldViolationCode: string
{
    case Unknown = 'field.unknown';
    case Required = 'field.required';
    case Type = 'field.type';
    case MaxLength = 'field.max_length';
    case Format = 'field.format';
    case OutOfRange = 'field.out_of_range';
}
