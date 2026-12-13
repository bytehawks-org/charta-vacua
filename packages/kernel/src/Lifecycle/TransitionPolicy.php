<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Lifecycle;

/**
 * Allowed state transitions, exactly as the ADR-003 diagram.
 *
 * A component without a record can only enter {@see ComponentState::Discovered}.
 * Upgrade is not a state and is not modelled here.
 */
final class TransitionPolicy
{
    /** @var array<string, list<ComponentState>> from-state value => allowed target states */
    private const array ALLOWED = [
        'discovered' => [ComponentState::Validated, ComponentState::Rejected],
        'rejected' => [ComponentState::Discovered],
        'validated' => [ComponentState::Installed, ComponentState::Failed],
        'installed' => [ComponentState::Enabled, ComponentState::Uninstalled],
        'enabled' => [ComponentState::Disabled, ComponentState::Incompatible, ComponentState::Failed],
        'disabled' => [ComponentState::Enabled, ComponentState::Uninstalled],
        'incompatible' => [ComponentState::Enabled, ComponentState::Disabled],
        'failed' => [ComponentState::Disabled, ComponentState::Enabled],
        'uninstalled' => [ComponentState::Installed],
    ];

    /**
     * @param ComponentState|null $from null when the component has no record yet
     */
    public static function allows(?ComponentState $from, ComponentState $to): bool
    {
        if ($from === null) {
            return $to === ComponentState::Discovered;
        }

        return in_array($to, self::ALLOWED[$from->value], true);
    }

    /**
     * @return list<ComponentState>
     */
    public static function targetsOf(ComponentState $from): array
    {
        return self::ALLOWED[$from->value];
    }

    private function __construct() {}
}
