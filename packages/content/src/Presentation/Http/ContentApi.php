<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Http;

use ChartaVacua\Content\Application\ContentAccess;
use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\Application\ContentView;
use ChartaVacua\Content\Application\ContentViolation;
use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Pagination\PageRequest;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Http\FieldError;
use ChartaVacua\Http\HttpErrorCode;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalAccessor;
use ChartaVacua\Kernel\Json\InvalidJson;
use ChartaVacua\Kernel\Json\StrictJsonDecoder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The operations of `/api/v1` (ADR-024 section 6). Each method is one OpenAPI
 * operation and runs the same use case as the CLI.
 *
 * Request handling order for a write: permission pre-check (403, before anything is read from the
 * request), media type (415), precondition header (428 missing, 400 malformed), strict JSON (400), body
 * schema from the OpenAPI document (422), then the use case (404, 403, 409, 412, 422), which authorizes
 * again against the item. The `ETag` of an item is its lock version in quotes; `If-Match` carries it back.
 * The principal is the one the authentication middleware stored in the request context; a request without
 * one never reaches this class on a protected route, and here it is a programming error (500).
 *
 * Failures are thrown as {@see HttpProblem} and rendered by the error middleware.
 * Authentication, CSRF and Origin checks run before routing in the authentication
 * middleware of `charta/identity` and are not part of this class.
 */
final class ContentApi
{
    public const string BASE_PATH = '/api/v1';

    /** Nesting limit of a body, as for the CLI input. */
    private const int MAX_DEPTH = 256;

    public function __construct(
        private readonly ContentUseCases $useCases,
        private readonly RequestSchemaValidator $schemas,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
    ) {}

    /** `GET /content-types` */
    public function listTypes(ServerRequestInterface $request): ResponseInterface
    {
        $actor = self::actor($request);
        $items = array_map(ContentRepresentation::type(...), $this->guard(fn() => $this->useCases->listTypes->execute($actor)));

        return $this->json(200, ['items' => $items]);
    }

    /** `GET /contents` */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $actor = self::actor($request);
        $query = $request->getQueryParams();
        $groupText = self::queryString($query, 'translationGroup');
        $group = null;
        if ($groupText !== null) {
            $group = Uuid::tryParse($groupText)
                ?? throw new HttpProblem(422, ContentErrorCode::ValidationFailed, 'Invalid translationGroup filter.', [new FieldError('translationGroup', ContentViolation::INPUT_FORMAT)]);
        }

        $paging = $this->guard(static fn(): PageRequest => self::pageRequest($query));
        $page = $this->guard(fn() => $this->useCases->list->execute(
            $actor,
            $paging,
            self::queryString($query, 'type'),
            self::queryString($query, 'locale'),
            $group,
        ));

