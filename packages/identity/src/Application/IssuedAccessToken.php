<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

use ChartaVacua\Identity\Domain\Token\AccessToken;

/**
 * A newly created token: the metadata and the token string, which exists only here and is shown once.
 */
final readonly class IssuedAccessToken
{
    public function __construct(public AccessToken $token, #[\SensitiveParameter] private string $value) {}

    /** The full token string (`cvpat_...`). */
    public function value(): string
    {
        return $this->value;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['id' => $this->token->id->toString(), 'value' => '***'];
    }
}
