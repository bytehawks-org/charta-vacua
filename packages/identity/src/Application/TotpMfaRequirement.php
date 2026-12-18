<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Domain\User\UserId;

/**
 * The real {@see MfaRequirement}: a user has multi-factor authentication when a TOTP enrolment is confirmed
 * (ADR-025 section 6). A pending enrolment does not count.
 */
final readonly class TotpMfaRequirement implements MfaRequirement
{
    public function __construct(private TransactionManager $transactions, private IdentityRepositoryFactory $repositories) {}

    public function isEnabledFor(UserId $userId): bool
    {
        return $this->transactions->run(fn(Connection $connection): bool => $this->repositories->create($connection)->totp->find($userId)?->isConfirmed() === true);
    }
}
