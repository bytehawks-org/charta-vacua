<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Identity\Domain\Mfa\RecoveryCodeRepository;
use ChartaVacua\Identity\Domain\Mfa\TotpRepository;
use ChartaVacua\Identity\Domain\Reset\PasswordResetRepository;
use ChartaVacua\Identity\Domain\Role\RoleRepository;
use ChartaVacua\Identity\Domain\Session\SessionRepository;
use ChartaVacua\Identity\Domain\Throttle\ThrottleRepository;
use ChartaVacua\Identity\Domain\Token\AccessTokenRepository;
use ChartaVacua\Identity\Domain\User\UserRepository;

/**
 * The repositories of one transaction.
 */
final readonly class IdentityRepositories
{
    public function __construct(
        public UserRepository $users,
        public PasswordResetRepository $resets,
        public SessionRepository $sessions,
        public ThrottleRepository $throttles,
        public AccessTokenRepository $tokens,
        public TotpRepository $totp,
        public RecoveryCodeRepository $recoveryCodes,
        public RoleRepository $roles,
    ) {}
}
