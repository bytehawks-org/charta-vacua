<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Error;

/**
 * Marker for stable, language-independent error codes.
 *
 * Implemented only by string-backed enums. Codes are lowercase, dot-separated
 * and namespaced by owner (for example `kernel.config.missing_required`). They
 * are never translated; i18n catalogs use them as keys (ADR-015, ADR-021).
 */
interface ErrorCode extends \BackedEnum
{
    /**
     * Module ID that owns the code (for example `charta/core`).
     *
     * The message of a code lives in the catalog of its owner, under the key
     * `<module>.<component>.error.<id>`, derived by MessageKey::forError (ADR-021 revision 2).
     */
    public function owner(): string;
}
