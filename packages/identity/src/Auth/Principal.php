<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Auth;

use ChartaVacua\Identity\Domain\User\UserId;

/**
 * The authenticated caller of a request (ADR-025 section 1, ADR-026 section 3).
 *
 * `$credentialId` is the session ID for a `User` principal that came from a cookie, or the token ID for
 * a `Token` principal. `$mfaSatisfied` is false while a second factor is still due (session state
 * `mfa_pending`); such a principal reaches only the MFA step, the session query and logout.
 * The CSRF token belongs to a session principal only; it is hidden from debug output.
 *
 * `$tokenPermissions` is set for a `Token` principal only: the permission list stored with the personal access
 * token, or null when the token carries no list (all permissions of the user). It is NOT the effective
 * permission set. The Authorizer (RBAC, a later task) MUST intersect it with the current permissions of
 * the user; the identity module only stores and exposes it.
 *
 * A `Token` principal has `$mfaSatisfied` = true: a token can only be created through a browser session
 * that authenticated in the last 10 minutes and, when MFA is enabled, passed the second factor. Its
 * `$authenticatedAt` is the creation time of the token.
 */
final readonly class Principal
{
    /**
     * @param list<string>|null $tokenPermissions
     */
    public function __construct(
        public PrincipalKind $kind,
        public UserId $userId,
        public string $username,
        public string $displayName,
        public string $credentialId,
        public \DateTimeImmutable $authenticatedAt,
        public bool $mfaSatisfied,
        #[\SensitiveParameter]
        private ?string $csrfToken = null,
        public ?array $tokenPermissions = null,
    ) {}

    /** True when the principal comes from a browser session cookie (the only kind that needs CSRF protection). */
    public function isSession(): bool
    {
        return $this->kind === PrincipalKind::User && $this->csrfToken !== null;
    }

    /** The CSRF token of the session as text (base64url), or null for a token principal. */
    public function csrfToken(): ?string
    {
        return $this->csrfToken;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['kind' => $this->kind->value, 'userId' => $this->userId->toString(), 'mfaSatisfied' => $this->mfaSatisfied, 'csrfToken' => $this->csrfToken === null ? null : '***'];
    }
}
