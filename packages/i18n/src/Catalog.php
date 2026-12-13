<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

use ChartaVacua\Kernel\Module\ModuleId;

/**
 * One parsed catalog file: the messages of one owner in one locale.
 *
 * Built by {@see CatalogParser}, which validates keys and pattern syntax.
 * Message keys that consist only of digits are integers in the PHP array.
 */
final readonly class Catalog
{
    /**
     * @param string $owner module ID that owns the messages
     * @param array<array-key, string> $messages key to ICU MessageFormat pattern
     *
     * @throws \InvalidArgumentException when the owner is not a valid module ID
     */
    public function __construct(
        public string $owner,
        public LocaleTag $locale,
        public array $messages,
    ) {
        if (ModuleId::tryFrom($owner) === null) {
            throw new \InvalidArgumentException('Invalid catalog owner.');
        }
    }
}
