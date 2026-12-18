<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\User;

/**
 * Account status. A disabled user cannot authenticate and cannot redeem a reset token.
 */
enum UserStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';
}
