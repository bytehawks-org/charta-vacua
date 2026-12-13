<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\I18n;

use ChartaVacua\I18n\MessageKey;
use ChartaVacua\Kernel\Error\ErrorCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Derivation of module segments and error message keys (ADR-021 revision 2).
 */
#[CoversClass(MessageKey::class)]
final class MessageKeyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function moduleSegments(): iterable
    {
        yield 'core' => ['charta/core', 'core'];
        yield 'dash becomes underscore' => ['acme/blog-tools', 'blog_tools'];
        yield 'no slash' => ['blog', 'blog'];
    }

    #[Test]
    #[DataProvider('moduleSegments')]
    public function derivesTheModuleSegmentFromTheOwnerId(string $owner, string $expected): void
    {
        self::assertSame($expected, MessageKey::moduleSegment($owner));
    }

    /**
     * @return iterable<string, array{ErrorCode, string}>
     */
    public static function errorCodes(): iterable
    {
        yield 'kernel state' => [KeyTestErrorCode::KernelState, 'core.kernel.error.state_corrupt'];
        yield 'http' => [KeyTestErrorCode::HttpNotFound, 'core.http.error.not_found'];
        yield 'cli usage' => [KeyTestErrorCode::CliUsage, 'core.cli.error.usage_unknown_command'];
        yield 'single id' => [KeyTestErrorCode::Plain, 'core.kernel.error.unavailable'];
    }

    #[Test]
    #[DataProvider('errorCodes')]
    public function derivesTheErrorKeyFromTheCode(ErrorCode $code, string $expected): void
    {
        self::assertSame($expected, MessageKey::forError($code));
    }

    #[Test]
    public function rejectsACodeThatDerivesAnInvalidKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MessageKey::forError(KeyTestErrorCode::Invalid);
    }
}

/**
 * Codes of the derivation tests. The owner is `charta/core` for the first four cases.
 */
enum KeyTestErrorCode: string implements ErrorCode
{
    case KernelState = 'kernel.state.corrupt';
    case HttpNotFound = 'http.not_found';
    case CliUsage = 'cli.usage.unknown_command';
    case Plain = 'kernel.unavailable';
    case Invalid = 'kernel.Bad-Code';

    public function owner(): string
    {
        return 'charta/core';
    }
}
