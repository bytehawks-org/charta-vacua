<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\Content\ContentSettings;
use ChartaVacua\Database\DatabaseSettings;
use ChartaVacua\I18n\LocaleTag;

/**
 * Validated kernel settings, ready for the composition root.
 */
final readonly class Settings
{
    /**
     * @param string $stateDir absolute path of the state directory
     * @param list<LocaleTag> $supportedLocales
     * @param DatabaseSettings $database not validated for a connection yet: see {@see DatabaseSettings::assertConnectable()}
     * @param ContentSettings $content validated content locale settings
     * @param bool $apiUnauthenticatedLocal exposure guard: when false, every `/api/` route answers 403 (`http.api.unauthenticated_local`)
     */
    public function __construct(
        public string $stateDir,
        public int $markerTtl,
        public LocaleTag $defaultLocale,
        public array $supportedLocales,
        public int $maxBodyBytes,
        public DatabaseSettings $database,
        public ContentSettings $content,
        public bool $apiUnauthenticatedLocal = false,
    ) {}
}
