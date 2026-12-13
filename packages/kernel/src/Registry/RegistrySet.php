<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Registry;

/**
 * Named registries (routes, listeners, catalog paths, ...).
 *
 * The kernel or the composition root defines the names before registration.
 * An entry key is stored as `<moduleId>:<key>`, so keys are namespaced by the
 * contributing module. A collision is rejected, never overwritten. After
 * {@see freeze()} nothing can be added; only {@see deactivateOwner()} removes
 * the entries of a module that failed later.
 *
 * Not thread-safe; one instance per PHP process.
 */
final class RegistrySet
{
    public const string NAME_PATTERN = '/\A[a-z0-9]+(?:[._-][a-z0-9]+)*\z/D';
    public const string KEY_PATTERN = '/\A[A-Za-z0-9._\/@+-]{1,128}\z/D';

    /** @var array<string, array<string, array{owner: string, value: mixed}>> registry => full key => entry */
    private array $registries = [];
    private bool $frozen = false;

    /**
     * @throws RegistryException on an invalid or duplicate name, or after freeze
     */
    public function define(string $name): void
    {
        if ($this->frozen) {
            throw new RegistryException(RegistryErrorCode::Frozen, 'Registries are frozen.');
        }
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new RegistryException(RegistryErrorCode::InvalidName, 'Invalid registry name.');
        }
        if (isset($this->registries[$name])) {
            throw new RegistryException(RegistryErrorCode::AlreadyDefined, sprintf('Registry "%s" is already defined.', $name), ['registry' => $name]);
        }
        $this->registries[$name] = [];
    }

    public function has(string $name): bool
    {
        return isset($this->registries[$name]);
    }

    public function freeze(): void
    {
        $this->frozen = true;
    }

    public function isFrozen(): bool
    {
        return $this->frozen;
    }

    /**
     * Checks a staged set without changing anything.
     *
     * @param list<Contribution> $contributions
     *
     * @throws RegistryException when the set is not addable as a whole
     */
    public function assertAddable(string $owner, array $contributions): void
    {
        if ($this->frozen) {
            throw new RegistryException(RegistryErrorCode::Frozen, 'Registries are frozen.');
        }
        $seen = [];
        foreach ($contributions as $contribution) {
            if (!isset($this->registries[$contribution->registry])) {
                throw new RegistryException(RegistryErrorCode::Unknown, sprintf('Registry "%s" is not defined.', $contribution->registry), ['registry' => $contribution->registry]);
            }
            self::assertKey($contribution->key);
            $full = self::fullKey($owner, $contribution->key);
            if (isset($this->registries[$contribution->registry][$full]) || isset($seen[$contribution->registry][$full])) {
                throw new RegistryException(
                    RegistryErrorCode::Collision,
                    sprintf('Key "%s" is already contributed to registry "%s".', $full, $contribution->registry),
                    ['registry' => $contribution->registry, 'owner' => $owner],
                );
            }
            $seen[$contribution->registry][$full] = true;
        }
    }

    /**
     * Adds a staged set atomically: all entries or none.
     *
     * @param list<Contribution> $contributions
     *
     * @throws RegistryException see {@see assertAddable()}
     */
    public function addAll(string $owner, array $contributions): void
    {
        $this->assertAddable($owner, $contributions);
        foreach ($contributions as $contribution) {
            $this->registries[$contribution->registry][self::fullKey($owner, $contribution->key)] = [
                'owner' => $owner,
                'value' => $contribution->value,
            ];
        }
    }

    /**
     * Entries of active owners, in contribution order.
     *
     * @return array<string, mixed> full key (`<moduleId>:<key>`) => value
     *
     * @throws RegistryException for an unknown registry
     */
    public function entries(string $name): array
    {
        if (!isset($this->registries[$name])) {
            throw new RegistryException(RegistryErrorCode::Unknown, sprintf('Registry "%s" is not defined.', $name), ['registry' => $name]);
        }

        return array_map(static fn(array $entry): mixed => $entry['value'], $this->registries[$name]);
    }

    /**
     * Removes every entry of one owner (module failed after freeze).
     */
    public function deactivateOwner(string $owner): void
    {
        foreach ($this->registries as $name => $entries) {
            foreach ($entries as $full => $entry) {
                if ($entry['owner'] === $owner) {
                    unset($this->registries[$name][$full]);
                }
            }
        }
    }

    /**
     * @throws RegistryException for a key that does not match {@see KEY_PATTERN}
     */
    public static function assertKey(string $key): void
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new RegistryException(RegistryErrorCode::InvalidKey, 'Invalid registry key.');
        }
    }

    private static function fullKey(string $owner, string $key): string
    {
        return $owner . ':' . $key;
    }
}
