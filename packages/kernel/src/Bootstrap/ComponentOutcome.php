<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Bootstrap;

/**
 * What happened to a component during one boot.
 */
enum ComponentOutcome: string
{
    /** Registered and booted. */
    case Loaded = 'loaded';
    /** Not loaded in this boot because a dependency is missing or failed; its state did not change. */
    case Suspended = 'suspended';
    /** Register or boot raised an error; the state is now Failed. */
    case Failed = 'failed';
    /** Requirements no longer match; the state is now Incompatible. */
    case Incompatible = 'incompatible';
    /** State is not Enabled, so the component is not loaded. */
    case Inactive = 'inactive';
    /** The manifest is invalid or claims a core ID. */
    case Rejected = 'rejected';
}
