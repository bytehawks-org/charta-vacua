<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use ChartaVacua\I18n\LocaleNegotiator;
use ChartaVacua\I18n\LocaleTag;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Negotiates the locale from `Accept-Language` (ADR-021 section 4), builds the
 * {@see RequestContext} (needs the correlation attribute, so it runs after
 * {@see CorrelationIdMiddleware}), stores it as request attribute and in the
 * optional holder, and sets `Content-Language` and `Vary: Accept-Language` on
 * the response. It runs outside {@see ErrorMiddleware}, so error responses
 * carry both too.
 */
final class LocaleMiddleware implements MiddlewareInterface
{
    /**
     * @param list<LocaleTag> $supported
     */
    public function __construct(
        private readonly array $supported,
        private readonly LocaleTag $default,
        private readonly ?RequestContextHolder $holder = null,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $id = $request->getAttribute(CorrelationIdMiddleware::ATTRIBUTE);
        if (!is_string($id)) {
            throw new \LogicException('LocaleMiddleware must run after CorrelationIdMiddleware.');
        }
        $locale = LocaleNegotiator::fromAcceptLanguage($request->getHeaderLine('Accept-Language'), $this->supported, $this->default);
        $context = new RequestContext($id, $locale);
        $this->holder?->set($context);

        return $handler->handle($request->withAttribute(RequestContext::class, $context))
            ->withHeader('Content-Language', $locale->value)
            ->withAddedHeader('Vary', 'Accept-Language');
    }
}
