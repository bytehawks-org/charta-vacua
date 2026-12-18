<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Authz;

use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;

/**
 * Thrown by {@see Authorizer::authorize()} for a denial: code `identity.access.denied`, HTTP 403.
 *
 * The context holds the permission and the reason (structure only). The HTTP layer maps it to 403; a use case
 * that must hide the existence of a resource catches it and answers 404 (ADR-026 section 3).
 */
final class AccessDenied extends IdentityException
{
    public function __construct(public readonly string $permission, public readonly DecisionReason $reason)
    {
        parent::__construct(IdentityErrorCode::AccessDenied, 'Access denied.', ['permission' => $permission, 'reason' => $reason->value]);
    }
}
