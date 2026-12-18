<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Auth;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Application\IdentityRepositoryFactory;
use ChartaVacua\Identity\Domain\Token\TokenSecret;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Kernel\Clock\Clock;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Authenticates `Authorization: Bearer cvpat_...` (ADR-025 section 5).
 *
 * No `Authorization` header, or one with another scheme: anonymous (not this authenticator's business).
 * A Bearer header whose value is not a well-formed token (checked before any query), an unknown, expired or
 * revoked token, and a token of a missing or disabled user all give the same failure
 * `identity.token.invalid`, so the caller cannot tell the cases apart. More than one `Authorization`
 * header with a Bearer scheme is also invalid.
 *
 * On success it records `last_used_at` at most once per {@see self::TOUCH_INTERVAL} seconds (conditional UPDATE) and
 * returns a `Token` principal. It needs no CSRF check: the credential is not sent by the browser on its own.
 */
final readonly class TokenAuthenticator implements Authenticator
{
    /** Seconds between two stored `last_used_at` updates of one token. */
    public const int TOUCH_INTERVAL = 60;

    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
        private Clock $clock,
    ) {}

    public function authenticate(ServerRequestInterface $request): AuthenticationResult
    {
        $bearers = [];
        foreach ($request->getHeader('Authorization') as $header) {
            if (preg_match('/\ABearer(?:[ \t]+(.*))?\z/is', ltrim($header), $m) === 1) {
                $bearers[] = trim($m[1] ?? '');
            }
        }
        if ($bearers === []) {
            return AuthenticationResult::anonymous();
        }
        if (count($bearers) !== 1 || !TokenSecret::isWellFormed($bearers[0])) {
            return AuthenticationResult::failed(IdentityErrorCode::TokenInvalid);
        }
        $hash = TokenSecret::hash($bearers[0]);
        $now = $this->clock->now();

        $principal = $this->transactions->run(function (Connection $connection) use ($hash, $now): ?Principal {
            $repositories = $this->repositories->create($connection);
            $token = $repositories->tokens->findByTokenHash($hash);
            if ($token === null || !$token->isUsableAt($now)) {
                return null;
            }
            $user = $repositories->users->find($token->userId);
            if ($user === null || !$user->isActive()) {
                return null;
            }
            $repositories->tokens->touchLastUsed($token->id, $now, self::TOUCH_INTERVAL);

            return new Principal(
                PrincipalKind::Token,
                $user->id,
                $user->username->value,
                $user->displayName,
                $token->id->toString(),
                $token->createdAt,
                true,
                null,
                $token->permissions,
            );
        });

        return $principal === null ? AuthenticationResult::failed(IdentityErrorCode::TokenInvalid) : AuthenticationResult::authenticated($principal);
    }
}
