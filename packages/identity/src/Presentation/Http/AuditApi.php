<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Http;

use ChartaVacua\Database\Uuid;
use ChartaVacua\Http\FieldError;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Identity\Audit\AuditFilter;
use ChartaVacua\Identity\Audit\AuditQueryService;
use ChartaVacua\Identity\Audit\AuditView;
use ChartaVacua\Identity\Auth\PrincipalAccessor;
use ChartaVacua\Identity\IdentityErrorCode;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * `GET /api/v1/audit` (ADR-026 section 4). The caller needs `identity.audit.read`; the query service authorizes and
 * records a denial. Entries hold identifiers only: no IP address, no user agent, no secret.
 */
final class AuditApi
{
    public function __construct(
        private readonly AuditQueryService $audit,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
    ) {}

    /** `GET /audit` */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $principal = PrincipalAccessor::fromRequest($request) ?? throw new HttpProblem(401, IdentityErrorCode::AuthRequired, 'Authentication is required.');
        $query = $request->getQueryParams();
        $errors = [];

        $actor = null;
        $actorText = self::text($query, 'actorId');
        if ($actorText !== null) {
            $actor = Uuid::tryParse($actorText);
            if ($actor === null) {
                $errors[] = new FieldError('/actorId', 'input.format');
            }
        }
        $from = self::time($query, 'from', $errors);
        $to = self::time($query, 'to', $errors);
        $limit = null;
        $limitText = self::text($query, 'limit');
        if ($limitText !== null) {
            if (preg_match('/\A[0-9]{1,6}\z/D', $limitText) !== 1) {
                throw new HttpProblem(400, IdentityErrorCode::AuditInvalidLimit, 'The page size is not a number.');
            }
            $limit = (int) $limitText;
        }
        if ($errors !== []) {
            throw new HttpProblem(422, IdentityErrorCode::AuditInvalidFilter, 'A filter is not valid.', $errors);
        }

        $filter = new AuditFilter(
            self::text($query, 'owner'),
            $actor,
            self::text($query, 'resourceType'),
            self::text($query, 'resourceId'),
            self::text($query, 'action'),
            $from,
            $to,
            $limit,
            self::text($query, 'cursor'),
        );
        try {
            $page = $this->audit->list($principal, $filter);
        } catch (\Throwable $e) {
            throw AuthProblems::from($e) ?? $e;
        }

        $body = json_encode([
            'items' => array_map(static fn(array $item): array => AuditView::entry($item['owner'], $item['entry']), $page->items),
            'nextCursor' => $page->nextCursor,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->responses->createResponse(200)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->streams->createStream($body));
    }

    /**
     * A query value that is a single string; an array value counts as not set.
     *
     * @param array<array-key, mixed> $query
     */
    private static function text(array $query, string $name): ?string
    {
        $value = $query[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $query
     * @param list<FieldError> $errors
     */
    private static function time(array $query, string $name, array &$errors): ?\DateTimeImmutable
    {
        $text = self::text($query, $name);
        if ($text === null) {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $text);
        if ($time === false) {
            $errors[] = new FieldError('/' . $name, 'input.format');

            return null;
        }

        return $time;
    }
}
