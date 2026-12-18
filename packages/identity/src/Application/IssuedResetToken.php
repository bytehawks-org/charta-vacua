<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

/**
 * A freshly issued reset token. The raw value exists only here and is shown once;
 * the database holds its hash.
 */
final readonly class IssuedResetToken
{
    public function __construct(
        #[\SensitiveParameter]
        public string $token,
        public \DateTimeImmutable $expiresAt,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['token' => '***', 'expiresAt' => $this->expiresAt->format(\DATE_ATOM)];
    }
}
