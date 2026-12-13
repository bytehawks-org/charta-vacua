<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * One catalog file problem: a code and a key name. Never a pattern text.
 */
final readonly class CatalogViolation
{
    /**
     * @param string $key top-level key, message key, or `$` for the document
     */
    public function __construct(
        public I18nErrorCode $code,
        public string $key,
    ) {}
}
