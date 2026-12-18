<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Authz;

use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;

/**
 * Default-deny role-based {@see Authorizer} (ADR-026).
 *
 * Effective permissions of a principal = (union of the permissions of the roles of the user)
 * intersected with the active registry, and for a token principal further intersected with the permission
 * list of the token (null = no list; an empty list = nothing). They are resolved once per principal object and
 * kept in a weak map: a principal object lives for one request, so nothing is cached across requests.
 *
 * `decide()` checks the base permission first, then its `_own` variant, which holds only when the resource
 * names the principal as owner. A `_own` permission asked directly follows the same ownership rule.
 *
 * The operator principal (kind `cli`) holds every ACTIVE permission: shell access is the trust boundary
 * (ADR-025 section 2). No HTTP authenticator produces it. An inactive permission is denied for everybody.
 */
final class RbacAuthorizer implements Authorizer
{
    private const string OWN_SUFFIX = '_own';

    /** @var \WeakMap<Principal, array<string, true>> */
    private \WeakMap $effective;

    public function __construct(
        private readonly PermissionRegistry $registry,
        private readonly PermissionGrants $grants,
    ) {
        $this->effective = new \WeakMap();
    }

    public function decide(Principal $principal, string $permission, ?ResourceRef $resource = null): Decision
    {
        if (!$this->registry->isActive($permission)) {
            return Decision::denied(DecisionReason::InactivePermission);
        }
        if ($principal->kind === PrincipalKind::Cli) {
            return Decision::granted();
        }
        $effective = $this->effectivePermissions($principal);

        if (str_ends_with($permission, self::OWN_SUFFIX)) {
            return self::ownDecision($principal, isset($effective[$permission]), $resource);
        }
        if (isset($effective[$permission])) {
            return Decision::granted();
        }
        $own = $permission . self::OWN_SUFFIX;
        if (isset($effective[$own])) {
            return self::ownDecision($principal, true, $resource);
        }

        return Decision::denied(DecisionReason::NotGranted);
    }

    public function authorize(Principal $principal, string $permission, ?ResourceRef $resource = null): void
    {
        $decision = $this->decide($principal, $permission, $resource);
        if (!$decision->allowed) {
            throw new AccessDenied($permission, $decision->reason);
        }
    }

    private static function ownDecision(Principal $principal, bool $held, ?ResourceRef $resource): Decision
    {
        if (!$held) {
            return Decision::denied(DecisionReason::NotGranted);
        }
        $owner = $resource?->ownerUserId;

        return $owner !== null && $owner->equals($principal->userId) ? Decision::granted() : Decision::denied(DecisionReason::NotOwner);
    }

    /**
     * @return array<string, true>
     */
    private function effectivePermissions(Principal $principal): array
    {
        if (isset($this->effective[$principal])) {
            return $this->effective[$principal];
        }
        $allowedByToken = $principal->kind === PrincipalKind::Token && $principal->tokenPermissions !== null ? array_flip($principal->tokenPermissions) : null;
        $set = [];
        foreach ($this->grants->permissionsOf($principal->userId) as $permission) {
            if ($this->registry->isActive($permission) && ($allowedByToken === null || isset($allowedByToken[$permission]))) {
                $set[$permission] = true;
            }
        }

        return $this->effective[$principal] = $set;
    }
}
