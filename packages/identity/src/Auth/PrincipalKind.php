<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Auth;

/**
 * How a principal proved who it is. `Cli` is the operator at the shell: only {@see Principal::operator()} makes it,
 * and no HTTP authenticator does.
 */
enum PrincipalKind: string
{
    case User = 'user';
    case Token = 'token';
    case Cli = 'cli';
}
