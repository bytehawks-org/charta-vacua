<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Identity\Domain\Session\IssuedSession;
use ChartaVacua\Identity\Domain\User\User;

/**
 * A successful password login: the user and the new session.
 */
final readonly class LoginResult
{
    public function __construct(
        public User $user,
        public IssuedSession $session,
        public bool $mfaRequired = false,
    ) {}
}
