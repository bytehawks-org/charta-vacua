<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Auth\PrincipalAccessor;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Authz\Authorizer;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\Presentation\Http\AuthProblems;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * One of the five API documentation resources (THREAT-MODEL TM-14): the deployment OpenAPI document, the Swagger UI page
 * and its three scripts and styles. All five share one rule.
 *
 *  - Protected (default): the caller needs `core.api_docs.read`. No principal gives 401. A denial is audited and gives
 *    403, through the same path as `GET /api/v1/audit`.
 *  - Public (`http.api_docs.public` is true): no permission check. The authentication middleware has already let anonymous
 *    callers through for these literal operations; a valid credential is still authenticated as usual.
 *
 * The files come from the fixed list of {@see ApiDocsResource}; no request value selects a file.
 */
final class ApiDocsHandler implements RequestHandlerInterface
{
    public const string PERMISSION = 'core.api_docs.read';

    /**
     * @param \Closure(): string $document returns the deployment document text (built once per process)
     * @param string $assetsDir absolute path of `packages/core/assets`
     */
    public function __construct(
        private readonly ApiDocsResource $resource,
        private readonly bool $public,
        private readonly Authorizer $authorizer,
        private readonly AuditRecorder $audit,
        private readonly \Closure $document,
        private readonly string $assetsDir,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->public) {
            $principal = PrincipalAccessor::fromRequest($request) ?? throw new HttpProblem(401, IdentityErrorCode::AuthRequired, 'Authentication is required.');
            try {
                $this->authorizer->authorize($principal, self::PERMISSION);
            } catch (AccessDenied $denied) {
                $this->audit->denied($principal, $denied);

                throw AuthProblems::from($denied) ?? $denied;
            }
        }

        $response = $this->responses->createResponse(200)
            ->withHeader('Content-Type', $this->resource->contentType())
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'no-referrer');
        if ($this->resource->isAsset()) {
            $response = $response->withHeader('Cache-Control', $this->public ? 'public, max-age=86400' : 'private, max-age=86400');
        } else {
            $response = $response->withHeader('Cache-Control', $this->public ? 'public, max-age=300' : 'no-store');
        }
        if ($this->resource === ApiDocsResource::Page) {
            $response = $response->withHeader('Content-Security-Policy', ApiDocsResource::PAGE_CSP);
        }

        return $response->withBody($this->body());
    }

    private function body(): \Psr\Http\Message\StreamInterface
    {
        $file = $this->resource->assetFile();
        if ($file !== null) {
            return $this->streams->createStreamFromFile($this->assetsDir . '/' . $file);
        }

        return $this->streams->createStream($this->resource === ApiDocsResource::Page ? ApiDocsResource::PAGE_HTML : ($this->document)());
    }
}
