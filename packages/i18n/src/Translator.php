<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Translates messages of an owner (ADR-021). The result is plain text: the
 * caller escapes it for its output context (HTML, JSON, terminal).
 */
interface Translator
{
    /**
     * Never throws for a missing key or a formatting error: it returns the key.
     *
     * @param array<string, scalar|\DateTimeInterface> $args named ICU arguments
     * @param LocaleTag|null $locale requested locale; null means the default locale
     */
    public function translate(string $owner, string $key, array $args = [], ?LocaleTag $locale = null): string;

    /**
     * Message of the derived key `<module>.<component>.error.<id>` (ADR-021 revision 2) in the catalog of the code's owner. When it is
     * missing, returns the code value.
     *
     * @param array<string, scalar|\DateTimeInterface> $args
     */
    public function translateError(ErrorCode $code, array $args = [], ?LocaleTag $locale = null): string;
}
