<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Container;

/**
 * Mutable registration phase. {@see build()} produces the frozen container.
 *
 * Every method takes the owner (module ID) first. Duplicate IDs are rejected,
 * never overwritten.
 */
final class ContainerBuilder
{
    /** @var array<string, Definition> */
    private array $definitions = [];

    /** @param \Closure $factory receives a {@see ServiceResolver}, must return an object */
    public function singleton(string $owner, string $id, \Closure $factory): void
    {
        $this->addAll([$id => new Definition($owner, Scope::Singleton, $factory)]);
    }

    /** @param \Closure $factory receives a {@see ServiceResolver}, must return an object */
    public function requestScoped(string $owner, string $id, \Closure $factory): void
    {
        $this->addAll([$id => new Definition($owner, Scope::Request, $factory)]);
    }

    /** @param \Closure $factory receives a {@see ServiceResolver}, must return an object */
    public function transient(string $owner, string $id, \Closure $factory): void
    {
        $this->addAll([$id => new Definition($owner, Scope::Transient, $factory)]);
    }

    public function has(string $id): bool
    {
        return isset($this->definitions[$id]);
    }

    /**
     * Adds a set of definitions atomically (for per-module staging buffers):
     * all IDs are checked first, and nothing is added on any failure.
     *
     * @param array<string, Definition> $definitions
     * @throws ContainerException on an empty ID or a collision
     */
    public function addAll(array $definitions): void
    {
        foreach ($definitions as $id => $definition) {
            if ($id === '' || $definition->owner === '') {
                throw new ContainerException(
                    ContainerErrorCode::InvalidServiceId,
                    'Service ID and owner must not be empty.',
                );
            }
            if (isset($this->definitions[$id])) {
                throw new ContainerException(
                    ContainerErrorCode::DuplicateService,
                    sprintf('Service "%s" is already registered by "%s".', $id, $this->definitions[$id]->owner),
                    ['id' => $id],
                );
            }
        }
        $this->definitions += $definitions;
    }

    public function build(): Container
    {
        return new Container($this->definitions);
    }
}
