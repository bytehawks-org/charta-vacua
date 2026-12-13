<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Container;

/**
 * The only view of the container that factories receive.
 */
interface ServiceResolver
{
    /**
     * @throws NotFound when the ID is unknown
     * @throws ContainerException on cycles or factory failures
     */
    public function get(string $id): object;
}
