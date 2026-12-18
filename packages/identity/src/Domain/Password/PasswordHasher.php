<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Password;

/**
 * Argon2id password hashing (ADR-025 section 2) with configured cost parameters.
 *
 * The cost parameters are stored inside every hash, so a change of
 * configuration does not break existing hashes: {@see self::needsRehash()}
 * tells the login to store a new hash (the login itself is wired in a later task).
 */
final readonly class PasswordHasher
{
    /**
     * @param int $memoryCost memory in KiB
     * @param int $timeCost number of passes
     * @param int $threads number of lanes
     */
    public function __construct(
        private int $memoryCost,
        private int $timeCost,
        private int $threads,
    ) {
        if ($memoryCost < 8 * max($threads, 1) || $timeCost < 1 || $threads < 1) {
            throw new \InvalidArgumentException('Invalid Argon2id cost parameters.');
        }
    }

    /**
     * Hashes with Argon2id and a random salt. The caller checks the policy first.
     */
    public function hash(#[\SensitiveParameter] string $password): string
    {
        return password_hash($password, \PASSWORD_ARGON2ID, $this->options());
    }

    /**
     * Constant-time verification of a password against a stored hash.
     */
    public function verify(#[\SensitiveParameter] string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    /**
     * True when the hash is not Argon2id or was made with other cost parameters.
     */
    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, \PASSWORD_ARGON2ID, $this->options());
    }

    /**
     * @return array{memory_cost: int, time_cost: int, threads: int}
     */
    private function options(): array
    {
        return ['memory_cost' => $this->memoryCost, 'time_cost' => $this->timeCost, 'threads' => $this->threads];
    }
}
