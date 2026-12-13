<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Domain\Type;

use ChartaVacua\Content\Domain\Type\ContentTypeDefinition;
use ChartaVacua\Content\Domain\Type\FieldDefinition;
use ChartaVacua\Content\Domain\Type\FieldSchemaCompiler;
use ChartaVacua\Content\Domain\Type\FieldType;
use ChartaVacua\Content\Domain\Type\FieldValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(FieldValidator::class)]
#[CoversClass(FieldSchemaCompiler::class)]
#[CoversClass(FieldDefinition::class)]
final class FieldValidatorTest extends TestCase
{
    private static function validator(): FieldValidator
    {
        $label = 'content.field.label.x';
        $type = new ContentTypeDefinition('core/test', 'charta/content', 1, 'content.type.label.test', [
            'title_hint' => new FieldDefinition('title_hint', FieldType::Text, true, $label, 10),
            'note' => new FieldDefinition('note', FieldType::Text, false, $label),
            'count' => new FieldDefinition('count', FieldType::Integer, false, $label),
            'flag' => new FieldDefinition('flag', FieldType::Boolean, false, $label),
            'at' => new FieldDefinition('at', FieldType::Datetime, false, $label),
            'related' => new FieldDefinition('related', FieldType::Reference, false, $label),
        ], ['core/paragraph']);

        return new FieldValidator($type);
    }

