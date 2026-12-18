<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity;

use ChartaVacua\Identity\Application\IssuedResetToken;
use ChartaVacua\Identity\Application\ResetTokens;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ResetTokens::class)]
#[CoversClass(IssuedResetToken::class)]
final class ResetTokensTest extends TestCase
{
    #[Test]
    public function aTokenIs32RandomBytesAsBase64urlWithoutPadding(): void
    {
        $token = ResetTokens::generate();

        self::assertSame(43, strlen($token));
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $token);
        self::assertSame(32, strlen((string) base64_decode(strtr($token, '-_', '+/') . '=', true)));
        self::assertTrue(ResetTokens::hasValidFormat($token));
        self::assertNotSame($token, ResetTokens::generate());
    }

    #[Test]
    public function theStoredValueIsTheSha256OfTheRawToken(): void
    {
        $token = ResetTokens::generate();

        self::assertSame(hash('sha256', $token, true), ResetTokens::hash($token));
        self::assertSame(32, strlen(ResetTokens::hash($token)));
    }

    #[Test]
    public function otherShapesAreRejected(): void
    {
        foreach (['', 'short', str_repeat('a', 42), str_repeat('a', 44), str_repeat('a', 42) . '=', str_repeat('a', 42) . "\n", str_repeat('a', 42) . '+'] as $bad) {
            self::assertFalse(ResetTokens::hasValidFormat($bad));
        }
    }

    #[Test]
    public function theIssuedTokenHidesItsValueInDumps(): void
    {
        $issued = new IssuedResetToken('super-secret-token-value', new \DateTimeImmutable('2026-12-15T10:00:00Z'));

        ob_start();
        var_dump($issued);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString('super-secret-token-value', $dump);
    }
}
