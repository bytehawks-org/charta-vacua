<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Type;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;

/**
 * Validates the `fields` object of a content item against its type
 * (ADR-024 section 3).
 *
 * Each field is compiled once to a JSON Schema ({@see FieldSchemaCompiler}) and
 * validated with `opis/json-schema`. Every field reports its own violation, so a
 * client sees all errors at once. Rules on top of the schema: an unknown field is
 * rejected, a missing required field is reported, `null` is not a value (an optional
 * field is left out), floats are not integers, text must be valid UTF-8 and a
 * datetime must be a real calendar day.
 *
 * Violations never carry the submitted value.
 */
final class FieldValidator
{
    /** @var array<string, \stdClass> compiled schema by field name */
    private array $schemas = [];

    private readonly Validator $validator;

    public function __construct(
        private readonly ContentTypeDefinition $type,
        private readonly FieldSchemaCompiler $compiler = new FieldSchemaCompiler(),
    ) {
        $this->validator = new Validator();
    }

    /**
     * @param array<array-key, mixed> $fields decoded `fields` object (an empty object decodes to an empty array)
     *
     * @return list<FieldViolation> empty when the fields are valid; sorted by pointer
     */
    public function validate(array $fields): array
    {
        $violations = [];
        foreach ($fields as $name => $value) {
            $name = (string) $name;
            $definition = $this->type->field($name);
            if ($definition === null) {
                $violations[] = new FieldViolation(FieldViolationCode::Unknown, self::pointer($name));
                continue;
            }
            $code = $this->check($definition, $value);
            if ($code !== null) {
                $violations[] = new FieldViolation($code, self::pointer($name));
            }
        }
        foreach ($this->type->fields as $name => $definition) {
            if ($definition->required && !array_key_exists($name, $fields)) {
                $violations[] = new FieldViolation(FieldViolationCode::Required, self::pointer($name));
            }
        }
        usort($violations, static fn(FieldViolation $a, FieldViolation $b): int => [$a->pointer, $a->code->value] <=> [$b->pointer, $b->code->value]);

        return $violations;
    }

    private function check(FieldDefinition $field, mixed $value): ?FieldViolationCode
    {
        // Only scalars are field values. A float is never an integer here, even 1.0.
        if (!is_string($value) && !is_int($value) && !is_bool($value)) {
            return FieldViolationCode::Type;
        }
        if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
            return FieldViolationCode::Format;
        }

        $schema = $this->schemas[$field->name] ??= $this->compiler->compile($field);
        $result = $this->validator->validate($value, $schema);
        if (!$result->isValid()) {
            return self::codeOf($result->error());
        }
        if ($field->type === FieldType::Datetime && is_string($value) && !self::isCalendarDay($value)) {
            return FieldViolationCode::Format;
        }

        return null;
    }

    private static function codeOf(?ValidationError $error): FieldViolationCode
    {
        $leaf = $error;
        while ($leaf !== null) {
            $first = $leaf->subErrors()[0] ?? null;
            if (!$first instanceof ValidationError) {
                break;
            }
            $leaf = $first;
        }

        return match ($leaf?->keyword()) {
            'maxLength' => FieldViolationCode::MaxLength,
            'pattern' => FieldViolationCode::Format,
            'minimum', 'maximum' => FieldViolationCode::OutOfRange,
            default => FieldViolationCode::Type,
        };
    }

    /** The pattern checks the shape; this checks that the day exists (no 30 February). */
    private static function isCalendarDay(string $value): bool
    {
        return checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }

    private static function pointer(string $name): string
    {
        return '/' . str_replace(['~', '/'], ['~0', '~1'], $name);
    }
}
