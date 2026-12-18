<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

/**
 * A user created by an administrator, with the one-time reset token that lets the user set a first password.
 */
final readonly class CreatedUser
{
    public function __construct(
        public UserView $view,
        public IssuedResetToken $resetToken,
    ) {}
}
