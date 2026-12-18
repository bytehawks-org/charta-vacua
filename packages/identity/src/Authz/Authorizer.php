<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Authz;

use ChartaVacua\Identity\Auth\Principal;

/**
 * The authorization contract of every module (ADR-026 section 3). Default deny: a decision grants only
 * what a role, an active permission and, for a token, the token list all allow.
 *
 * Callers ask for the BASE permission (`content.item.update`). The authorizer also honours its `_own` variant
 * (`content.item.update_own`) when the resource names the principal as owner. A module never decides ownership itself.
 */
interface Authorizer
{
    public function decide(Principal $principal, string $permission, ?ResourceRef $resource = null): Decision;

    /**
     * @throws AccessDenied when {@see self::decide()} denies
     */
    public function authorize(Principal $principal, string $permission, ?ResourceRef $resource = null): void;
}
