<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;

/**
 * Tells whether a principal must enrol a second factor before anything else (ADR-025 section 6, setting `identity.mfa.required_roles`).
 *
 * True when the user holds at least one required role and has no confirmed TOTP enrolment. The answer is
 * cached per principal object (one request); a role or enrolment change applies from the next request.
 * The operator principal never needs enrolment.
 */
final class MfaEnrolmentPolicy
{
    /** @var \WeakMap<Principal, bool> */
    private \WeakMap $cache;

    /**
     * @param list<string> $requiredRoles
     */
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly IdentityRepositoryFactory $repositories,
        private readonly array $requiredRoles,
    ) {
        $this->cache = new \WeakMap();
    }

    public function isEnrolmentRequired(Principal $principal): bool
    {
        if ($this->requiredRoles === [] || $principal->kind === PrincipalKind::Cli) {
            return false;
        }

        return $this->cache[$principal] ??= $this->transactions->run(function (Connection $connection) use ($principal): bool {
            $repositories = $this->repositories->create($connection);
            if (array_intersect($repositories->roles->rolesOf($principal->userId), $this->requiredRoles) === []) {
                return false;
            }

            return $repositories->totp->find($principal->userId)?->isConfirmed() !== true;
        });
    }
}
