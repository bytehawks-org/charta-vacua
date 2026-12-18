<?php

declare(strict_types=1);

namespace ChartaVacua\Identity;

use ChartaVacua\Database\TransactionalConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Audit\AuditSourceRegistry;
use ChartaVacua\Database\Audit\TableAuditSource;
use ChartaVacua\Http\RequestContextHolder;
use ChartaVacua\Identity\Application\ChangePassword;
use ChartaVacua\Identity\Application\Logout;
use ChartaVacua\Identity\Audit\AuditQueryService;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Presentation\Cli\AuditListCommand;
use ChartaVacua\Identity\Presentation\Http\AuditApi;
use ChartaVacua\Identity\Application\CreateUser;
use ChartaVacua\Identity\Application\CredentialRevoker;
use ChartaVacua\Identity\Application\DisableUser;
use ChartaVacua\Identity\Application\GetUser;
use ChartaVacua\Identity\Application\IdentityUseCases;
use ChartaVacua\Identity\Application\IssuePasswordResetToken;
use ChartaVacua\Identity\Application\ListUsers;
use ChartaVacua\Identity\Application\Login;
use ChartaVacua\Identity\Application\MfaEnrolmentPolicy;
use ChartaVacua\Identity\Application\MfaRequirement;
use ChartaVacua\Identity\Application\RoleService;
use ChartaVacua\Identity\Application\UserAdminService;
use ChartaVacua\Identity\Presentation\Http\UserAdminApi;
use ChartaVacua\Identity\Application\StoredPermissionGrants;
use ChartaVacua\Identity\Authz\Authorizer;
use ChartaVacua\Identity\Authz\PermissionDefinition;
use ChartaVacua\Identity\Authz\PermissionRegistry;
use ChartaVacua\Identity\Authz\RbacAuthorizer;
use ChartaVacua\Identity\Presentation\Cli\RoleListCommand;
use ChartaVacua\Identity\Presentation\Cli\RolePermissionAddCommand;
use ChartaVacua\Identity\Presentation\Cli\RolePermissionRemoveCommand;
use ChartaVacua\Identity\Presentation\Cli\UserRoleGrantCommand;
use ChartaVacua\Identity\Presentation\Cli\UserRoleRevokeCommand;
use ChartaVacua\Identity\Application\MfaService;
use ChartaVacua\Identity\Application\TotpMfaRequirement;
use ChartaVacua\Identity\Application\PruneExpired;
use ChartaVacua\Identity\Application\RedeemPasswordResetToken;
use ChartaVacua\Identity\Application\AccessTokenService;
use ChartaVacua\Identity\Application\RecentAuthentication;
use ChartaVacua\Identity\Application\StoredCredentialRevoker;
use ChartaVacua\Identity\Application\SessionService;
use ChartaVacua\Identity\Application\SetPassword;
use ChartaVacua\Identity\Application\ThrottleService;
use ChartaVacua\Identity\Auth\Authenticator;
use ChartaVacua\Identity\Auth\ChainAuthenticator;
use ChartaVacua\Identity\Auth\SessionAuthenticator;
use ChartaVacua\Identity\Auth\TokenAuthenticator;
use ChartaVacua\Identity\Domain\Mfa\TotpCodeChecker;
use ChartaVacua\Identity\Domain\Mfa\TotpSecretCipher;
use ChartaVacua\Identity\Domain\Password\PasswordHasher;
use ChartaVacua\Identity\Domain\Password\PasswordPolicy;
use ChartaVacua\Identity\Domain\Secret\SecretKey;
use ChartaVacua\Identity\Infrastructure\Persistence\PgRepositoryFactory;
use ChartaVacua\Identity\Presentation\Cli\MfaResetCommand;
use ChartaVacua\Identity\Presentation\Cli\PruneCommand;
use ChartaVacua\Identity\Presentation\Cli\TokenListCommand;
use ChartaVacua\Identity\Presentation\Cli\TokenRevokeCommand;
use ChartaVacua\Identity\Presentation\Cli\UserCreateCommand;
use ChartaVacua\Identity\Presentation\Cli\UserDisableCommand;
use ChartaVacua\Identity\Presentation\Cli\UserListCommand;
use ChartaVacua\Identity\Presentation\Cli\UserPasswordResetCommand;
use ChartaVacua\Identity\Presentation\Cli\UserShowCommand;
use ChartaVacua\Identity\Presentation\Http\ApiOperation;
use ChartaVacua\Identity\Presentation\Http\AuthApi;
use ChartaVacua\Identity\Presentation\Http\MfaApi;
use ChartaVacua\Identity\Presentation\Http\TokenApi;
use ChartaVacua\Http\ClientAddressResolver;
use ChartaVacua\Http\HttpSettings;
use ChartaVacua\Http\OriginPolicy;
use ChartaVacua\Http\Route;
use ChartaVacua\Http\RouteCollector;
use ChartaVacua\Kernel\Clock\SystemClock;
use ChartaVacua\Kernel\Container\Container;
use ChartaVacua\Kernel\Module\ModuleContext;
use ChartaVacua\Kernel\Module\ModuleInterface;
use ChartaVacua\Kernel\Module\ModuleRegistration;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Entrypoint of `charta/identity` (manifest `packages/identity/module.json`).
 *
 * Core module (ADR-003, ADR-025 section 1): always active. It owns the tables
 * `cv_identity_*` (users and password reset tokens so far).
 *
 * Personal data held by this module (ADR-025, "Security and privacy"; declared
 * for the data policy of ADR-018): username, email address, display name and
 * last login time of a user. Passwords are stored only as Argon2id hashes.
 *
 * It registers:
 *  - `identity.secret_key`: the {@see SecretKey} of `app.secret_key`; other
 *    identity code asks it for purpose-bound subkeys, never for the bytes;
 *  - `identity.password_hasher` and `identity.password_policy`;
 *  - `identity.credential_revoker`: ends the sessions and revokes the tokens of a user (disable) or only the sessions (password changes);
 *  - `identity.session_service`, `identity.throttle_service`, `identity.login`, `identity.change_password`:
 *    sessions, failure counters and the password flows (ADR-025 sections 3 and 4);
 *  - `identity.authenticator`, `identity.origin_policy`, `identity.client_address_resolver`: used by the
 *    authentication middleware that the composition root puts in front of `/api`;
 *  - `identity.http.api` and one handler service per route `identity.http.<operation>`, with the routes of
 *    `/api/v1/auth` in the `http.routes` registry (fragment `openapi/identity.json`);
 *  - `identity.use_cases`: the use cases, on the connection `core.database_connection`;
 *  - `identity.access_tokens` and `identity.http.token_api`: personal access tokens (ADR-025 section 5) with the routes of `/api/v1/auth/tokens`;
 *  - `identity.mfa_requirement`, `identity.mfa` and `identity.http.mfa_api`: optional TOTP multi-factor authentication (ADR-025 section 6) with the routes of `/api/v1/auth/mfa`;
 *  - the permissions `identity.user.read`, `identity.user.manage`, `identity.role.manage`, `identity.token.manage` and `identity.audit.read` in the
 *    registry `auth.permissions` (ADR-026 section 1); `identity.authorizer` ({@see Authorizer}, the default-deny RBAC check, over the
 *    service `core.permission_registry` that the composition root defines), `identity.role_service` and `identity.mfa_enrolment_policy`
 *    (enforcement of `identity.mfa.required_roles`);
 *  - `identity.audit_recorder`, `identity.audit_query`, `identity.logout`, the route `GET /api/v1/audit` and the audit source of `cv_identity_audit`
 *    (ADR-026 section 4): every state change writes its audit row in the transaction of the change; denials and failed second-factor
 *    checks are written in their own short transaction. A login with an unknown username is not audited (there is no actor; the throttle covers it);
 *  - `identity.user_admin` ({@see UserAdminService}) and `identity.http.user_admin_api`: the admin API of users, roles, reset tokens, MFA reset and
 *    the tokens of other users (`/api/v1/users`, `/api/v1/roles`; ADR-025 section 2), with the last-administrator guard
 *    ({@see \ChartaVacua\Identity\Application\LastAdminGuard}) shared by the API and the CLI;
 *  - the commands `user:role:grant`, `user:role:revoke`, `role:list`, `role:permission:add` and `role:permission:remove`;
 *  - the `user:*` commands (`user:mfa:reset` included) (`user:token:list` and `user:token:revoke` included) and `identity:prune` in the `cli.commands` registry. They get their use
 *    cases lazily from the module context, so registering them opens no connection.
 *
 * The validated settings (`core.identity_settings`, `core.http_settings`), the connection and the PSR-17
 * factories are defined by the composition root. Migrations are not registered here: the
 * migrator reads `migrations/pgsql/` of the module root (ADR-023).
 */
