<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Auth;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Application\IdentityRepositoryFactory;
use ChartaVacua\Identity\Application\SessionService;
use ChartaVacua\Identity\Domain\Session\SessionState;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\Presentation\Http\SessionCookie;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Authenticates a request by the session cookie `__Host-charta_session` (ADR-025 section 3).
 *
 * No cookie, or a cookie that matches no session: anonymous. An expired session (idle or absolute): failure
 * `identity.session.expired`; its row is deleted. A session whose user is gone or disabled: the session is deleted and the
 * request is anonymous. The user is read on every request, so a disabled user loses access at once.
 */
final readonly class SessionAuthenticator implements Authenticator
{
    public function __construct(
        private SessionService $sessions,
        private TransactionManager $transactions,
        private IdentityRepositoryFactory $repositories,
    ) {}

    public function authenticate(ServerRequestInterface $request): AuthenticationResult
    {
        $token = SessionCookie::read($request);
        if ($token === null) {
            return AuthenticationResult::anonymous();
        }
        $lookup = $this->sessions->validate($token);
        if ($lookup->expired) {
            return AuthenticationResult::failed(IdentityErrorCode::SessionExpired);
        }
        $session = $lookup->session;
        if ($session === null) {
            return AuthenticationResult::anonymous();
        }

        $user = $this->transactions->run(fn(Connection $connection) => $this->repositories->create($connection)->users->find($session->userId));
        if ($user === null || !$user->isActive()) {
            $this->sessions->end($session->id);

            return AuthenticationResult::anonymous();
        }

        return AuthenticationResult::authenticated(new Principal(
            PrincipalKind::User,
            $user->id,
            $user->username->value,
            $user->displayName,
            $session->id->toString(),
            $session->authenticatedAt,
            $session->state === SessionState::Active,
            $session->csrfText(),
        ));
    }
}
