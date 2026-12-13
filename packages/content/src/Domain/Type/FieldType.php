<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Type;

/**
 * Field types of M1 (ADR-024 section 3). The string value is the `type` of a
 * field definition in a content type file.
 */
enum FieldType: string
{
    case Text = 'text';
    case Integer = 'integer';
    case Boolean = 'boolean';
    /** RFC 3339 date-time in UTC, with the `Z` designator. */
    case Datetime = 'datetime';
    /** UUID of another content item. There is no foreign key (ADR-024 section 3). */
    case Reference = 'reference';
}