        return $this->json(200, ['items' => array_map(ContentRepresentation::listed(...), $page->items), 'nextCursor' => $page->nextCursor]);
    }

    /** `POST /contents` */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $actor = self::actor($request);
        $this->guard(fn() => $this->useCases->access->requireHeld($actor, ContentAccess::ITEM_CREATE));
        $body = $this->readBody($request, 'ContentCreateRequest');
        $view = $this->guard(fn() => $this->useCases->create->execute($actor, $this->useCases->parser->parseCreate($body)));

        return $this->json(201, ContentRepresentation::content($view), [
            'ETag' => self::etag($view),
            'Location' => self::BASE_PATH . '/contents/' . $view->item->id->toString(),
        ]);
    }

    /** `GET /contents/{id}` */
    public function get(ServerRequestInterface $request): ResponseInterface
    {
        $actor = self::actor($request);
        $id = self::id($request);
        $view = $this->guard(fn() => $this->useCases->get->execute($actor, $id));

        return $this->json(200, ContentRepresentation::content($view), ['ETag' => self::etag($view)]);
    }

    /** `DELETE /contents/{id}` */
    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $actor = self::actor($request);
        $id = self::id($request);
        $this->guard(fn() => $this->useCases->access->requireHeld($actor, ContentAccess::ITEM_DELETE, $id));
        $version = self::ifMatch($request);
        $this->guard(fn() => $this->useCases->delete->execute($actor, $id, $version));

        return $this->responses->createResponse(204)->withHeader('Cache-Control', 'no-store');
    }

    /** `GET /contents/{id}/revisions` */
    public function listRevisions(ServerRequestInterface $request): ResponseInterface
    {
        $actor = self::actor($request);
        $id = self::id($request);
        $query = $request->getQueryParams();
        $paging = $this->guard(static fn(): PageRequest => self::pageRequest($query));
        $page = $this->guard(fn() => $this->useCases->listRevisions->execute($actor, $id, $paging));

        return $this->json(200, ['items' => array_map(ContentRepresentation::summary(...), $page->items), 'nextCursor' => $page->nextCursor]);
    }

    /** `POST /contents/{id}/revisions` */
    public function revise(ServerRequestInterface $request): ResponseInterface
    {
        $actor = self::actor($request);
        $id = self::id($request);
        $this->guard(fn() => $this->useCases->access->requireHeld($actor, ContentAccess::ITEM_UPDATE, $id));
        $this->assertJson($request);
        $version = self::ifMatch($request);
        $body = $this->readBody($request, 'RevisionCreateRequest');
        $view = $this->guard(fn() => $this->useCases->revise->execute($actor, $id, $version, $this->useCases->parser->parseRevision($body)));

        return $this->json(201, ContentRepresentation::content($view), [
            'ETag' => self::etag($view),
            'Location' => self::BASE_PATH . '/contents/' . $id->toString() . '/revisions/' . $view->revision->number,
        ]);
    }

    /** `GET /contents/{id}/revisions/{number}` */
    public function getRevision(ServerRequestInterface $request): ResponseInterface
    {
        $actor = self::actor($request);
        $id = self::id($request);
        $number = $request->getAttribute('number');
        if (!is_string($number) || preg_match('/\A[1-9][0-9]{0,8}\z/D', $number) !== 1) {
            throw new HttpProblem(404, ContentErrorCode::RevisionNotFound, 'The revision number is not valid.');
        }
        $revision = $this->guard(fn() => $this->useCases->getRevision->execute($actor, $id, (int) $number));

        return $this->json(200, ContentRepresentation::revision($revision));
    }

    /**
     * `POST /contents/{id}/publish`. The body is optional: `{"revision": n}` publishes that revision, no body the current one.
     */
    public function publish(ServerRequestInterface $request): ResponseInterface
    {
        $actor = self::actor($request);
        $id = self::id($request);
        $this->guard(fn() => $this->useCases->access->requireHeld($actor, ContentAccess::ITEM_PUBLISH, $id));
        $version = self::ifMatch($request);
        $number = null;
        if (trim((string) $request->getBody()) !== '') {
            $body = $this->readBody($request, 'PublishRequest');
            $revision = is_array($body) ? ($body['revision'] ?? null) : null;
            $number = is_int($revision) ? $revision : null;
        }
        $view = $this->guard(fn() => $this->useCases->publish->execute($actor, $id, $version, $number));

        return $this->json(200, ContentRepresentation::content($view), ['ETag' => self::etag($view)]);
    }

    /** `POST /contents/{id}/unpublish` */
    public function unpublish(ServerRequestInterface $request): ResponseInterface
    {
        $actor = self::actor($request);
        $id = self::id($request);
        $this->guard(fn() => $this->useCases->access->requireHeld($actor, ContentAccess::ITEM_PUBLISH, $id));
        $version = self::ifMatch($request);
        $view = $this->guard(fn() => $this->useCases->unpublish->execute($actor, $id, $version));

        return $this->json(200, ContentRepresentation::content($view), ['ETag' => self::etag($view)]);
    }

    /**
     * `GET /contents/{id}/preview[?revision=n]`: a draft read, so the answer is never cached (ADR-027 section 5).
     */
    public function preview(ServerRequestInterface $request): ResponseInterface
    {
        $actor = self::actor($request);
        $id = self::id($request);
        $text = self::queryString($request->getQueryParams(), 'revision');
        if ($text !== null && preg_match('/\A[1-9][0-9]{0,8}\z/D', $text) !== 1) {
            throw new HttpProblem(422, ContentErrorCode::ValidationFailed, 'Invalid revision parameter.', [new FieldError('revision', ContentViolation::INPUT_FORMAT)]);
        }
        $view = $this->guard(fn() => $this->useCases->preview->execute($actor, $id, $text === null ? null : (int) $text));

        return $this->json(200, ContentRepresentation::content($view), ['ETag' => self::etag($view), 'Cache-Control' => 'private, no-store']);
    }

    private static function actor(ServerRequestInterface $request): Principal
    {
        return PrincipalAccessor::fromRequest($request) ?? throw new \LogicException('A content request reached the API without an authenticated principal.');
    }

    /**
     * Runs a use case and turns a client-side failure into an {@see HttpProblem}.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private function guard(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (\Throwable $e) {
            throw ApiProblems::from($e) ?? $e;
        }
    }

    /**
     * Reads, decodes and schema-checks the body. Only `application/json` is accepted.
     *
     * @throws HttpProblem 415, 400 or 422
     */
    private function readBody(ServerRequestInterface $request, string $schema): mixed
    {
        $this->assertJson($request);
        $text = (string) $request->getBody();
        try {
            // The strict decoder rejects duplicate keys and bad UTF-8 (ADR-019). Its arrays feed the
            // use cases. The schema check needs objects, so that `{}` and `[]` stay different.
            $arrays = (new StrictJsonDecoder(max(1, strlen($text)), self::MAX_DEPTH))->decode($text, 'request body');
            $body = json_decode($text, false, self::MAX_DEPTH + 1, JSON_THROW_ON_ERROR);
        } catch (InvalidJson|\JsonException $e) {
            throw new HttpProblem(400, HttpErrorCode::BadRequest, 'The request body is not valid JSON.', previous: $e);
        }
        $violations = $this->schemas->violations($body, $schema);
        if ($violations !== []) {
            throw new HttpProblem(422, ContentErrorCode::ValidationFailed, 'The request body does not match the schema.', ApiProblems::fieldErrors($violations));
        }

        return $arrays;
    }

    private function assertJson(ServerRequestInterface $request): void
    {
        $type = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
        if ($type !== 'application/json') {
            throw new HttpProblem(415, HttpErrorCode::UnsupportedMediaType, 'The request body must be application/json.');
        }
    }

    /**
     * @throws HttpProblem 428 when the header is missing, 400 when it is not one quoted lock version
     */
    private static function ifMatch(ServerRequestInterface $request): int
    {
        if (!$request->hasHeader('If-Match')) {
            throw new HttpProblem(428, HttpErrorCode::PreconditionRequired, 'If-Match is required.');
        }
        if (preg_match('/\A"([0-9]{1,18})"\z/D', trim($request->getHeaderLine('If-Match')), $m) !== 1) {
            throw new HttpProblem(400, HttpErrorCode::BadRequest, 'If-Match must be one quoted lock version.');
        }

        return (int) $m[1];
    }

    /**
     * A path text that is not a canonical UUID names no item: 404.
     */
    private static function id(ServerRequestInterface $request): Uuid
    {
        $text = $request->getAttribute('id');

        return (is_string($text) ? Uuid::tryParse($text) : null)
            ?? throw new HttpProblem(404, ContentErrorCode::ItemNotFound, 'The item ID is not valid.');
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @throws ContentException `pagination.invalid_limit` or `pagination.invalid_cursor`
     */
    private static function pageRequest(array $query): PageRequest
    {
        $limitText = self::queryString($query, 'limit');
        $limit = null;
        if ($limitText !== null) {
            if (preg_match('/\A[0-9]{1,6}\z/D', $limitText) !== 1) {
                throw new ContentException(ContentErrorCode::PaginationInvalidLimit, 'The page limit is not a number.');
            }
            $limit = (int) $limitText;
        }

        return PageRequest::of($limit, self::queryString($query, 'cursor'));
    }

    /**
     * A query value that is a single string; an array value (`a[]=1`) counts as not set.
     *
     * @param array<array-key, mixed> $query
     */
    private static function queryString(array $query, string $name): ?string
    {
        $value = $query[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    private static function etag(ContentView $view): string
    {
        return '"' . $view->item->lockVersion . '"';
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    private function json(int $status, array $data, array $headers = []): ResponseInterface
    {
        $response = $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response->withBody($this->streams->createStream(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
    }
}
