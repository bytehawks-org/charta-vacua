<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Http;

use ChartaVacua\Database\Uuid;
use ChartaVacua\Http\FieldError;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Identity\Application\AccessTokenService;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalAccessor;
use ChartaVacua\Identity\Domain\Token\AccessToken;
use ChartaVacua\Identity\IdentityErrorCode;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The operations of `/api/v1/auth/tokens` (ADR-025 section 5). Each method is one OpenAPI operation.
 *
 * The middleware authenticates the caller and checks CSRF for a session. The use cases then apply the rule
 * "recent authentication" (a bearer caller always gets 403 `identity.auth.reauthentication_required`).
 * The token string appears once, in the 201 response of the creation; the hash never leaves the database.
 * Every response is `Cache-Control: no-store`.
 */
final class TokenApi
{
    public function __construct(
        private readonly AccessTokenService $tokens,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
    ) {}

    /** `GET /auth/tokens` */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $items = $this->guard(fn() => $this->tokens->listOwn($principal));

        return $this->json(200, ['items' => array_map(self::view(...), $items)]);
    }

    /** `POST /auth/tokens` */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $body = JsonBody::fields($request, ['name', 'expiresInDays', 'expiresAt', 'permissions']);
        $rawName = $body['name'] ?? null;
        $name = is_string($rawName) ? $rawName : null;
        $days = $body['expiresInDays'] ?? null;
        $at = $body['expiresAt'] ?? null;
        $permissions = $body['permissions'] ?? null;
        $errors = [];
        if ($name === null) {
            $errors[] = new FieldError('/name', array_key_exists('name', $body) ? 'input.type' : 'input.required');
        }
        if ($days !== null && !is_int($days)) {
            $errors[] = new FieldError('/expiresInDays', 'input.type');
        }
        $date = null;
        if ($at !== null) {
            $date = is_string($at) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $at) : false;
            if ($date === false) {
                $errors[] = new FieldError('/expiresAt', 'input.type');
                $date = null;
            }
        }
        if ($permissions !== null && (!is_array($permissions) || !array_is_list($permissions) || array_filter($permissions, static fn(mixed $p): bool => !is_string($p)) !== [])) {
            $errors[] = new FieldError('/permissions', 'input.type');
        }
        if ($name === null || $errors !== []) {
            throw new HttpProblem(422, IdentityErrorCode::ValidationFailed, 'The request body is not valid.', $errors);
        }
        /** @var list<string>|null $permissions */
        $issued = $this->guard(fn() => $this->tokens->issue($principal, $name, is_int($days) ? $days : null, $date, $permissions));

        return $this->json(201, [...self::view($issued->token), 'token' => $issued->value()]);
    }

    /** `DELETE /auth/tokens/{id}` */
    public function revoke(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $text = $request->getAttribute('id');
        $id = is_string($text) ? Uuid::tryParse($text) : null;
        if ($id === null) {
            // The caller must still pass the recent-authentication rule first, so a stranger learns nothing from the ID format.
            $this->guard(fn() => $this->tokens->listOwn($principal));

            throw new HttpProblem(404, IdentityErrorCode::TokenNotFound, 'The token does not exist.');
        }
        $this->guard(fn() => $this->tokens->revokeOwn($principal, $id));

        return $this->responses->createResponse(204)->withHeader('Cache-Control', 'no-store');
    }

    private static function principal(ServerRequestInterface $request): Principal
    {
        return PrincipalAccessor::fromRequest($request) ?? throw new HttpProblem(401, IdentityErrorCode::AuthRequired, 'Authentication is required.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function view(AccessToken $token): array
    {
        return [
            'id' => $token->id->toString(),
            'name' => $token->name,
            'prefix' => $token->prefix,
            'permissions' => $token->permissions,
            'createdAt' => self::time($token->createdAt),
            'expiresAt' => self::time($token->expiresAt),
            'lastUsedAt' => $token->lastUsedAt === null ? null : self::time($token->lastUsedAt),
        ];
    }

    private static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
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
            throw AuthProblems::from($e) ?? $e;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(int $status, array $data): ResponseInterface
    {
        return $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->streams->createStream(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
    }
}
