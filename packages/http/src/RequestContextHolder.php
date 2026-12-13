<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

/**
 * Request-scoped holder of the {@see RequestContext}, for services that cannot
 * receive the PSR-7 request. The composition root registers it with the
 * container's request scope (`requestScoped`), so `resetRequestScope()` drops
 * the instance between requests in a long-running process.
 */
final class RequestContextHolder
{
    private ?RequestContext $context = null;

    public function set(RequestContext $context): void
    {
        $this->context = $context;
    }

    public function has(): bool
    {
        return $this->context !== null;
    }

    /**
     * @throws \LogicException when no request is being handled
     */
    public function get(): RequestContext
    {
        return $this->context ?? throw new \LogicException('No request context is set.');
    }
}
