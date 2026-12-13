<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use ChartaVacua\I18n\LocaleTag;

/**
 * Typed, immutable per-request data (ADR-022 section 2). It is a request
 * attribute under the key `RequestContext::class` and, through
 * {@see RequestContextHolder}, a request-scoped service.
 */
final readonly class RequestContext
{
    /**
     * @param object|null $principal the authenticated principal; always null until M2 defines the type
     */
    public function __construct(
        public string $correlationId,
        public LocaleTag $locale,
        public ?object $principal = null,
    ) {}
}
