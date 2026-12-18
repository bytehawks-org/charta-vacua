<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Auth;

/**
 * How a principal proved who it is. `Token` is used by the personal access token task.
 */
enum PrincipalKind: string
{
    case User = 'user';
    case Token = 'token';
}