final class IdentityModule implements ModuleInterface
{
    public const string OWNER = 'charta/identity';

    /** Registry of CLI commands, defined by the composition root. */
    private const string CLI_REGISTRY = 'cli.commands';

    private ?ModuleContext $context = null;

    /** Permissions of this module (ADR-026 section 1): permission => label message key. */
    private const array PERMISSIONS = [
        'identity.user.read' => 'identity.permission.label.user_read',
        'identity.user.manage' => 'identity.permission.label.user_manage',
        'identity.role.manage' => 'identity.permission.label.role_manage',
        'identity.token.manage' => 'identity.permission.label.token_manage',
        'identity.audit.read' => 'identity.permission.label.audit_read',
    ];

    public function register(ModuleRegistration $registration): void
    {
        foreach (self::PERMISSIONS as $permission => $labelKey) {
            $registration->contribute(PermissionRegistry::REGISTRY, $permission, new PermissionDefinition($permission, self::OWNER, $labelKey));
        }
        $registration->singleton('identity.audit_recorder', static function (Container $c): AuditRecorder {
            $connection = $c->get('core.database_connection');
            \assert($connection instanceof TransactionalConnection);

            // The correlation ID is looked up at each write: the request context belongs to the current request only.
            $correlation = static function () use ($c): ?string {
                $holder = $c->get('core.http.request_context');
                \assert($holder instanceof RequestContextHolder);

                return $holder->has() ? $holder->get()->correlationId : null;
            };

            return new AuditRecorder(new TransactionManager($connection), new SystemClock(), $correlation);
        });
        $registration->singleton('identity.audit_query', static function (Container $c): AuditQueryService {
            $sources = $c->get('core.audit_sources');
            $authorizer = $c->get('identity.authorizer');
            $recorder = $c->get('identity.audit_recorder');
            \assert($sources instanceof AuditSourceRegistry && $authorizer instanceof Authorizer && $recorder instanceof AuditRecorder);

            return new AuditQueryService($sources, $authorizer, $recorder);
        });
        $registration->singleton('identity.logout', static function (Container $c): Logout {
            $connection = $c->get('core.database_connection');
            $recorder = $c->get('identity.audit_recorder');
            \assert($connection instanceof TransactionalConnection && $recorder instanceof AuditRecorder);

            return new Logout(new TransactionManager($connection), new PgRepositoryFactory(), $recorder);
        });
        $registration->singleton('identity.http.audit_api', static function (Container $c): AuditApi {
            $audit = $c->get('identity.audit_query');
            $responses = $c->get('core.response_factory');
            $streams = $c->get('core.stream_factory');
            \assert($audit instanceof AuditQueryService && $responses instanceof ResponseFactoryInterface && $streams instanceof StreamFactoryInterface);

            return new AuditApi($audit, $responses, $streams);
        });
        $registration->singleton('identity.http.identity.audit.list', static function (Container $c): ApiOperation {
            $api = $c->get('identity.http.audit_api');
            \assert($api instanceof AuditApi);

            return new ApiOperation($api->list(...));
        });
        $registration->contribute(RouteCollector::REGISTRY, 'identity.audit.list', new Route('GET', '/api/v1/audit', 'identity.audit.list', self::OWNER, 'identity.http.identity.audit.list'));
        // The read side of cv_identity_audit. The connection is resolved at the first read, so registering opens none.
        $registration->contribute(AuditSourceRegistry::REGISTRY, 'identity', new TableAuditSource(self::OWNER, AuditRecorder::TABLE, function (): TransactionalConnection {
            $connection = ($this->context ?? throw new \LogicException('The identity module is not booted.'))->service('core.database_connection');
            \assert($connection instanceof TransactionalConnection);

            return $connection;
        }));
        $registration->singleton('identity.authorizer', static function (Container $c): Authorizer {
            $connection = $c->get('core.database_connection');
            $registry = $c->get('core.permission_registry');
            \assert($connection instanceof TransactionalConnection && $registry instanceof PermissionRegistry);

            return new RbacAuthorizer($registry, new StoredPermissionGrants(new TransactionManager($connection), new PgRepositoryFactory()));
        });
        $registration->singleton('identity.role_service', static function (Container $c): RoleService {
            $connection = $c->get('core.database_connection');
            $registry = $c->get('core.permission_registry');
            $authorizer = $c->get('identity.authorizer');
            \assert($connection instanceof TransactionalConnection && $registry instanceof PermissionRegistry && $authorizer instanceof Authorizer);

            $recorder = $c->get('identity.audit_recorder');
            \assert($recorder instanceof AuditRecorder);

            return new RoleService(new TransactionManager($connection), new PgRepositoryFactory(), $authorizer, $registry, new SystemClock(), $recorder);
        });
        $registration->singleton('identity.mfa_enrolment_policy', static function (Container $c): MfaEnrolmentPolicy {
            $connection = $c->get('core.database_connection');
            $settings = $c->get('core.identity_settings');
            \assert($connection instanceof TransactionalConnection && $settings instanceof IdentitySettings);

            return new MfaEnrolmentPolicy(new TransactionManager($connection), new PgRepositoryFactory(), $settings->mfaRequiredRoles);
        });
        $registration->singleton('identity.user_admin', static function (Container $c): UserAdminService {
            $connection = $c->get('core.database_connection');
            $registry = $c->get('core.permission_registry');
            $authorizer = $c->get('identity.authorizer');
            $useCases = $c->get('identity.use_cases');
            $revoker = $c->get('identity.credential_revoker');
            $recorder = $c->get('identity.audit_recorder');
            \assert($connection instanceof TransactionalConnection && $registry instanceof PermissionRegistry && $authorizer instanceof Authorizer);
            \assert($useCases instanceof IdentityUseCases && $revoker instanceof CredentialRevoker && $recorder instanceof AuditRecorder);

            return new UserAdminService(new TransactionManager($connection), new PgRepositoryFactory(), $authorizer, $registry, $useCases->issueResetToken, $revoker, new SystemClock(), $recorder);
        });
        $registration->singleton('identity.http.user_admin_api', static function (Container $c): UserAdminApi {
            $users = $c->get('identity.user_admin');
            $responses = $c->get('core.response_factory');
            $streams = $c->get('core.stream_factory');
            \assert($users instanceof UserAdminService && $responses instanceof ResponseFactoryInterface && $streams instanceof StreamFactoryInterface);

            return new UserAdminApi($users, $responses, $streams);
        });
        foreach ([
            'identity.user.list' => ['GET', '/api/v1/users', static fn(UserAdminApi $api): \Closure => $api->list(...)],
            'identity.user.create' => ['POST', '/api/v1/users', static fn(UserAdminApi $api): \Closure => $api->create(...)],
            'identity.user.get' => ['GET', '/api/v1/users/{id}', static fn(UserAdminApi $api): \Closure => $api->get(...)],
            'identity.user.update' => ['PATCH', '/api/v1/users/{id}', static fn(UserAdminApi $api): \Closure => $api->update(...)],
            'identity.user.password_reset' => ['POST', '/api/v1/users/{id}/password-reset', static fn(UserAdminApi $api): \Closure => $api->issueReset(...)],
            'identity.user.roles.set' => ['PUT', '/api/v1/users/{id}/roles', static fn(UserAdminApi $api): \Closure => $api->setRoles(...)],
            'identity.user.mfa.reset' => ['POST', '/api/v1/users/{id}/mfa/reset', static fn(UserAdminApi $api): \Closure => $api->resetMfa(...)],
            'identity.user.token.list' => ['GET', '/api/v1/users/{id}/tokens', static fn(UserAdminApi $api): \Closure => $api->listTokens(...)],
            'identity.user.token.revoke' => ['DELETE', '/api/v1/users/{id}/tokens/{tokenId}', static fn(UserAdminApi $api): \Closure => $api->revokeToken(...)],
            'identity.role.list' => ['GET', '/api/v1/roles', static fn(UserAdminApi $api): \Closure => $api->roles(...)],
        ] as $operationId => [$method, $path, $operation]) {
            $serviceId = 'identity.http.' . $operationId;
            $registration->singleton($serviceId, static function (Container $c) use ($operation): ApiOperation {
                $api = $c->get('identity.http.user_admin_api');
                \assert($api instanceof UserAdminApi);

                return new ApiOperation($operation($api));
            });
            $registration->contribute(RouteCollector::REGISTRY, $operationId, new Route($method, $path, $operationId, self::OWNER, $serviceId));
        }
        $registration->singleton('identity.secret_key', static function (Container $c): SecretKey {
            $settings = $c->get('core.identity_settings');
            \assert($settings instanceof IdentitySettings);

            return $settings->secretKey;
        });
        $registration->singleton('identity.password_hasher', static function (Container $c): PasswordHasher {
            $settings = $c->get('core.identity_settings');
            \assert($settings instanceof IdentitySettings);

            return $settings->hasher;
        });
        $registration->singleton('identity.password_policy', static fn(): PasswordPolicy => new PasswordPolicy());
        $registration->singleton('identity.credential_revoker', static fn(): CredentialRevoker => new StoredCredentialRevoker(new PgRepositoryFactory(), new SystemClock()));
        $registration->singleton('identity.session_service', static function (Container $c): SessionService {
            $connection = $c->get('core.database_connection');
            $settings = $c->get('core.identity_settings');
            \assert($connection instanceof TransactionalConnection && $settings instanceof IdentitySettings);

            return new SessionService(new TransactionManager($connection), new PgRepositoryFactory(), new SystemClock(), $settings->sessionIdleMinutes, $settings->sessionAbsoluteHours);
        });
        $registration->singleton('identity.throttle_service', static function (Container $c): ThrottleService {
            $connection = $c->get('core.database_connection');
            $key = $c->get('identity.secret_key');
            \assert($connection instanceof TransactionalConnection && $key instanceof SecretKey);

            return new ThrottleService(new TransactionManager($connection), new PgRepositoryFactory(), new SystemClock(), $key);
        });
        $registration->singleton('identity.login', static function (Container $c): Login {
            $connection = $c->get('core.database_connection');
            $hasher = $c->get('identity.password_hasher');
            $throttle = $c->get('identity.throttle_service');
            $sessions = $c->get('identity.session_service');
            \assert($connection instanceof TransactionalConnection && $hasher instanceof PasswordHasher && $throttle instanceof ThrottleService && $sessions instanceof SessionService);
            $recorder = $c->get('identity.audit_recorder');
            \assert($recorder instanceof AuditRecorder);

            return new Login(new TransactionManager($connection), new PgRepositoryFactory(), $hasher, $throttle, $sessions, new SystemClock(), $recorder);
        });
        $registration->singleton('identity.change_password', static function (Container $c): ChangePassword {
            $connection = $c->get('core.database_connection');
            $hasher = $c->get('identity.password_hasher');
            $policy = $c->get('identity.password_policy');
            $throttle = $c->get('identity.throttle_service');
            $sessions = $c->get('identity.session_service');
            \assert($connection instanceof TransactionalConnection && $hasher instanceof PasswordHasher && $policy instanceof PasswordPolicy && $throttle instanceof ThrottleService && $sessions instanceof SessionService);
            $recorder = $c->get('identity.audit_recorder');
            \assert($recorder instanceof AuditRecorder);

            return new ChangePassword(new TransactionManager($connection), new PgRepositoryFactory(), $policy, $hasher, $throttle, $sessions, new SystemClock(), $recorder);
        });
        $registration->singleton('identity.prune', static function (Container $c): PruneExpired {
            $connection = $c->get('core.database_connection');
            \assert($connection instanceof TransactionalConnection);

            return new PruneExpired(new TransactionManager($connection), new PgRepositoryFactory(), new SystemClock());
        });
        $registration->singleton('identity.authenticator', static function (Container $c): Authenticator {
            $connection = $c->get('core.database_connection');
            $sessions = $c->get('identity.session_service');
            \assert($connection instanceof TransactionalConnection && $sessions instanceof SessionService);

            $transactions = new TransactionManager($connection);

            // Cookie sessions and bearer tokens; the middleware refuses a request that has both.
            return new ChainAuthenticator([
                new SessionAuthenticator($sessions, $transactions, new PgRepositoryFactory()),
                new TokenAuthenticator($transactions, new PgRepositoryFactory(), new SystemClock()),
            ]);
        });
        $registration->singleton('identity.mfa_requirement', static function (Container $c): MfaRequirement {
            $connection = $c->get('core.database_connection');
            \assert($connection instanceof TransactionalConnection);

            return new TotpMfaRequirement(new TransactionManager($connection), new PgRepositoryFactory());
        });
        $registration->singleton('identity.access_tokens', static function (Container $c): AccessTokenService {
            $connection = $c->get('core.database_connection');
            $settings = $c->get('core.identity_settings');
            $mfa = $c->get('identity.mfa_requirement');
            $recorder = $c->get('identity.audit_recorder');
            \assert($connection instanceof TransactionalConnection && $settings instanceof IdentitySettings && $mfa instanceof MfaRequirement && $recorder instanceof AuditRecorder);
            $clock = new SystemClock();

            // A user with a confirmed TOTP enrolment must have passed the second factor to manage tokens.
            return new AccessTokenService(new TransactionManager($connection), new PgRepositoryFactory(), new RecentAuthentication($clock, $mfa), $clock, $settings->tokenMaxDays, $recorder);
        });
        $registration->singleton('identity.mfa', static function (Container $c): MfaService {
            $connection = $c->get('core.database_connection');
            $settings = $c->get('core.identity_settings');
            $mfa = $c->get('identity.mfa_requirement');
            $throttle = $c->get('identity.throttle_service');
            $hasher = $c->get('identity.password_hasher');
            $sessions = $c->get('identity.session_service');
            $revoker = $c->get('identity.credential_revoker');
            $recorder = $c->get('identity.audit_recorder');
            \assert($recorder instanceof AuditRecorder);
            \assert($connection instanceof TransactionalConnection && $settings instanceof IdentitySettings && $mfa instanceof MfaRequirement && $throttle instanceof ThrottleService);
            \assert($hasher instanceof PasswordHasher && $sessions instanceof SessionService && $revoker instanceof CredentialRevoker);
            $clock = new SystemClock();

            return new MfaService(
                new TransactionManager($connection),
                new PgRepositoryFactory(),
                new RecentAuthentication($clock, $mfa),
                $throttle,
                new TotpSecretCipher($settings->secretKey),
                new TotpCodeChecker(),
                $hasher,
                $sessions,
                $revoker,
                $clock,
                $settings->mfaIssuer,
                $recorder,
            );
        });
        $registration->singleton('identity.http.mfa_api', static function (Container $c): MfaApi {
            $mfa = $c->get('identity.mfa');
            $responses = $c->get('core.response_factory');
            $streams = $c->get('core.stream_factory');
            \assert($mfa instanceof MfaService && $responses instanceof ResponseFactoryInterface && $streams instanceof StreamFactoryInterface);

            return new MfaApi($mfa, $responses, $streams);
        });
        foreach ([
            'identity.mfa.verify' => ['POST', '/api/v1/auth/mfa', static fn(MfaApi $api): \Closure => $api->verify(...)],
            'identity.mfa.totp.begin' => ['POST', '/api/v1/auth/mfa/totp', static fn(MfaApi $api): \Closure => $api->begin(...)],
            'identity.mfa.totp.confirm' => ['POST', '/api/v1/auth/mfa/totp/confirm', static fn(MfaApi $api): \Closure => $api->confirm(...)],
            'identity.mfa.totp.disable' => ['DELETE', '/api/v1/auth/mfa/totp', static fn(MfaApi $api): \Closure => $api->disable(...)],
            'identity.mfa.recovery_codes.regenerate' => ['POST', '/api/v1/auth/mfa/recovery-codes', static fn(MfaApi $api): \Closure => $api->regenerateRecoveryCodes(...)],
        ] as $operationId => [$method, $path, $operation]) {
            $serviceId = 'identity.http.' . $operationId;
            $registration->singleton($serviceId, static function (Container $c) use ($operation): ApiOperation {
                $api = $c->get('identity.http.mfa_api');
                \assert($api instanceof MfaApi);

                return new ApiOperation($operation($api));
            });
            $registration->contribute(RouteCollector::REGISTRY, $operationId, new Route($method, $path, $operationId, self::OWNER, $serviceId));
        }
        $registration->singleton('identity.http.token_api', static function (Container $c): TokenApi {
            $tokens = $c->get('identity.access_tokens');
            $responses = $c->get('core.response_factory');
            $streams = $c->get('core.stream_factory');
            \assert($tokens instanceof AccessTokenService && $responses instanceof ResponseFactoryInterface && $streams instanceof StreamFactoryInterface);

            return new TokenApi($tokens, $responses, $streams);
        });
        foreach ([
            'identity.token.list' => ['GET', '/api/v1/auth/tokens', static fn(TokenApi $api): \Closure => $api->list(...)],
            'identity.token.create' => ['POST', '/api/v1/auth/tokens', static fn(TokenApi $api): \Closure => $api->create(...)],
            'identity.token.revoke' => ['DELETE', '/api/v1/auth/tokens/{id}', static fn(TokenApi $api): \Closure => $api->revoke(...)],
        ] as $operationId => [$method, $path, $operation]) {
            $serviceId = 'identity.http.' . $operationId;
            $registration->singleton($serviceId, static function (Container $c) use ($operation): ApiOperation {
                $api = $c->get('identity.http.token_api');
                \assert($api instanceof TokenApi);

                return new ApiOperation($operation($api));
            });
            $registration->contribute(RouteCollector::REGISTRY, $operationId, new Route($method, $path, $operationId, self::OWNER, $serviceId));
        }
        $registration->singleton('identity.origin_policy', static function (Container $c): OriginPolicy {
            $http = $c->get('core.http_settings');
            \assert($http instanceof HttpSettings);

            return new OriginPolicy($http->allowedOrigins);
        });
        $registration->singleton('identity.client_address_resolver', static function (Container $c): ClientAddressResolver {
            $http = $c->get('core.http_settings');
            \assert($http instanceof HttpSettings);

            return new ClientAddressResolver($http->trustedProxies);
        });
        $registration->singleton('identity.use_cases', static function (Container $c): IdentityUseCases {
            $connection = $c->get('core.database_connection');
            $hasher = $c->get('identity.password_hasher');
            $policy = $c->get('identity.password_policy');
            $revoker = $c->get('identity.credential_revoker');
            $recorder = $c->get('identity.audit_recorder');
            \assert($connection instanceof TransactionalConnection && $hasher instanceof PasswordHasher && $policy instanceof PasswordPolicy && $revoker instanceof CredentialRevoker && $recorder instanceof AuditRecorder);

            $transactions = new TransactionManager($connection);
            $repositories = new PgRepositoryFactory();
            $clock = new SystemClock();

            return new IdentityUseCases(
                new CreateUser($transactions, $repositories, $policy, $hasher, $clock, $recorder),
                new SetPassword($transactions, $repositories, $policy, $hasher, $revoker, $clock, $recorder),
                new DisableUser($transactions, $repositories, $revoker, $clock, $recorder),
                new IssuePasswordResetToken($transactions, $repositories, $clock, $recorder),
                new RedeemPasswordResetToken($transactions, $repositories, $policy, $hasher, $revoker, $clock, $recorder),
                new GetUser($transactions, $repositories),
                new ListUsers($transactions, $repositories),
            );
        });

        $registration->singleton('identity.http.api', static function (Container $c): AuthApi {
            $login = $c->get('identity.login');
            $change = $c->get('identity.change_password');
            $throttle = $c->get('identity.throttle_service');
            $addresses = $c->get('identity.client_address_resolver');
            $useCases = $c->get('identity.use_cases');
            $mfa = $c->get('identity.mfa_requirement');
            $enrolment = $c->get('identity.mfa_enrolment_policy');
            $logout = $c->get('identity.logout');
            $responses = $c->get('core.response_factory');
            $streams = $c->get('core.stream_factory');
            \assert($enrolment instanceof MfaEnrolmentPolicy && $logout instanceof Logout);
            \assert($login instanceof Login && $change instanceof ChangePassword && $throttle instanceof ThrottleService);
            \assert($addresses instanceof ClientAddressResolver && $useCases instanceof IdentityUseCases && $mfa instanceof MfaRequirement && $responses instanceof ResponseFactoryInterface && $streams instanceof StreamFactoryInterface);

            return new AuthApi($login, $change, $useCases->redeemResetToken, $throttle, $addresses, $responses, $streams, $mfa, $logout, $enrolment);
        });
        // operationId => [method, path, operation of AuthApi]; the fragment `openapi/identity.json` documents the same set,
        // and PublicOperations lists the anonymous ones by the same literal method and path.
        foreach ([
            'identity.login' => ['POST', '/api/v1/auth/login', static fn(AuthApi $api): \Closure => $api->login(...)],
            'identity.logout' => ['POST', '/api/v1/auth/logout', static fn(AuthApi $api): \Closure => $api->logout(...)],
            'identity.logout_all' => ['POST', '/api/v1/auth/logout-all', static fn(AuthApi $api): \Closure => $api->logoutAll(...)],
            'identity.session' => ['GET', '/api/v1/auth/session', static fn(AuthApi $api): \Closure => $api->session(...)],
            'identity.password.change' => ['POST', '/api/v1/auth/password', static fn(AuthApi $api): \Closure => $api->changePassword(...)],
            'identity.password.reset' => ['POST', '/api/v1/auth/password-reset', static fn(AuthApi $api): \Closure => $api->passwordReset(...)],
        ] as $operationId => [$method, $path, $operation]) {
            $serviceId = 'identity.http.' . $operationId;
            $registration->singleton($serviceId, static function (Container $c) use ($operation): ApiOperation {
                $api = $c->get('identity.http.api');
                \assert($api instanceof AuthApi);

                return new ApiOperation($operation($api));
            });
            $registration->contribute(RouteCollector::REGISTRY, $operationId, new Route($method, $path, $operationId, self::OWNER, $serviceId));
        }

        $useCases = function (): IdentityUseCases {
            $service = ($this->context ?? throw new \LogicException('The identity module is not booted.'))->service('identity.use_cases');
            \assert($service instanceof IdentityUseCases);

            return $service;
        };
        foreach ([
            'create' => new UserCreateCommand($useCases),
            'password_reset' => new UserPasswordResetCommand($useCases),
            'disable' => new UserDisableCommand($useCases),
            'list' => new UserListCommand($useCases),
            'show' => new UserShowCommand($useCases),
        ] as $key => $command) {
            $registration->contribute(self::CLI_REGISTRY, 'identity.user.' . $key, $command);
        }
        $tokens = function (): AccessTokenService {
            $service = ($this->context ?? throw new \LogicException('The identity module is not booted.'))->service('identity.access_tokens');
            \assert($service instanceof AccessTokenService);

            return $service;
        };
        $registration->contribute(self::CLI_REGISTRY, 'identity.user.token_list', new TokenListCommand($tokens));
        $registration->contribute(self::CLI_REGISTRY, 'identity.user.token_revoke', new TokenRevokeCommand($tokens));
        $registration->contribute(self::CLI_REGISTRY, 'identity.user.mfa_reset', new MfaResetCommand(function (): MfaService {
            $service = ($this->context ?? throw new \LogicException('The identity module is not booted.'))->service('identity.mfa');
            \assert($service instanceof MfaService);

            return $service;
        }));
        $roles = function (): RoleService {
            $service = ($this->context ?? throw new \LogicException('The identity module is not booted.'))->service('identity.role_service');
            \assert($service instanceof RoleService);

            return $service;
        };
        foreach ([
            'identity.user.role_grant' => new UserRoleGrantCommand($roles),
            'identity.user.role_revoke' => new UserRoleRevokeCommand($roles),
            'identity.role.list' => new RoleListCommand($roles),
            'identity.role.permission_add' => new RolePermissionAddCommand($roles),
            'identity.role.permission_remove' => new RolePermissionRemoveCommand($roles),
        ] as $key => $command) {
            $registration->contribute(self::CLI_REGISTRY, $key, $command);
        }
        $registration->contribute(self::CLI_REGISTRY, 'identity.audit_list', new AuditListCommand(function (): AuditQueryService {
            $service = ($this->context ?? throw new \LogicException('The identity module is not booted.'))->service('identity.audit_query');
            \assert($service instanceof AuditQueryService);

            return $service;
        }));
        $registration->contribute(self::CLI_REGISTRY, 'identity.prune', new PruneCommand(function (): PruneExpired {
            $service = ($this->context ?? throw new \LogicException('The identity module is not booted.'))->service('identity.prune');
            \assert($service instanceof PruneExpired);

            return $service;
        }));
    }

    public function boot(ModuleContext $context): void
    {
        $this->context = $context;
    }
}
