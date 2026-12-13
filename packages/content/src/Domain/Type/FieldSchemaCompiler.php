<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Type;

/**
 * Compiles a field definition to a JSON Schema (draft 2020-12) that
 * `opis/json-schema` validates (ADR-024 section 3).
 *
 * The result is a decoded schema (`stdClass`), ready for the validator.
 */
final class FieldSchemaCompiler
{
    /** RFC 3339 date-time with the `Z` designator. The calendar day is checked by {@see FieldValidator}. */
    public const string DATETIME_PATTERN = '^[0-9]{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])T([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](\.[0-9]{1,9})?Z$';

    /** Canonical lowercase UUID text (8-4-4-4-12). */
    public const string UUID_PATTERN = '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$';

    public function compile(FieldDefinition $field): \stdClass
    {
        $schema = ['$schema' => 'https://json-schema.org/draft/2020-12/schema'];
        $schema += match ($field->type) {
            FieldType::Text => ['type' => 'string', 'maxLength' => $field->maxLength ?? FieldDefinition::MAX_TEXT_LENGTH],
            FieldType::Integer => ['type' => 'integer', 'minimum' => -FieldDefinition::INTEGER_LIMIT, 'maximum' => FieldDefinition::INTEGER_LIMIT],
            FieldType::Boolean => ['type' => 'boolean'],
            FieldType::Datetime => ['type' => 'string', 'pattern' => self::DATETIME_PATTERN],
            FieldType::Reference => ['type' => 'string', 'pattern' => self::UUID_PATTERN],
        };

        $object = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), false, 8, JSON_THROW_ON_ERROR);
        \assert($object instanceof \stdClass);

        return $object;
    }
}
