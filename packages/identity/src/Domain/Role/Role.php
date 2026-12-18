<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Role;

/**
 * A role with the permission strings that it lists (ADR-026 section 2). The list is stored data: it may name
 * permissions that no active module declares; those are inactive and never granted.
 */
final readonly class Role
{
    /** Key of the built-in administrator role: the last active holder of it is protected (ADR-026). */
    public const string ADMIN = 'admin';

    public const string KEY_PATTERN = '/\A[a-z][a-z0-9_]{1,63}\z/D';

    /**
     * @param list<string> $permissions sorted
     */
    public function __construct(
        public string $key,
        public string $labelKey,
        public bool $builtin,
        public array $permissions,
    ) {}

    public static function isValidKey(string $key): bool
    {
        return preg_match(self::KEY_PATTERN, $key) === 1;
    }
}
