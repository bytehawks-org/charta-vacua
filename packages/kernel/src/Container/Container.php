<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Container;

use ChartaVacua\Kernel\Lifecycle\ResetsState;
use Psr\Container\ContainerInterface;

/**
 * Frozen service container. Definitions cannot be added after construction.
 * The only mutation is {@see deactivateOwner()}.
 *
 * Not thread-safe; one instance per PHP process.
 */
final class Container implements ContainerInterface, ServiceResolver
{
    /** @var array<string, object> */
    private array $singletons = [];

    /** @var array<string, object> */
    private array $requestInstances = [];

    /** @var list<string> IDs being resolved, for cycle detection */
    private array $resolving = [];

    /**
     * @param array<string, Definition> $definitions
     */
    public function __construct(private array $definitions) {}

    public function has(string $id): bool
    {
        return isset($this->definitions[$id]);
    }

    public function ownerOf(string $id): ?string
    {
        return ($this->definitions[$id] ?? null)?->owner;
    }

    public function get(string $id): object
    {
        $definition = $this->definitions[$id] ?? throw new NotFound($id);

        if ($definition->scope === Scope::Singleton && isset($this->singletons[$id])) {
            return $this->singletons[$id];
        }
        if ($definition->scope === Scope::Request && isset($this->requestInstances[$id])) {
            return $this->requestInstances[$id];
        }

        if (in_array($id, $this->resolving, true)) {
            $chain = implode(' -> ', [...$this->resolving, $id]);
            throw new ContainerException(
                ContainerErrorCode::CircularDependency,
                sprintf('Circular dependency: %s.', $chain),
                ['id' => $id],
            );
        }

        $this->resolving[] = $id;
        try {
            $instance = $this->create($id, $definition);
        } finally {
            array_pop($this->resolving);
        }

        match ($definition->scope) {
            Scope::Singleton => $this->singletons[$id] = $instance,
            Scope::Request => $this->requestInstances[$id] = $instance,
            Scope::Transient => null,
        };

        return $instance;
    }

    /**
     * Drops request-scoped instances, then resets every instantiated singleton
     * that implements {@see ResetsState}.
     */
    public function resetRequestScope(): void
    {
        $this->requestInstances = [];
        foreach ($this->singletons as $instance) {
            if ($instance instanceof ResetsState) {
                $instance->reset();
            }
        }
    }

    /**
     * Removes the definitions of one owner and drops their instances; later
     * resolution fails with {@see NotFound}. Used when a module fails after the
     * container is frozen (ADR-003).
     *
     * Limit: an instance a caller already holds is not tracked or invalidated.
     */
    public function deactivateOwner(string $owner): void
    {
        foreach ($this->definitions as $id => $definition) {
            if ($definition->owner === $owner) {
                unset($this->definitions[$id], $this->singletons[$id], $this->requestInstances[$id]);
            }
        }
    }

    private function create(string $id, Definition $definition): object
    {
        try {
            $instance = ($definition->factory)($this);
        } catch (ContainerException $e) {
            throw $e; // Nested resolution failure keeps its own code.
        } catch (\Throwable $e) {
            // The original message is not copied: it may contain values.
            throw new ContainerException(
                ContainerErrorCode::FactoryFailed,
                sprintf('Factory of service "%s" failed (%s).', $id, $e::class),
                ['id' => $id],
                $e,
            );
        }

        if (!is_object($instance)) {
            throw new ContainerException(
                ContainerErrorCode::InvalidFactoryResult,
                sprintf('Factory of service "%s" did not return an object.', $id),
                ['id' => $id],
            );
        }

        return $instance;
    }
}
