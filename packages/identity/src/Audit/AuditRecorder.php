<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Audit;

use ChartaVacua\Database\Audit\AuditEntry;
use ChartaVacua\Database\Audit\AuditOutcome;
use ChartaVacua\Database\Audit\AuditTable;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Authz\ResourceRef;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Writes the audit rows of the identity module into `cv_identity_audit` (ADR-026 section 4).
 *
 * - {@see self::record()} appends through the connection of the caller, so the row belongs to the transaction of
 *   the change: a rolled-back change leaves no row. Use it inside `TransactionManager::run()`.
 * - {@see self::denied()} and {@see self::failed()} run in their own short transaction. A denial or a failure
 *   must stay visible although the use case transaction rolled back, so call them AFTER the failed unit of work ended
 *   (never inside it: inside a transaction they would join it and be rolled back with it).
 *
 * The correlation ID comes from the request when there is one (null for the CLI). Only identifiers are stored: no
 * IP address, no user agent, no username, no secret.
 */
final readonly class AuditRecorder
{
    public const string TABLE = 'cv_identity_audit';

    /**
     * @param \Closure(): ?string $correlation returns the correlation ID of the current request, or null
     */
    public function __construct(
        private TransactionManager $transactions,
        private Clock $clock,
        private \Closure $correlation,
    ) {}

    /**
     * @param array<string, scalar|list<scalar|null>|null> $details
     */
    public function record(
        Connection $connection,
        AuditActor $actor,
        string $action,
        ?string $resourceType = null,
        ?string $resourceId = null,
        AuditOutcome $outcome = AuditOutcome::Success,
        array $details = [],
    ): void {
        AuditTable::append($connection, self::TABLE, new AuditEntry(
            Uuid::generate(),
            $this->clock->now(),
            $actor->id,
            $actor->kind,
            $action,
            $resourceType,
            $resourceId,
            $outcome,
            ($this->correlation)(),
            $actor->details + $details,
        ));
    }

    /**
     * Records a denial of the authorizer, in its own transaction. The operator is never denied, so it is not recorded.
     */
    public function denied(Principal $principal, AccessDenied $denial, ?ResourceRef $resource = null): void
    {
        $actor = AuditActor::fromPrincipal($principal);
        $this->transactions->run(fn(Connection $connection) => $this->record(
            $connection,
            $actor,
            $denial->permission,
            $resource?->type,
            $resource?->id,
            AuditOutcome::Denied,
            ['reason' => $denial->reason->value],
        ));
    }

    /**
     * Records a failed action of a known actor, in its own transaction (see the class comment).
     *
     * @param array<string, scalar|list<scalar|null>|null> $details
     */
    public function failed(AuditActor $actor, string $action, ?string $resourceType = null, ?string $resourceId = null, array $details = []): void
    {
        $this->transactions->run(fn(Connection $connection) => $this->record($connection, $actor, $action, $resourceType, $resourceId, AuditOutcome::Failure, $details));
    }
}
