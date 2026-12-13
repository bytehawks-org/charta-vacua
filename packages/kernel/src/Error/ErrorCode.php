<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Error;

/**
 * Marker for stable, language-independent error codes.
 *
 * Implemented only by string-backed enums. Codes are lowercase, dot-separated
 * and namespaced by owner (for example `kernel.config.missing_required`). They
 * are never translated; i18n catalogs use them as keys (ADR-015).
 */
interface ErrorCode extends \BackedEnum {}
