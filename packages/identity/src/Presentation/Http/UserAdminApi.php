<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Http;

use ChartaVacua\Database\Uuid;
use ChartaVacua\Http\FieldError;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Identity\Application\RoleOverview;
use ChartaVacua\Identity\Application\UserAdminService;
use ChartaVacua\Identity\Application\UserView;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalAccessor;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Domain\Token\AccessToken;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\Domain\User\UserStatus;
use ChartaVacua\Identity\IdentityErrorCode;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The operations of `/api/v1/users` and `/api/v1/roles` (ADR-025 section 2, ADR-026). Each method is one OpenAPI operation.
 *
 * The middleware authenticates and checks CSRF. {@see UserAdminService} authorizes and audits.
 * Status rules: an unsafe operation without permission answers 403 (and the denial is audited); a READ of one user
 * or of the tokens of one user without permission answers 404 `identity.user.not_found`, so the response does not tell
 * whether the user exists (ADR-026 section 3). The list of users answers 403: it has no single resource to hide.
 * An ID that is not a UUID is treated as an unknown user, after the permission check, so the format of an ID leaks nothing.
 *
 * The only secret in any response is the one-time reset token of {@see self::create()} and {@see self::issueReset()}.
 * Every response is `Cache-Control: no-store`. Emails and display names are personal data and are never logged here.
 */
