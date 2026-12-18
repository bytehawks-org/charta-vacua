<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Identity\Domain\User\User;

/**
 * A user as the admin API shows it: the profile, the role keys and, in the detail view only, whether TOTP is confirmed.
 * It never holds a password hash.
 */
final readonly class UserView
{
    /**
     * @param list<string> $roles
     * @param bool|null $mfaEnabled null in a list (not looked up)
     */
    public function __construct(
        public User $user,
        public array $roles,
        public ?bool $mfaEnabled,
    ) {}
}
