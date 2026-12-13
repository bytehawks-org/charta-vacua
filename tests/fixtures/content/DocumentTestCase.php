<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Document;

use ChartaVacua\Content\Document\DocumentViolationCode;
use ChartaVacua\Content\Document\ValidationResult;
use PHPUnit\Framework\TestCase;

/**
 * Shared builders for document tests.
 */
abstract class DocumentTestCase extends TestCase
{
    protected const string ID1 = '0193b6d2-7c1e-7a4b-9f1e-2d3c4b5a6f70';
    protected const string ID2 = '0193b6d2-7c1e-7a4b-9f1e-2d3c4b5a6f71';

    /**
     * @param list<mixed> $blocks
     *
     * @return array<string, mixed>
     */
    protected static function doc(array $blocks): array
    {
        return ['format' => 'charta.content', 'version' => 1, 'blocks' => $blocks];
    }

    /**
     * @param list<mixed> $text
     *
     * @return array<string, mixed>
     */
    protected static function paragraph(string $id, array $text = []): array
    {
        return ['id' => $id, 'type' => 'core/paragraph', 'v' => 1, 'attrs' => [], 'text' => $text];
    }

    /**
     * @param array<string, mixed> $attrs
     *
     * @return array<string, mixed>
     */
    protected static function link(array $attrs): array
    {
        return self::paragraph(self::ID1, [['t' => 'x', 'marks' => [['type' => 'core/link', 'attrs' => $attrs]]]]);
    }

    /**
     * Reads a nested value; fails the test when a path step is missing.
     */
    protected static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $step) {
            self::assertIsArray($value);
            self::assertArrayHasKey($step, $value);
            $value = $value[$step];
        }

        return $value;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function fixture(string $name): array
    {
        $json = file_get_contents(__DIR__ . '/documents/' . $name . '.json');
        self::assertIsString($json);
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @return list<string> "code@pointer" entries
     */
    protected static function summary(ValidationResult $result): array
    {
        return array_map(static fn($v): string => $v->code->value . '@' . $v->pointer, $result->violations);
    }

    protected function assertViolation(ValidationResult $result, DocumentViolationCode $code, ?string $pointer = null): void
    {
        $hit = array_filter(
            $result->violations,
            static fn($v): bool => $v->code === $code && ($pointer === null || $v->pointer === $pointer),
        );
        self::assertNotSame([], $hit, 'Expected ' . $code->value . ' got ' . implode(', ', self::summary($result)));
    }
}