    /**
     * @param array<array-key, mixed> $fields
     *
     * @return list<string> "<code> <pointer>" entries
     */
    private static function violations(array $fields): array
    {
        return array_map(
            static fn($v): string => $v->code->value . ' ' . $v->pointer,
            self::validator()->validate($fields),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function valid(): iterable
    {
        yield 'only the required field' => [['title_hint' => 'x']];
        yield 'empty text is a value' => [['title_hint' => '']];
        yield 'text at the limit (characters)' => [['title_hint' => str_repeat('è', 10)]];
        yield 'integer' => [['title_hint' => 'x', 'count' => -5]];
        yield 'integer limit' => [['title_hint' => 'x', 'count' => 9007199254740991]];
        yield 'boolean false' => [['title_hint' => 'x', 'flag' => false]];
        yield 'datetime' => [['title_hint' => 'x', 'at' => '2026-12-13T10:20:30Z']];
        yield 'datetime with fraction' => [['title_hint' => 'x', 'at' => '2026-12-13T10:20:30.123456Z']];
        yield 'leap day' => [['title_hint' => 'x', 'at' => '2028-02-29T00:00:00Z']];
        yield 'reference' => [['title_hint' => 'x', 'related' => '0193b6d2-7c1e-7a4b-9f1e-2d3c4b5a6f70']];
        yield 'default text limit' => [['title_hint' => 'x', 'note' => str_repeat('a', 65535)]];
        yield 'all fields' => [['title_hint' => 'x', 'note' => 'n', 'count' => 1, 'flag' => true, 'at' => '2026-01-01T00:00:00Z', 'related' => '0193b6d2-7c1e-7a4b-9f1e-2d3c4b5a6f70']];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[Test]
    #[DataProvider('valid')]
    public function acceptsValidFields(array $fields): void
    {
        self::assertSame([], self::violations($fields));
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, list<string>}>
     */
    public static function invalid(): iterable
    {
        yield 'required missing' => [[], ['field.required /title_hint']];
        yield 'unknown field' => [['title_hint' => 'x', 'extra' => 1], ['field.unknown /extra']];
        yield 'unknown field name with a slash' => [['title_hint' => 'x', 'a/b' => 1], ['field.unknown /a~1b']];
        yield 'text too long' => [['title_hint' => str_repeat('a', 11)], ['field.max_length /title_hint']];
        yield 'text too long in characters not bytes' => [['title_hint' => str_repeat('è', 11)], ['field.max_length /title_hint']];
        yield 'default text limit exceeded' => [['title_hint' => 'x', 'note' => str_repeat('a', 65536)], ['field.max_length /note']];
        yield 'text invalid utf-8' => [['title_hint' => "a\xFF"], ['field.format /title_hint']];
        yield 'text gets an integer' => [['title_hint' => 5], ['field.type /title_hint']];
        yield 'text gets null' => [['title_hint' => null], ['field.type /title_hint']];
        yield 'text gets an array' => [['title_hint' => ['a']], ['field.type /title_hint']];
        yield 'text gets an object-like array' => [['title_hint' => ['a' => 1]], ['field.type /title_hint']];
        yield 'integer gets a string' => [['title_hint' => 'x', 'count' => '5'], ['field.type /count']];
        yield 'integer gets a float' => [['title_hint' => 'x', 'count' => 1.5], ['field.type /count']];
        yield 'integer gets an integral float' => [['title_hint' => 'x', 'count' => 1.0], ['field.type /count']];
        yield 'integer above the safe range' => [['title_hint' => 'x', 'count' => 9007199254740992], ['field.out_of_range /count']];
        yield 'integer below the safe range' => [['title_hint' => 'x', 'count' => -9007199254740992], ['field.out_of_range /count']];
        yield 'boolean gets a string' => [['title_hint' => 'x', 'flag' => 'true'], ['field.type /flag']];
        yield 'boolean gets an integer' => [['title_hint' => 'x', 'flag' => 1], ['field.type /flag']];
        yield 'datetime without Z' => [['title_hint' => 'x', 'at' => '2026-12-13T10:20:30+01:00'], ['field.format /at']];
        yield 'datetime date only' => [['title_hint' => 'x', 'at' => '2026-12-13'], ['field.format /at']];
        yield 'datetime lowercase' => [['title_hint' => 'x', 'at' => '2026-12-13t10:20:30z'], ['field.format /at']];
        yield 'datetime month 13' => [['title_hint' => 'x', 'at' => '2026-13-01T00:00:00Z'], ['field.format /at']];
        yield 'datetime 30 February' => [['title_hint' => 'x', 'at' => '2026-02-30T00:00:00Z'], ['field.format /at']];
        yield 'datetime 29 February in a common year' => [['title_hint' => 'x', 'at' => '2027-02-29T00:00:00Z'], ['field.format /at']];
        yield 'datetime hour 24' => [['title_hint' => 'x', 'at' => '2026-12-13T24:00:00Z'], ['field.format /at']];
        yield 'datetime trailing new line' => [['title_hint' => 'x', 'at' => "2026-12-13T10:20:30Z\n"], ['field.format /at']];
        yield 'datetime gets an integer' => [['title_hint' => 'x', 'at' => 1760000000], ['field.type /at']];
        yield 'reference not a uuid' => [['title_hint' => 'x', 'related' => 'abc'], ['field.format /related']];
        yield 'reference uppercase' => [['title_hint' => 'x', 'related' => '0193B6D2-7C1E-7A4B-9F1E-2D3C4B5A6F70'], ['field.format /related']];
        yield 'reference with braces' => [['title_hint' => 'x', 'related' => '{0193b6d2-7c1e-7a4b-9f1e-2d3c4b5a6f70}'], ['field.format /related']];
        yield 'reference trailing new line' => [['title_hint' => 'x', 'related' => "0193b6d2-7c1e-7a4b-9f1e-2d3c4b5a6f70\n"], ['field.format /related']];
        yield 'reference gets an integer' => [['title_hint' => 'x', 'related' => 5], ['field.type /related']];
        yield 'several violations are all reported, sorted by pointer' => [
            ['count' => 'x', 'zzz' => 1, 'flag' => 3],
            ['field.type /count', 'field.type /flag', 'field.required /title_hint', 'field.unknown /zzz'],
        ];
    }

    /**
     * @param array<array-key, mixed> $fields
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('invalid')]
    public function rejectsInvalidFields(array $fields, array $expected): void
    {
        self::assertSame($expected, self::violations($fields));
    }

    #[Test]
    public function aViolationNeverHoldsTheSubmittedValue(): void
    {
        $violations = self::validator()->validate(['title_hint' => 'secret-value-777-too-long', 'extra-secret-value-888' => 1]);

        self::assertNotSame([], $violations);
        self::assertStringNotContainsString('secret-value-777', serialize($violations));
    }

    #[Test]
    public function aTypeWithoutFieldsAcceptsAnEmptyObjectOnly(): void
    {
        $validator = new FieldValidator(new ContentTypeDefinition('core/empty', 'charta/content', 1, 'content.type.label.x', [], ['core/paragraph']));

        self::assertSame([], $validator->validate([]));
        self::assertCount(1, $validator->validate(['a' => 1]));
    }

    #[Test]
    public function compilesEachTypeToAJsonSchema(): void
    {
        $compiler = new FieldSchemaCompiler();
        $make = static fn(FieldType $t, ?int $max = null): \stdClass => $compiler->compile(new FieldDefinition('f', $t, false, 'content.field.label.x', $max));

        self::assertSame(['string', 20], [$make(FieldType::Text, 20)->type, $make(FieldType::Text, 20)->maxLength]);
        self::assertSame('integer', $make(FieldType::Integer)->type);
        self::assertSame('boolean', $make(FieldType::Boolean)->type);
        self::assertSame(FieldSchemaCompiler::DATETIME_PATTERN, $make(FieldType::Datetime)->pattern);
        self::assertSame(FieldSchemaCompiler::UUID_PATTERN, $make(FieldType::Reference)->pattern);
        self::assertSame('https://json-schema.org/draft/2020-12/schema', $make(FieldType::Boolean)->{'$schema'});
    }

    #[Test]
    public function aFieldDefinitionRejectsAMisplacedMaxLength(): void
    {
        foreach ([[FieldType::Integer, 5], [FieldType::Text, 0], [FieldType::Text, 65536]] as [$type, $max]) {
            try {
                new FieldDefinition('f', $type, false, 'content.field.label.x', $max);
                self::fail('Expected InvalidArgumentException.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
