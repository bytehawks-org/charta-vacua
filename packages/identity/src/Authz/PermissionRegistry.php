<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Authz;

use ChartaVacua\I18n\MessageKey;
use ChartaVacua\Kernel\Registry\RegistrySet;

/**
 * The permissions of the active modules (ADR-026 section 1), built once from the frozen `auth.permissions` registry.
 *
 * A module contributes `contribute('auth.permissions', '<permission>', PermissionDefinition)`. The registry holds
 * entries of active modules only, so a permission of a disabled or failed module is not here and is never granted,
 * even when a role lists it.
 *
 * A bad contribution never breaks the application (GR-012). It is skipped and reported to `$onRejected` with
 * the full registry key and a reason, like a rejected route: a value that is not a {@see PermissionDefinition}, a
 * definition whose owner differs from the contributing module, a permission whose first segment is not the module
 * segment of the owner, a key that differs from the permission, or a duplicate. The first definition wins
 * (contribution order is boot order, so a core module wins).
 */
final class PermissionRegistry
{
    public const string REGISTRY = 'auth.permissions';

    /** @param array<string, PermissionDefinition> $definitions permission => definition */
    private function __construct(private readonly array $definitions) {}

    /** Defines the registry. Call it before the kernel registers modules. */
    public static function define(RegistrySet $registries): void
    {
        $registries->define(self::REGISTRY);
    }

    /**
     * @param \Closure(string, string): void|null $onRejected receives the full registry key and a reason (`invalid`, `owner`, `segment`, `key`, `duplicate`)
     */
    public static function build(RegistrySet $registries, ?\Closure $onRejected = null): self
    {
        $definitions = [];
        foreach ($registries->entries(self::REGISTRY) as $fullKey => $value) {
            $colon = (int) strpos($fullKey, ':');
            $owner = substr($fullKey, 0, $colon);
            $key = substr($fullKey, $colon + 1);
            if (!$value instanceof PermissionDefinition) {
                $onRejected?->__invoke($fullKey, 'invalid');
                continue;
            }
            $reason = match (true) {
                $value->owner !== $owner => 'owner',
                $value->moduleSegment() !== MessageKey::moduleSegment($owner) => 'segment',
                $value->permission !== $key => 'key',
                isset($definitions[$value->permission]) => 'duplicate',
                default => null,
            };
            if ($reason !== null) {
                $onRejected?->__invoke($fullKey, $reason);
                continue;
            }
            $definitions[$value->permission] = $value;
        }

        return new self($definitions);
    }

    /**
     * @param list<PermissionDefinition> $definitions already validated definitions (tests and tools)
     */
    public static function of(array $definitions): self
    {
        $map = [];
        foreach ($definitions as $definition) {
            $map[$definition->permission] = $definition;
        }

        return new self($map);
    }

    public function isActive(string $permission): bool
    {
        return isset($this->definitions[$permission]);
    }

    public function get(string $permission): ?PermissionDefinition
    {
        return $this->definitions[$permission] ?? null;
    }

    /**
     * @return list<string> the active permissions, sorted
     */
    public function permissions(): array
    {
        $all = array_keys($this->definitions);
        sort($all);

        return $all;
    }
}
