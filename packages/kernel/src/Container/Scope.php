<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Container;

/**
 * Lifetime of a service instance.
 */
enum Scope
{
    /** One instance for the lifetime of the kernel. */
    case Singleton;
    /** One instance until {@see Container::resetRequestScope()}. */
    case Request;
    /** A new instance on every resolution. */
    case Transient;
}
