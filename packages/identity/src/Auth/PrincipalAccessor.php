<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Auth;

use ChartaVacua\Http\RequestContext;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Typed access to the principal that {@see AuthenticationMiddleware} stores in {@see RequestContext::$principal}.
 * Other modules use it instead of casting the `object` themselves.
 */
final class PrincipalAccessor
{
    private function __construct() {}

    public static function fromContext(RequestContext $context): ?Principal
    {
        return $context->principal instanceof Principal ? $context->principal : null;
    }

    public static function fromRequest(ServerRequestInterface $request): ?Principal
    {
        $context = $request->getAttribute(RequestContext::class);

        return $context instanceof RequestContext ? self::fromContext($context) : null;
    }
}
