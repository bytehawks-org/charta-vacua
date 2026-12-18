<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\Domain\User\Username;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;

/**
 * Reads one user by username.
 */
final readonly class GetUser
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
    ) {}

    /**
     * @throws IdentityException `identity.user.not_found`
     */
    public function execute(string $username): User
    {
        $name = Username::of($username);

        return $this->transactions->run(
            fn(Connection $connection): User => $this->repositories->create($connection)->users->findByUsername($name)
                ?? throw new IdentityException(IdentityErrorCode::UserNotFound, 'The user does not exist.'),
        );
    }
}