final class UserAdminApi
{
    private const string NIL_UUID = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private readonly UserAdminService $users,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
    ) {}

    /** `GET /users` */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $query = $request->getQueryParams();
        $statusText = self::text($query, 'status');
        $status = $statusText === null ? null : UserStatus::tryFrom($statusText);
        if ($statusText !== null && $status === null) {
            throw new HttpProblem(422, IdentityErrorCode::UserInvalidFilter, 'A filter is not valid.', [new FieldError('/status', 'input.format')]);
        }
        $limitText = self::text($query, 'limit');
        if ($limitText !== null && preg_match('/\A[0-9]{1,6}\z/D', $limitText) !== 1) {
            throw new HttpProblem(422, IdentityErrorCode::UserInvalidFilter, 'A filter is not valid.', [new FieldError('/limit', 'input.format')]);
        }
        $prefix = self::text($query, 'q');
        $page = $this->guard(fn() => $this->users->list($principal, $status, $prefix === null ? null : strtolower($prefix), $limitText === null ? null : (int) $limitText, self::text($query, 'cursor')));

        return $this->json(200, [
            'items' => array_map(self::userView(...), $page->items),
            'nextCursor' => $page->nextCursor,
        ]);
    }

    /** `GET /users/{id}` */
    public function get(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $view = $this->guardRead(fn() => $this->users->get($principal, self::userId($request)));

        return $this->json(200, self::userView($view));
    }

    /** `POST /users` */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $this->guard(fn() => $this->users->authorize($principal, UserAdminService::MANAGE));
        $body = JsonBody::fields($request, ['username', 'email', 'displayName', 'roles']);
        $errors = [];
        $username = $body['username'] ?? null;
        if (!is_string($username)) {
            $errors[] = new FieldError('/username', array_key_exists('username', $body) ? 'input.type' : 'input.required');
        }
        $email = self::optionalString($body, 'email', $errors);
        $displayName = self::optionalString($body, 'displayName', $errors);
        $roles = $body['roles'] ?? [];
        if (!is_array($roles) || !array_is_list($roles) || array_filter($roles, static fn(mixed $role): bool => !is_string($role)) !== []) {
            $errors[] = new FieldError('/roles', 'input.type');
        }
        if (!is_string($username) || $errors !== []) {
            throw new HttpProblem(422, IdentityErrorCode::ValidationFailed, 'The request body is not valid.', $errors);
        }
        /** @var list<string> $roles */
        $created = $this->guard(fn() => $this->users->create($principal, $username, $email, $displayName, $roles));

        return $this->json(201, [
            'user' => self::userView($created->view),
            'resetToken' => $created->resetToken->token,
            'resetTokenExpiresAt' => self::time($created->resetToken->expiresAt),
        ])->withHeader('Location', '/api/v1/users/' . $created->view->user->id->toString());
    }

    /** `PATCH /users/{id}` */
    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $this->guard(fn() => $this->users->authorize($principal, UserAdminService::MANAGE));
        $body = JsonBody::fields($request, ['displayName', 'email', 'status']);
        $errors = [];
        $displayName = null;
        if (array_key_exists('displayName', $body)) {
            if (is_string($body['displayName'])) {
                $displayName = $body['displayName'];
            } else {
                $errors[] = new FieldError('/displayName', 'input.type');
            }
        }
        $email = null;
        if (array_key_exists('email', $body)) {
            if (is_string($body['email']) || $body['email'] === null) {
                $email = $body['email'];
            } else {
                $errors[] = new FieldError('/email', 'input.type');
            }
        }
        $status = null;
        if (array_key_exists('status', $body)) {
            $status = is_string($body['status']) ? UserStatus::tryFrom($body['status']) : null;
            if ($status === null) {
                $errors[] = new FieldError('/status', 'input.type');
            }
        }
        if ($body === []) {
            $errors[] = new FieldError('/', 'input.required');
        }
        if ($errors !== []) {
            throw new HttpProblem(422, IdentityErrorCode::ValidationFailed, 'The request body is not valid.', $errors);
        }
        $view = $this->guard(fn() => $this->users->update($principal, self::userId($request), $displayName, array_key_exists('email', $body), $email, $status));

        return $this->json(200, self::userView($view));
    }

    /** `POST /users/{id}/password-reset` */
    public function issueReset(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $token = $this->guard(fn() => $this->users->issueResetToken($principal, self::userId($request)));

        return $this->json(201, ['resetToken' => $token->token, 'resetTokenExpiresAt' => self::time($token->expiresAt)]);
    }

    /** `PUT /users/{id}/roles` */
    public function setRoles(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $this->guard(fn() => $this->users->authorize($principal, UserAdminService::ROLES));
        $body = JsonBody::fields($request, ['roles']);
        $roles = $body['roles'] ?? null;
        if (!is_array($roles) || !array_is_list($roles) || array_filter($roles, static fn(mixed $role): bool => !is_string($role)) !== []) {
            throw new HttpProblem(422, IdentityErrorCode::ValidationFailed, 'The request body is not valid.', [new FieldError('/roles', array_key_exists('roles', $body) ? 'input.type' : 'input.required')]);
        }
        /** @var list<string> $roles */
        $view = $this->guard(fn() => $this->users->setRoles($principal, self::userId($request), $roles));

        return $this->json(200, self::userView($view));
    }

    /** `POST /users/{id}/mfa/reset` */
    public function resetMfa(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $this->guard(fn() => $this->users->resetMfa($principal, self::userId($request)));

        return $this->responses->createResponse(204)->withHeader('Cache-Control', 'no-store');
    }

    /** `GET /users/{id}/tokens` */
    public function listTokens(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $tokens = $this->guardRead(fn() => $this->users->listTokens($principal, self::userId($request)));

        return $this->json(200, ['items' => array_map(self::tokenView(...), $tokens)]);
    }

    /** `DELETE /users/{id}/tokens/{tokenId}` */
    public function revokeToken(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $text = $request->getAttribute('tokenId');
        $tokenId = (is_string($text) ? Uuid::tryParse($text) : null) ?? Uuid::parse(self::NIL_UUID);
        $this->guard(fn() => $this->users->revokeToken($principal, self::userId($request), $tokenId));

        return $this->responses->createResponse(204)->withHeader('Cache-Control', 'no-store');
    }

    /** `GET /roles` */
    public function roles(ServerRequestInterface $request): ResponseInterface
    {
        $principal = self::principal($request);
        $roles = $this->guard(fn() => $this->users->roles($principal));

        return $this->json(200, ['items' => array_map($this->roleView(...), $roles)]);
    }

    private static function principal(ServerRequestInterface $request): Principal
    {
        return PrincipalAccessor::fromRequest($request) ?? throw new HttpProblem(401, IdentityErrorCode::AuthRequired, 'Authentication is required.');
    }

    /** The user of the path; a value that is not a UUID becomes the nil ID, which no user has, so the use case answers "not found". */
    private static function userId(ServerRequestInterface $request): UserId
    {
        $text = $request->getAttribute('id');

        return (is_string($text) ? UserId::tryFromString($text) : null) ?? UserId::tryFromString(self::NIL_UUID) ?? throw new \LogicException('The nil UUID is not accepted.');
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private static function text(array $query, string $name): ?string
    {
        $value = $query[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<string, mixed> $body
     * @param list<FieldError> $errors
     */
    private static function optionalString(array $body, string $name, array &$errors): ?string
    {
        $value = $body[$name] ?? null;
        if ($value === null || is_string($value)) {
            return $value;
        }
        $errors[] = new FieldError('/' . $name, 'input.type');

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function userView(UserView $view): array
    {
        $user = $view->user;

        return [
            'id' => $user->id->toString(),
            'username' => $user->username->value,
            'email' => $user->email?->value,
            'displayName' => $user->displayName,
            'status' => $user->status->value,
            'roles' => $view->roles,
            'mfaEnabled' => $view->mfaEnabled,
            'hasPassword' => $user->hasPassword(),
            'createdAt' => self::time($user->createdAt),
            'updatedAt' => self::time($user->updatedAt),
            'lastLoginAt' => $user->lastLoginAt === null ? null : self::time($user->lastLoginAt),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function tokenView(AccessToken $token): array
    {
        return [
            'id' => $token->id->toString(),
            'name' => $token->name,
            'prefix' => $token->prefix,
            'permissions' => $token->permissions,
            'createdAt' => self::time($token->createdAt),
            'expiresAt' => self::time($token->expiresAt),
            'lastUsedAt' => $token->lastUsedAt === null ? null : self::time($token->lastUsedAt),
            'revokedAt' => $token->revokedAt === null ? null : self::time($token->revokedAt),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function roleView(RoleOverview $overview): array
    {
        $role = $overview->role;

        return [
            'key' => $role->key,
            'labelKey' => $role->labelKey,
            'builtin' => $role->builtin,
            'permissions' => array_map(fn(string $permission): array => [
                'permission' => $permission,
                'labelKey' => $this->users->permissionLabelKey($permission),
                'active' => !in_array($permission, $overview->inactivePermissions, true),
            ], $role->permissions),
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
            throw AuthProblems::from($e, '/password') ?? $e;
        }
    }

    /**
     * Like {@see self::guard()}, but a denial answers 404 `identity.user.not_found` (the denial is already audited).
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private function guardRead(\Closure $call): mixed
    {
        try {
            return $this->guard($call);
        } catch (HttpProblem $problem) {
            if ($problem->getPrevious() instanceof AccessDenied) {
                throw new HttpProblem(404, IdentityErrorCode::UserNotFound, 'The user does not exist.');
            }

            throw $problem;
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
