<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\Content\ContentSettings;
use ChartaVacua\Database\DatabaseSettings;
use ChartaVacua\Http\HttpSettings;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\Identity\IdentitySettings;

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
     * @param IdentitySettings $identity validated secret key and password hashing settings
     * @param HttpSettings $http validated origin and proxy settings (`http.allowed_origins`, `http.cors.allowed_origins`, `http.trusted_proxies`)
     */
    public function __construct(
        public string $stateDir,
        public int $markerTtl,
        public LocaleTag $defaultLocale,
        public array $supportedLocales,
        public int $maxBodyBytes,
        public DatabaseSettings $database,
        public ContentSettings $content,
        public IdentitySettings $identity,
        public HttpSettings $http,
    ) {}
}
