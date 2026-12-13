<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\I18n\LocaleTag;

/**
 * Validated kernel settings, ready for the composition root.
 */
final readonly class Settings
{
    /**
     * @param string $stateDir absolute path of the state directory
     * @param list<LocaleTag> $supportedLocales
     */
    public function __construct(
        public string $stateDir,
        public int $markerTtl,
        public LocaleTag $defaultLocale,
        public array $supportedLocales,
        public int $maxBodyBytes,
    ) {}
}
