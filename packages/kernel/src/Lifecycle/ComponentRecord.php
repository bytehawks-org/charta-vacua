<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Lifecycle;

/**
 * One persisted component state with the reason code of the last change.
 */
final readonly class ComponentRecord
{
    /**
     * @param string|null $reasonCode stable error code value (for example `kernel.lifecycle.boot_failed`); never a message
     */
    public function __construct(
        public string $id,
        public ComponentState $state,
        public ?string $reasonCode,
        public \DateTimeImmutable $changedAt,
    ) {}
}
