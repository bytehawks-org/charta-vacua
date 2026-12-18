<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Session;

/**
 * A new session and its raw token. The raw token exists only here and in the
 * `Set-Cookie` header built from it; the database holds its hash.
 */
final readonly class IssuedSession
{
    public function __construct(
        public Session $session,
        #[\SensitiveParameter]
        private string $token,
    ) {}

    /** The raw session token (base64url, 43 characters). Give it to the cookie only. */
    public function token(): string
    {
        return $this->token;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['session' => $this->session, 'token' => '***'];
    }
}
