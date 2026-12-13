<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * One cross-catalog problem found by {@see CatalogSetValidator}. It names
 * the owner, the locale and the key, never a pattern text.
 */
final readonly class CatalogIssue
{
    /**
     * @param string|null $key message key; null when the issue concerns the whole catalog
     */
    public function __construct(
        public I18nErrorCode $code,
        public string $owner,
        public string $locale,
        public ?string $key = null,
    ) {}
}
