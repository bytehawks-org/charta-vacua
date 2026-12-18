<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Application;

use ChartaVacua\Identity\Application\MfaRequirement;
use ChartaVacua\Identity\Application\NoMfaRequirement;
use ChartaVacua\Identity\Application\RecentAuthentication;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/kernel/Support.php';

#[CoversClass(RecentAuthentication::class)]
#[CoversClass(NoMfaRequirement::class)]
final class RecentAuthenticationTest extends TestCase
{
    private const string NOW = '2026-12-13T10:00:00+00:00';

    private static function session(int $ageSeconds, bool $mfa = true): Principal
    {
        $at = (new \DateTimeImmutable(self::NOW))->modify(sprintf('-%d seconds', $ageSeconds));

        return new Principal(PrincipalKind::User, UserId::generate(), 'editor', 'Editor', 'sid', $at, $mfa, 'csrf-value');
    }

    private static function assertRefused(RecentAuthentication $rule, Principal $principal): void
    {
        try {
            $rule->assert($principal);
        } catch (IdentityException $e) {
            self::assertSame(IdentityErrorCode::AuthReauthenticationRequired, $e->identityCode);

            return;
        }
        self::fail('The rule should refuse this principal.');
    }

    #[Test]
    public function nineMinutesAreRecentEnoughAndTenAreTheLimit(): void
    {
        // None of these calls may throw.
        $this->expectNotToPerformAssertions();
        $rule = new RecentAuthentication(new FixedClock(new \DateTimeImmutable(self::NOW)));

        $rule->assert(self::session(0));
        $rule->assert(self::session(9 * 60));
        $rule->assert(self::session(600));
    }

    #[Test]
    public function elevenMinutesAreTooOld(): void
    {
        $rule = new RecentAuthentication(new FixedClock(new \DateTimeImmutable(self::NOW)));

        self::assertRefused($rule, self::session(11 * 60));
        self::assertRefused($rule, self::session(601));
    }

    #[Test]
    public function aBearerPrincipalNeverPasses(): void
    {
        $rule = new RecentAuthentication(new FixedClock(new \DateTimeImmutable(self::NOW)));
        $token = new Principal(PrincipalKind::Token, UserId::generate(), 'editor', 'Editor', 'tid', new \DateTimeImmutable(self::NOW), true, null, ['content.item.read']);

        self::assertRefused($rule, $token);
    }

    #[Test]
    public function whenMfaIsEnabledTheSecondFactorMustBeSatisfied(): void
    {
        $enabled = new class implements MfaRequirement {
            public function isEnabledFor(UserId $userId): bool
            {
                return true;
            }
        };
        $rule = new RecentAuthentication(new FixedClock(new \DateTimeImmutable(self::NOW)), $enabled);

        self::assertRefused($rule, self::session(0, mfa: false));
        $rule->assert(self::session(0, mfa: true));
    }

    #[Test]
    public function withoutMfaSupportTheFlagIsNotRequired(): void
    {
        $rule = new RecentAuthentication(new FixedClock(new \DateTimeImmutable(self::NOW)), new NoMfaRequirement());

        $rule->assert(self::session(0, mfa: false));
        self::assertFalse((new NoMfaRequirement())->isEnabledFor(UserId::generate()));
    }
}
