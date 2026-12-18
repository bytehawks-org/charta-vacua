<?php

declare(strict_types=1);

namespace ChartaVacua\Identity;

use ChartaVacua\Database\TransactionalConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Application\ChangePassword;
use ChartaVacua\Identity\Application\CreateUser;
use ChartaVacua\Identity\Application\CredentialRevoker;
use ChartaVacua\Identity\Application\DisableUser;
use ChartaVacua\Identity\Application\GetUser;
use ChartaVacua\Identity\Application\IdentityUseCases;
use ChartaVacua\Identity\Application\IssuePasswordResetToken;
use ChartaVacua\Identity\Application\ListUsers;
use ChartaVacua\Identity\Application\Login;
use ChartaVacua\Identity\Application\MfaRequirement;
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

    public function register(ModuleRegistration $registration): void
    {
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

            return new Login(new TransactionManager($connection), new PgRepositoryFactory(), $hasher, $throttle, $sessions, new SystemClock());
        });
        $registration->singleton('identity.change_password', static function (Container $c): ChangePassword {
            $connection = $c->get('core.database_connection');
            $hasher = $c->get('identity.password_hasher');
            $policy = $c->get('identity.password_policy');
            $throttle = $c->get('identity.throttle_service');
            $sessions = $c->get('identity.session_service');
            \assert($connection instanceof TransactionalConnection && $hasher instanceof PasswordHasher && $policy instanceof PasswordPolicy && $throttle instanceof ThrottleService && $sessions instanceof SessionService);

            return new ChangePassword(new TransactionManager($connection), new PgRepositoryFactory(), $policy, $hasher, $throttle, $sessions, new SystemClock());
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
            \assert($connection instanceof TransactionalConnection && $settings instanceof IdentitySettings && $mfa instanceof MfaRequirement);
            $clock = new SystemClock();

            // A user with a confirmed TOTP enrolment must have passed the second factor to manage tokens.
            return new AccessTokenService(new TransactionManager($connection), new PgRepositoryFactory(), new RecentAuthentication($clock, $mfa), $clock, $settings->tokenMaxDays);
        });
        $registration->singleton('identity.mfa', static function (Container $c): MfaService {
            $connection = $c->get('core.database_connection');
            $settings = $c->get('core.identity_settings');
            $mfa = $c->get('identity.mfa_requirement');
            $throttle = $c->get('identity.throttle_service');
            $hasher = $c->get('identity.password_hasher');
            $sessions = $c->get('identity.session_service');
            $revoker = $c->get('identity.credential_revoker');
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
            \assert($connection instanceof TransactionalConnection && $hasher instanceof PasswordHasher && $policy instanceof PasswordPolicy && $revoker instanceof CredentialRevoker);

            $transactions = new TransactionManager($connection);
            $repositories = new PgRepositoryFactory();
            $clock = new SystemClock();

            return new IdentityUseCases(
                new CreateUser($transactions, $repositories, $policy, $hasher, $clock),
                new SetPassword($transactions, $repositories, $policy, $hasher, $revoker, $clock),
                new DisableUser($transactions, $repositories, $revoker, $clock),
                new IssuePasswordResetToken($transactions, $repositories, $clock),
                new RedeemPasswordResetToken($transactions, $repositories, $policy, $hasher, $revoker, $clock),
                new GetUser($transactions, $repositories),
                new ListUsers($transactions, $repositories),
            );
        });

        $registration->singleton('identity.http.api', static function (Container $c): AuthApi {
            $login = $c->get('identity.login');
            $change = $c->get('identity.change_password');
            $sessions = $c->get('identity.session_service');
            $throttle = $c->get('identity.throttle_service');
            $addresses = $c->get('identity.client_address_resolver');
            $useCases = $c->get('identity.use_cases');
            $mfa = $c->get('identity.mfa_requirement');
            $responses = $c->get('core.response_factory');
            $streams = $c->get('core.stream_factory');
            \assert($login instanceof Login && $change instanceof ChangePassword && $sessions instanceof SessionService && $throttle instanceof ThrottleService);
            \assert($addresses instanceof ClientAddressResolver && $useCases instanceof IdentityUseCases && $mfa instanceof MfaRequirement && $responses instanceof ResponseFactoryInterface && $streams instanceof StreamFactoryInterface);

            return new AuthApi($login, $change, $useCases->redeemResetToken, $sessions, $throttle, $addresses, $responses, $streams, $mfa);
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
