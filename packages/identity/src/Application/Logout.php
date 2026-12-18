<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Audit\AuditActor;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Auth\Principal;

/**
 * Logout of one browser session: deletes the session and writes the audit row `identity.auth.logout` in the same
 * transaction. Ending a session that is gone is not an error, and still leaves the audit row.
 */
final readonly class Logout
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private AuditRecorder $audit,
    ) {}

    /**
     * Ends every session of the user and records `identity.auth.logout_all` in the same transaction. Access tokens stay valid.
     */
    public function executeAll(Principal $principal): void
    {
        $this->transactions->run(function (Connection $connection) use ($principal): void {
            $this->repositories->create($connection)->sessions->deleteByUser($principal->userId);
            $this->audit->record($connection, AuditActor::fromPrincipal($principal), 'identity.auth.logout_all', 'user', $principal->userId->toString());
        });
    }

    public function execute(Principal $principal): void
    {
        $session = Uuid::parse($principal->credentialId);
        $this->transactions->run(function (Connection $connection) use ($session, $principal): void {
            $this->repositories->create($connection)->sessions->delete($session);
            $this->audit->record($connection, AuditActor::fromPrincipal($principal), 'identity.auth.logout', 'user', $principal->userId->toString());
        });
    }
}
