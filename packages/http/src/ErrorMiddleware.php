<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\Translator;
use ChartaVacua\Kernel\Error\ErrorCode;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Maps failures to RFC 9457 `application/problem+json` (ADR-022 section 3).
 *
 * An {@see HttpProblem} keeps its status, code, field errors and headers. Any
 * other `\Throwable` becomes 500 `http.internal_error`. The body holds `type`
 * (`about:blank`), `title` (localized from the key derived from the code), `status`, `code`,
 * `correlationId` and optional `errors[{field, code}]`. It never holds an
 * exception message, trace, path, SQL or submitted value. The original
 * throwable of a 500 goes to the optional `$onUnhandled` callback (for the
 * log); a failure of that callback is swallowed because the client response
 * must still be sent.
 *
 * It must sit inside {@see LocaleMiddleware} so the context exists. If a
 * translator or JSON failure occurs while rendering, a fixed English body is
 * used.
 */
final class ErrorMiddleware implements MiddlewareInterface
{
    /**
     * @param \Closure(\Throwable, string): void|null $onUnhandled receives the throwable and the correlation ID
     */
    public function __construct(
        private readonly Translator $translator,
        private readonly LocaleTag $defaultLocale,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        private readonly ?\Closure $onUnhandled = null,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (HttpProblem $problem) {
            return $this->render($request, $problem->status, $problem->errorCode(), $problem->errors, $problem->headers);
        } catch (\Throwable $e) {
            $this->report($e, $request);

            return $this->render($request, 500, HttpErrorCode::InternalError, [], []);
        }
    }

    /**
     * @param list<FieldError> $errors
     * @param array<string, string> $headers
     */
    private function render(ServerRequestInterface $request, int $status, ErrorCode $code, array $errors, array $headers): ResponseInterface
    {
        $context = $request->getAttribute(RequestContext::class);
        $locale = $context instanceof RequestContext ? $context->locale : $this->defaultLocale;
        $id = $context instanceof RequestContext ? $context->correlationId : $request->getAttribute(CorrelationIdMiddleware::ATTRIBUTE);

        try {
            $title = $this->translator->translateError($code, [], $locale);
        } catch (\Throwable) {
            $title = (string) $code->value;
        }
        $body = [
            'type' => 'about:blank',
            'title' => $title,
            'status' => $status,
            'code' => $code->value,
            'correlationId' => is_string($id) ? $id : null,
        ];
        if ($errors !== []) {
            $body['errors'] = array_map(static fn(FieldError $e): array => ['field' => $e->field, 'code' => $e->codeValue()], $errors);
        }

        try {
            $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $response = $this->responses->createResponse($status);
            foreach ($headers as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        } catch (\Throwable) {
            $status = 500;
            $json = '{"type":"about:blank","title":"Internal Server Error","status":500,"code":"http.internal_error"}';
            $response = $this->responses->createResponse(500);
        }

        return $response
            ->withHeader('Content-Type', 'application/problem+json')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->streams->createStream($json));
    }

    private function report(\Throwable $e, ServerRequestInterface $request): void
    {
        if ($this->onUnhandled === null) {
            return;
        }
        $id = $request->getAttribute(CorrelationIdMiddleware::ATTRIBUTE);
        try {
            ($this->onUnhandled)($e, is_string($id) ? $id : '');
        } catch (\Throwable) {
            // The log must not turn a 500 into a failed response.
        }
    }
}
