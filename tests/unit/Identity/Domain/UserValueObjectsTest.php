<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Domain;

use ChartaVacua\Identity\Domain\User\Email;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\Domain\User\UserStatus;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Username::class)]
#[CoversClass(Email::class)]
#[CoversClass(User::class)]
#[CoversClass(UserId::class)]
final class UserValueObjectsTest extends TestCase
{
    #[Test]
    public function aUsernameIsLowercased(): void
    {
        self::assertSame('alice.b_c-1', Username::of('Alice.B_C-1')->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidUsernames(): iterable
    {
        yield 'too short' => ['ab'];
        yield 'too long' => [str_repeat('a', 65)];
        yield 'space' => ['al ice'];
        yield 'at sign' => ['alice@example.com'];
        yield 'non ascii' => ['alicè'];
        yield 'newline at the end' => ["alice\n"];
        yield 'empty' => [''];
    }

    #[Test]
    #[DataProvider('invalidUsernames')]
    public function anInvalidUsernameIsRejected(string $text): void
    {
        try {
            Username::of($text);
            self::fail('Expected IdentityException.');
        } catch (IdentityException $e) {
            self::assertSame(IdentityErrorCode::UserInvalidUsername, $e->identityCode);
            self::assertSame([], $e->context());
        }
    }

    #[Test]
    public function limitsOfAUsernameAreAccepted(): void
    {
        self::assertSame(3, strlen(Username::of('abc')->value));
        self::assertSame(64, strlen(Username::of(str_repeat('a', 64))->value));
    }

    #[Test]
    public function anEmailIsLowercasedAndValidated(): void
    {
        self::assertSame('alice@example.com', Email::of('Alice@Example.COM')->value);
        foreach (['', 'no-at-sign', 'a@', '@example.com', 'a b@example.com', str_repeat('a', 250) . '@example.com'] as $bad) {
            try {
                Email::of($bad);
                self::fail('Expected IdentityException for an invalid address.');
            } catch (IdentityException $e) {
                self::assertSame(IdentityErrorCode::UserInvalidEmail, $e->identityCode);
            }
        }
    }

    #[Test]
    public function aUserIdIsACanonicalUuid(): void
    {
        $id = UserId::generate();

        self::assertNotNull(UserId::tryFromString($id->toString()));
        self::assertNull(UserId::tryFromString('not-a-uuid'));
        self::assertTrue($id->equals(UserId::tryFromString((string) $id) ?? $id));
    }

    #[Test]
    public function theDebugOutputOfAUserHidesTheHash(): void
    {
        $now = new \DateTimeImmutable('2026-12-15T10:00:00Z');
        $user = new User(UserId::generate(), Username::of('alice'), null, 'Alice', UserStatus::Active, '$argon2id$v=19$secret-hash', $now, $now, $now, null);

        ob_start();
        var_dump($user);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString('secret-hash', $dump);
        self::assertTrue($user->hasPassword());
        self::assertTrue($user->isActive());
    }
}
