<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Container;

use Psr\Container\NotFoundExceptionInterface;

/**
 * Raised when a service ID is unknown (or its owner was deactivated).
 */
final class NotFound extends ContainerException implements NotFoundExceptionInterface
{
    public function __construct(string $id)
    {
        parent::__construct(
            ContainerErrorCode::NotFound,
            sprintf('Service "%s" is not registered.', $id),
            ['id' => $id],
        );
    }
}
