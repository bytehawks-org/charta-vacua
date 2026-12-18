<?php

declare(strict_types=1);

namespace ChartaVacua\Identity;

use ChartaVacua\Identity\Domain\Password\PasswordHasher;
use ChartaVacua\Identity\Domain\Secret\SecretKey;
use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Configuration\Configuration;
use ChartaVacua\Kernel\Configuration\ConfigViolation;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;

/**
 * Validated settings of the identity module.
 *
 * Violations hold key names and codes only. The secret key value never
 * reaches a message.
 */
final readonly class IdentitySettings
{
    public function __construct(
        public SecretKey $secretKey,
        public PasswordHasher $hasher,
        public int $sessionIdleMinutes = 30,
        public int $sessionAbsoluteHours = 12,
        public int $tokenMaxDays = 365,
        public string $mfaIssuer = 'Charta Vacua',
        /** @var list<string> */
        public array $mfaRequiredRoles = ['admin'],
    ) {}

    /**
     * @throws InvalidConfiguration when the key is not base64 of 32 bytes, Argon2 memory is below 8 KiB per thread, the MFA issuer is empty, longer than 64 characters or holds a colon or control character, or a required role is not a valid role name
     */
    public static function fromConfiguration(Configuration $config): self
    {
        $violations = [];
        /** @var SecretKey|null $key */
        $key = null;
        try {
            $key = SecretKey::fromBase64($config->string(IdentityConfigSchema::SECRET_KEY));
        } catch (\InvalidArgumentException) {
            $violations[] = new ConfigViolation(ConfigErrorCode::NotAllowed, IdentityConfigSchema::SECRET_KEY, $config->source(IdentityConfigSchema::SECRET_KEY));
        }

        $memory = $config->int(IdentityConfigSchema::ARGON2_MEMORY_COST);
        $time = $config->int(IdentityConfigSchema::ARGON2_TIME_COST);
        $threads = $config->int(IdentityConfigSchema::ARGON2_THREADS);
        // Argon2 needs at least 8 KiB of memory per lane.
        if ($memory < 8 * $threads) {
            $violations[] = new ConfigViolation(ConfigErrorCode::OutOfRange, IdentityConfigSchema::ARGON2_MEMORY_COST, $config->source(IdentityConfigSchema::ARGON2_MEMORY_COST));
        }

        $issuer = $config->string(IdentityConfigSchema::MFA_ISSUER);
        // The issuer is the prefix of the otpauth label, which uses a colon as separator.
        if (preg_match('/\A[^:\p{Cc}]{1,64}\z/u', $issuer) !== 1) {
            $violations[] = new ConfigViolation(ConfigErrorCode::NotAllowed, IdentityConfigSchema::MFA_ISSUER, $config->source(IdentityConfigSchema::MFA_ISSUER));
        }
        $roles = $config->stringList(IdentityConfigSchema::MFA_REQUIRED_ROLES);
        $validRoles = count($roles) <= 32;
        foreach ($roles as $role) {
            $validRoles = $validRoles && preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/D', $role) === 1;
        }
        if (!$validRoles) {
            $violations[] = new ConfigViolation(ConfigErrorCode::NotAllowed, IdentityConfigSchema::MFA_REQUIRED_ROLES, $config->source(IdentityConfigSchema::MFA_REQUIRED_ROLES));
        }

        if ($violations !== [] || $key === null) {
            throw new InvalidConfiguration($violations);
        }

        return new self(
            $key,
            new PasswordHasher($memory, $time, $threads),
            $config->int(IdentityConfigSchema::SESSION_IDLE_MINUTES),
            $config->int(IdentityConfigSchema::SESSION_ABSOLUTE_HOURS),
            $config->int(IdentityConfigSchema::TOKEN_MAX_DAYS),
            $issuer,
            $roles,
        );
    }
}
