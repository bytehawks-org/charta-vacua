<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Domain;

use ChartaVacua\Identity\Domain\Password\PasswordPolicy;
use ChartaVacua\Identity\IdentityErrorCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PasswordPolicy::class)]
final class PasswordPolicyTest extends TestCase
{
    private PasswordPolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new PasswordPolicy();
    }

    #[Test]
    public function elevenCharactersAreTooShortAndTwelveAreEnough(): void
    {
        self::assertSame([IdentityErrorCode::PasswordTooShort], $this->policy->violations(str_repeat('a', 11), 'alice'));
        self::assertSame([], $this->policy->violations(str_repeat('a', 12), 'alice'));
    }

    #[Test]
    public function lengthIsCountedInCharactersNotBytes(): void
    {
        // 12 characters, 24 bytes.
        self::assertSame([], $this->policy->violations(str_repeat('è', 12), 'alice'));
        // 11 characters, 22 bytes.
        self::assertSame([IdentityErrorCode::PasswordTooShort], $this->policy->violations(str_repeat('è', 11), 'alice'));
    }

    #[Test]
    public function theLimitIs1024Bytes(): void
    {
        self::assertSame([], $this->policy->violations(str_repeat('a', 1024), 'alice'));
        self::assertSame([IdentityErrorCode::PasswordTooLong], $this->policy->violations(str_repeat('a', 1025), 'alice'));
        // 513 two-byte characters are 1026 bytes: the byte limit applies, not the character count.
        self::assertSame([IdentityErrorCode::PasswordTooLong], $this->policy->violations(str_repeat('è', 513), 'alice'));
    }

    #[Test]
    public function aPasswordEqualToTheUsernameIsRejectedIgnoringCase(): void
    {
        $username = 'very.long.username';

        self::assertSame([IdentityErrorCode::PasswordEqualsUsername], $this->policy->violations('Very.Long.Username', $username));
        self::assertSame([], $this->policy->violations('Very.Long.Username1', $username));
    }

    #[Test]
    public function invalidUtf8IsReportedAlone(): void
    {
        self::assertSame([IdentityErrorCode::PasswordInvalidEncoding], $this->policy->violations("abc\xff\xfe", 'alice'));
        self::assertSame([IdentityErrorCode::PasswordTooLong, IdentityErrorCode::PasswordInvalidEncoding], $this->policy->violations(str_repeat("\xff", 1025), 'alice'));
    }

    #[Test]
    public function thereAreNoCompositionRules(): void
    {
        self::assertSame([], $this->policy->violations('aaaaaaaaaaaa', 'alice'));
        self::assertSame([], $this->policy->violations('correct horse battery staple', 'alice'));
    }

    #[Test]
    public function severalViolationsAreReportedTogether(): void
    {
        self::assertSame([IdentityErrorCode::PasswordTooShort, IdentityErrorCode::PasswordEqualsUsername], $this->policy->violations('ALICE', 'alice'));
    }
}
