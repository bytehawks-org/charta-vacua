<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Database\Audit\AuditEntry;
use ChartaVacua\Database\Audit\AuditOutcome;
use ChartaVacua\Database\Audit\AuditTable;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Audit\AuditActor;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Kernel\Clock\Clock;

/**
 * Writes the audit rows of the content module into `cv_content_audit` (ADR-026 section 4, ADR-027).
 *
 * - {@see self::record()} appends through the connection of the caller, so the row commits or rolls back with the
 *   change. Use it inside `TransactionManager::run()`. A transaction never spans owners (ADR-012): this module writes
 *   only its own table.
 * - {@see self::denied()} runs in its own short transaction and must be called AFTER the failed unit of work ended
 *   (inside a transaction it would join it and be rolled back with it).
 *
 * Only identifiers and structure are stored: the actor id, the item id, a revision number, a content type. Never a title,
 * a field value, a document or an IP address. The operator (CLI) has a NULL actor id ({@see AuditActor}).
 */
final readonly class ContentAudit
{
    public const string TABLE = 'cv_content_audit';
    public const string RESOURCE_TYPE = 'content';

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
    public function record(Connection $connection, Principal $actor, string $action, ?string $itemId, array $details = []): void
    {
        $this->append($connection, AuditActor::fromPrincipal($actor), $action, $itemId, AuditOutcome::Success, $details);
    }

    /**
     * Records a denial in its own transaction. The operator is never denied.
     *
     * @param bool $hidden true when the caller answered 404 instead of 403 because the item is not readable for the principal
     */
    public function denied(Principal $actor, AccessDenied $denial, ?Uuid $itemId, bool $hidden = false): void
    {
        $details = ['reason' => $denial->reason->value];
        if ($hidden) {
            $details['hidden'] = true;
        }
        $audit = AuditActor::fromPrincipal($actor);
        $this->transactions->run(fn(Connection $connection) => $this->append($connection, $audit, $denial->permission, $itemId?->toString(), AuditOutcome::Denied, $details));
    }

    /**
     * @param array<string, scalar|list<scalar|null>|null> $details
     */
    private function append(Connection $connection, AuditActor $actor, string $action, ?string $itemId, AuditOutcome $outcome, array $details): void
    {
        AuditTable::append($connection, self::TABLE, new AuditEntry(
            Uuid::generate(),
            $this->clock->now(),
            $actor->id,
            $actor->kind,
            $action,
            $itemId === null ? null : self::RESOURCE_TYPE,
            $itemId,
            $outcome,
            ($this->correlation)(),
            $actor->details + $details,
        ));
    }
}
