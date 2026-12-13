<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * Hook for i18n problems that must not break rendering: a missing message, a
 * formatting failure, a rejected catalog path. The report carries codes and
 * names only; it never carries message arguments or patterns.
 */
interface MissingMessageReporter
{
    /**
     * @param string|null $key message key, when the problem concerns one
     * @param string|null $locale locale tag, when the problem concerns one
     */
    public function report(I18nErrorCode $code, string $owner, ?string $key = null, ?string $locale = null): void;
}
