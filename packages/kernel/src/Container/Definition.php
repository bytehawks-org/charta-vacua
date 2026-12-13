<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Container;

/**
 * One validated service definition. The owner is a module ID such as
 * `charta/core`; it lets the kernel withdraw a failed module's services.
 */
final readonly class Definition
{
    /**
     * The factory is a plain Closure on purpose: PHP cannot enforce its return
     * type, so the container checks the result at runtime.
     */
    public function __construct(
        public string $owner,
        public Scope $scope,
        public \Closure $factory,
    ) {}
}
