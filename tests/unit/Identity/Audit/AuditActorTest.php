<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Audit;

use ChartaVacua\Database\Audit\AuditActorKind;
use ChartaVacua\Identity\Audit\AuditActor;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Domain\User\UserId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AuditActor::class)]
final class AuditActorTest extends TestCase
{
    private static function principal(PrincipalKind $kind, UserId $id, string $credential): Principal
    {
        return new Principal($kind, $id, 'alice', 'Alice', $credential, new \DateTimeImmutable('2026-12-18T10:00:00+00:00'), true);
    }

    #[Test]
    public function aUserPrincipalMapsToTheUserId(): void
    {
        $id = UserId::generate();

        $actor = AuditActor::fromPrincipal(self::principal(PrincipalKind::User, $id, 'session-id'));

        self::assertSame(AuditActorKind::User, $actor->kind);
        self::assertSame($id->toString(), $actor->id?->toString());
        self::assertSame([], $actor->details);
    }

    #[Test]
    public function aTokenPrincipalMapsToTheUserIdWithTheTokenId(): void
    {
        $id = UserId::generate();

        $actor = AuditActor::fromPrincipal(self::principal(PrincipalKind::Token, $id, '0198d5f0-0000-7000-8000-000000000000'));

        self::assertSame(AuditActorKind::Token, $actor->kind);
        self::assertSame($id->toString(), $actor->id?->toString());
        self::assertSame(['tokenId' => '0198d5f0-0000-7000-8000-000000000000'], $actor->details);
    }

    #[Test]
    public function theOperatorMapsToANullActorNeverTheNilUuid(): void
    {
        $actor = AuditActor::fromPrincipal(Principal::operator());

        self::assertSame(AuditActorKind::Cli, $actor->kind);
        self::assertNull($actor->id);
        self::assertNull(AuditActor::cli()->id);
    }

    #[Test]
    public function theSystemActorHasNoId(): void
    {
        self::assertSame(AuditActorKind::System, AuditActor::system()->kind);
        self::assertNull(AuditActor::system()->id);
    }
}
