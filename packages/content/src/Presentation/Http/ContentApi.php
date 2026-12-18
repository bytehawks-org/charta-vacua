<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Http;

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
 * Request handling order for a write: media type (415), precondition header
 * (428 missing, 400 malformed), strict JSON (400), body schema from the OpenAPI
 * document (422), then the use case (404, 409, 412, 422). The `ETag` of an item
 * is its lock version in quotes; `If-Match` carries it back.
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
        $items = array_map(ContentRepresentation::type(...), $this->useCases->listTypes->execute());

        return $this->json(200, ['items' => $items]);
    }

    /** `GET /contents` */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $groupText = self::queryString($query, 'translationGroup');
        $group = null;
        if ($groupText !== null) {
            $group = Uuid::tryParse($groupText)
                ?? throw new HttpProblem(422, ContentErrorCode::ValidationFailed, 'Invalid translationGroup filter.', [new FieldError('translationGroup', ContentViolation::INPUT_FORMAT)]);
        }

        $paging = $this->guard(static fn(): PageRequest => self::pageRequest($query));
        $page = $this->guard(fn() => $this->useCases->list->execute(
            $paging,
            self::queryString($query, 'type'),
            self::queryString($query, 'locale'),
            $group,
        ));

        return $this->json(200, ['items' => array_map(ContentRepresentation::item(...), $page->items), 'nextCursor' => $page->nextCursor]);
    }

    /** `POST /contents` */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->readBody($request, 'ContentCreateRequest');
        $view = $this->guard(fn() => $this->useCases->create->execute($this->useCases->parser->parseCreate($body)));

        return $this->json(201, ContentRepresentation::content($view), [
            'ETag' => self::etag($view),
            'Location' => self::BASE_PATH . '/contents/' . $view->item->id->toString(),
        ]);
    }

    /** `GET /contents/{id}` */
    public function get(ServerRequestInterface $request): ResponseInterface
    {
        $id = self::id($request);
        $view = $this->guard(fn() => $this->useCases->get->execute($id));

        return $this->json(200, ContentRepresentation::content($view), ['ETag' => self::etag($view)]);
    }

    /** `DELETE /contents/{id}` */
    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $id = self::id($request);
        $version = self::ifMatch($request);
        $this->guard(fn() => $this->useCases->delete->execute($id, $version));

        return $this->responses->createResponse(204)->withHeader('Cache-Control', 'no-store');
    }

    /** `GET /contents/{id}/revisions` */
    public function listRevisions(ServerRequestInterface $request): ResponseInterface
    {
        $id = self::id($request);
        $query = $request->getQueryParams();
        $paging = $this->guard(static fn(): PageRequest => self::pageRequest($query));
        $page = $this->guard(fn() => $this->useCases->listRevisions->execute($id, $paging));

        return $this->json(200, ['items' => array_map(ContentRepresentation::summary(...), $page->items), 'nextCursor' => $page->nextCursor]);
    }

    /** `POST /contents/{id}/revisions` */
    public function revise(ServerRequestInterface $request): ResponseInterface
    {
        $id = self::id($request);
        $this->assertJson($request);
        $version = self::ifMatch($request);
        $body = $this->readBody($request, 'RevisionCreateRequest');
        $view = $this->guard(fn() => $this->useCases->revise->execute($id, $version, $this->useCases->parser->parseRevision($body)));

        return $this->json(201, ContentRepresentation::content($view), [
            'ETag' => self::etag($view),
            'Location' => self::BASE_PATH . '/contents/' . $id->toString() . '/revisions/' . $view->revision->number,
        ]);
    }

    /** `GET /contents/{id}/revisions/{number}` */
    public function getRevision(ServerRequestInterface $request): ResponseInterface
    {
        $id = self::id($request);
        $number = $request->getAttribute('number');
        if (!is_string($number) || preg_match('/\A[1-9][0-9]{0,8}\z/D', $number) !== 1) {
            throw new HttpProblem(404, ContentErrorCode::RevisionNotFound, 'The revision number is not valid.');
        }
        $revision = $this->guard(fn() => $this->useCases->getRevision->execute($id, (int) $number));

        return $this->json(200, ContentRepresentation::revision($revision));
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
