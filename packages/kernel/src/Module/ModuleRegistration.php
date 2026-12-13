<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

use ChartaVacua\Kernel\Container\ContainerErrorCode;
use ChartaVacua\Kernel\Container\ContainerException;
use ChartaVacua\Kernel\Container\Definition;
use ChartaVacua\Kernel\Container\Scope;
use ChartaVacua\Kernel\Registry\Contribution;
use ChartaVacua\Kernel\Registry\RegistrySet;

/**
 * Staging buffer of one module (ADR-020 section 3).
 *
 * The kernel creates it with the module ID as owner and merges it into the
 * container and the registries only if `register()` returns normally and the
 * whole buffer is addable. Discarding the buffer is the rollback.
 *
 * Input is checked when it is declared, so a bad call fails inside `register()`.
 */
final class ModuleRegistration
{
    /** @var array<string, Definition> */
    private array $definitions = [];

    /** @var list<Contribution> */
    private array $contributions = [];

    public function __construct(private readonly string $owner) {}

    /** @param \Closure $factory receives a {@see \ChartaVacua\Kernel\Container\ServiceResolver}, must return an object */
    public function singleton(string $id, \Closure $factory): void
    {
        $this->define($id, Scope::Singleton, $factory);
    }

    /** @param \Closure $factory receives a {@see \ChartaVacua\Kernel\Container\ServiceResolver}, must return an object */
    public function requestScoped(string $id, \Closure $factory): void
    {
        $this->define($id, Scope::Request, $factory);
    }

    /** @param \Closure $factory receives a {@see \ChartaVacua\Kernel\Container\ServiceResolver}, must return an object */
    public function transient(string $id, \Closure $factory): void
    {
        $this->define($id, Scope::Transient, $factory);
    }

    /**
     * Stages an entry for a registry defined by the kernel. The kernel stores it
     * under `<moduleId>:<key>`.
     *
     * @throws \ChartaVacua\Kernel\Registry\RegistryException for an invalid key
     */
    public function contribute(string $registry, string $key, mixed $value): void
    {
        RegistrySet::assertKey($key);
        $this->contributions[] = new Contribution($registry, $key, $value);
    }

    /**
     * @internal read by the kernel when it merges the buffer
     *
     * @return array<string, Definition>
     */
    public function definitions(): array
    {
        return $this->definitions;
    }

    /**
     * @internal read by the kernel when it merges the buffer
     *
     * @return list<Contribution>
     */
    public function contributions(): array
    {
        return $this->contributions;
    }

    private function define(string $id, Scope $scope, \Closure $factory): void
    {
        if ($id === '') {
            throw new ContainerException(ContainerErrorCode::InvalidServiceId, 'Service ID must not be empty.');
        }
        if (isset($this->definitions[$id])) {
            throw new ContainerException(ContainerErrorCode::DuplicateService, sprintf('Service "%s" is declared twice by the same module.', $id), ['id' => $id]);
        }
        $this->definitions[$id] = new Definition($this->owner, $scope, $factory);
    }
}
