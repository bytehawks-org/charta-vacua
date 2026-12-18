<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Authz;

/**
 * Why an authorization decision came out as it did. For logs and audit; never shown to a client.
 */
enum DecisionReason: string
{
    case Granted = 'granted';
    case NotGranted = 'not_granted';
    case InactivePermission = 'inactive_permission';
    case NotOwner = 'not_owner';
}
