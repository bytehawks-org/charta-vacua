<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Domain;

use ChartaVacua\Identity\Domain\Password\PasswordHasher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PasswordHasher::class)]
final class PasswordHasherTest extends TestCase
{
    #[Test]
    public function itHashesWithArgon2idAndVerifies(): void
    {
        $hasher = new PasswordHasher(64, 1, 1);

        $hash = $hasher->hash('correct horse battery staple');

        self::assertStringStartsWith('$argon2id$', $hash);
        self::assertStringContainsString('m=64,t=1,p=1', $hash);
        self::assertTrue($hasher->verify('correct horse battery staple', $hash));
        self::assertFalse($hasher->verify('another password value', $hash));
        self::assertNotSame($hash, $hasher->hash('correct horse battery staple'), 'The salt is random.');
    }

    #[Test]
    public function aHashWithOtherCostParametersNeedsARehash(): void
    {
        $hash = (new PasswordHasher(64, 1, 1))->hash('correct horse battery staple');

        self::assertFalse((new PasswordHasher(64, 1, 1))->needsRehash($hash));
        self::assertTrue((new PasswordHasher(128, 1, 1))->needsRehash($hash));
        self::assertTrue((new PasswordHasher(64, 2, 1))->needsRehash($hash));
    }

    #[Test]
    public function aNonArgon2idHashNeedsARehash(): void
    {
        self::assertTrue((new PasswordHasher(64, 1, 1))->needsRehash(password_hash('correct horse battery staple', \PASSWORD_BCRYPT, ['cost' => 4])));
    }

    #[Test]
    public function invalidCostParametersAreRejected(): void
    {
        foreach ([[7, 1, 1], [64, 0, 1], [64, 1, 0], [8, 1, 2]] as [$memory, $time, $threads]) {
            try {
                new PasswordHasher($memory, $time, $threads);
                self::fail('Expected InvalidArgumentException.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
