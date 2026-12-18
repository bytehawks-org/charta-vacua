<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Mfa;

use ChartaVacua\Database\Uuid;

/**
 * A recovery code as stored: an ID and the password hash of the code. The code itself is never stored.
 */
final readonly class StoredRecoveryCode
{
    public function __construct(
        public Uuid $id,
        #[\SensitiveParameter]
        public string $hash,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['id' => $this->id->toString(), 'hash' => '***'];
    }
}
