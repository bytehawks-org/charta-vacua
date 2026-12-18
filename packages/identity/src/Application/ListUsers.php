<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Domain\User\User;

/**
 * Lists users by username, at most {@see self::LIMIT}.
 */
final readonly class ListUsers
{
    public const int LIMIT = 1000;

    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
    ) {}

    /**
     * @return list<User>
     */
    public function execute(): array
    {
        return $this->transactions->run(
            fn(Connection $connection): array => $this->repositories->create($connection)->users->list(self::LIMIT),
        );
    }
}
