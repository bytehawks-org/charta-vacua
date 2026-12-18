<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Audit;

use ChartaVacua\Database\Audit\AuditActorKind;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * Who did an audited action (ADR-026 section 4). Other modules use it to audit their own changes.
 *
 * Mapping from a {@see Principal}: user -> (user id, `user`); token -> (user id, `token`, details.tokenId);
 * operator (CLI) -> (NULL, `cli`). The operator principal carries the nil UUID only to keep its `userId` non-null.
 * That placeholder is never stored: an operator action has a NULL actor id. The `system` actor is for jobs and
 * internal events.
 */
final readonly class AuditActor
{
    /**
     * @param array<string, scalar> $details extra `details` members that identify the actor (a token ID)
     */
    private function __construct(
        public AuditActorKind $kind,
        public ?Uuid $id,
        public array $details = [],
    ) {}

    public static function user(UserId $userId): self
    {
        return new self(AuditActorKind::User, $userId->uuid);
    }

    public static function cli(): self
    {
        return new self(AuditActorKind::Cli, null);
    }

    public static function system(): self
    {
        return new self(AuditActorKind::System, null);
    }

    public static function fromPrincipal(Principal $principal): self
    {
        return match ($principal->kind) {
            PrincipalKind::Cli => self::cli(),
            PrincipalKind::Token => new self(AuditActorKind::Token, $principal->userId->uuid, ['tokenId' => $principal->credentialId]),
            PrincipalKind::User => self::user($principal->userId),
        };
    }
}
