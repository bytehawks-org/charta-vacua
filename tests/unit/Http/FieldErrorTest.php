<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Http\FieldError;
use ChartaVacua\Http\HttpErrorCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * These two tests lived in the test class of the removed exposure guard; they cover {@see FieldError} and stay unchanged.
 */
#[CoversClass(FieldError::class)]
final class FieldErrorTest extends TestCase
{
    #[Test]
    public function aFieldErrorAcceptsAPointerAndAStringCode(): void
    {
        $error = new FieldError('/fields/summary', 'field.max_length');

        self::assertSame('field.max_length', $error->codeValue());
        self::assertSame(HttpErrorCode::BadRequest->value, (new FieldError('title', HttpErrorCode::BadRequest))->codeValue());
    }

    #[Test]
    #[DataProvider('badFieldErrors')]
    public function aFieldErrorRejectsABadPointerOrCode(string $field, string $code): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FieldError($field, $code);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badFieldErrors(): iterable
    {
        yield 'space in field' => ['/a b', 'input.type'];
        yield 'newline in field' => ["/a\n", 'input.type'];
        yield 'code without dot' => ['/a', 'type'];
        yield 'uppercase code' => ['/a', 'Input.Type'];
        yield 'free text code' => ['/a', 'the value was secret'];
    }
}
