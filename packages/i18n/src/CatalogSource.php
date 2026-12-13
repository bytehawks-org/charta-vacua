<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * Port: where the catalog directories are. A directory holds `<locale>.json` files.
 */
interface CatalogSource
{
    /**
     * @return array<string, string> owner module ID => directory
     */
    public function catalogDirectories(): array;
}
