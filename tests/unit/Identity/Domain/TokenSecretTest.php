<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Domain;

use ChartaVacua\Identity\Domain\Token\AccessToken;
use ChartaVacua\Identity\Domain\Token\TokenSecret;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Database\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TokenSecret::class)]
#[CoversClass(AccessToken::class)]
final class TokenSecretTest extends TestCase
{
    #[Test]
    public function aGeneratedTokenHasThePrefixAnd43Base64urlCharacters(): void
    {
        $token = TokenSecret::generate();

        self::assertSame(49, strlen($token));
        self::assertMatchesRegularExpression('/\Acvpat_[A-Za-z0-9_-]{43}\z/D', $token);
        self::assertTrue(TokenSecret::isWellFormed($token));
        self::assertNotSame($token, TokenSecret::generate());
    }

    #[Test]
    public function thePrefixIsTheFirstTwelveCharactersAndTheHashIsSha256(): void
    {
        $token = TokenSecret::generate();

        self::assertSame(substr($token, 0, 12), TokenSecret::prefix($token));
        self::assertSame(12, strlen(TokenSecret::prefix($token)));
        self::assertSame(hash('sha256', $token, true), TokenSecret::hash($token));
        self::assertSame(32, strlen(TokenSecret::hash($token)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        yield 'empty' => [''];
        yield 'prefix only' => ['cvpat_'];
        yield 'too short' => ['cvpat_' . str_repeat('a', 42)];
        yield 'too long' => ['cvpat_' . str_repeat('a', 44)];
        yield 'wrong prefix' => ['cvpAt_' . str_repeat('a', 43)];
        yield 'other prefix' => ['ghp_' . str_repeat('a', 45)];
        yield 'padding' => ['cvpat_' . str_repeat('a', 42) . '='];
        yield 'plus' => ['cvpat_' . str_repeat('a', 42) . '+'];
        yield 'space' => ['cvpat_' . str_repeat('a', 42) . ' '];
        yield 'trailing newline' => ['cvpat_' . str_repeat('a', 43) . "\n"];
        yield 'multibyte' => ['cvpat_' . str_repeat('a', 42) . "\u{e9}"];
    }

    #[Test]
    #[DataProvider('malformed')]
    public function aMalformedTokenIsRefused(string $value): void
    {
        self::assertFalse(TokenSecret::isWellFormed($value));
    }

    #[Test]
    public function aTokenIsUsableUntilItExpiresOrIsRevoked(): void
    {
        $now = new \DateTimeImmutable('2026-12-13T10:00:00Z');
        $make = static fn(\DateTimeImmutable $expires, ?\DateTimeImmutable $revoked): AccessToken => new AccessToken(
            Uuid::generate(),
            UserId::generate(),
            'ci',
            'cvpat_abcdef',
            null,
            $now->modify('-1 day'),
            $expires,
            null,
            $revoked,
        );

        self::assertTrue($make($now->modify('+1 second'), null)->isUsableAt($now));
        self::assertFalse($make($now, null)->isUsableAt($now));
        self::assertFalse($make($now->modify('-1 second'), null)->isUsableAt($now));
        self::assertFalse($make($now->modify('+1 day'), $now->modify('-1 minute'))->isUsableAt($now));
    }
}
