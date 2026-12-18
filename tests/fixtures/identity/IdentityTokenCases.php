<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Application\AccessTokenService;
use ChartaVacua\Identity\Application\IdentityUseCases;
use ChartaVacua\Identity\Application\RecentAuthentication;
use ChartaVacua\Identity\Application\SessionService;
use ChartaVacua\Identity\Application\StoredCredentialRevoker;
use ChartaVacua\Identity\Auth\Authenticator;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Auth\TokenAuthenticator;
use ChartaVacua\Identity\Domain\Token\TokenSecret;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\Infrastructure\Persistence\PgRepositoryFactory;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/IdentityDatabase.php';
require_once __DIR__ . '/IdentityKit.php';
require_once __DIR__ . '/../kernel/Support.php';

/**
 * Personal access tokens on a real engine with a controllable clock (ADR-025 section 5): migration 0003,
 * issue, list, revoke, the recent-authentication rule, bearer authentication, the `last_used_at` throttle and
 * revocation on disable (but not on a password change). Concrete classes name the engine.
 */
abstract class IdentityTokenCases extends TestCase
{
    private const string PASSWORD = 'correct horse battery staple';

    private static ?IdentityDatabase $db = null;

    private FixedClock $clock;
    private User $user;
    private AccessTokenService $service;
    private Authenticator $authenticator;

    abstract protected static function dsnVariable(): string;

    public static function setUpBeforeClass(): void
    {
        self::$db = IdentityDatabase::create(static::dsnVariable());
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->drop();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::db()->clear();
        $this->clock = new FixedClock();
        $this->user = $this->useCases()->createUser->execute('editor', null, 'Editor', self::PASSWORD);
        $this->service = $this->service();
        $this->authenticator = new TokenAuthenticator(new TransactionManager(self::connection()), new PgRepositoryFactory(), $this->clock);
    }

    private static function db(): IdentityDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    private static function connection(): PdoConnection
    {
        return self::db()->connection();
    }

    private function service(int $maxDays = 365): AccessTokenService
    {
        return new AccessTokenService(new TransactionManager(self::connection()), new PgRepositoryFactory(), new RecentAuthentication($this->clock), $this->clock, $maxDays, IdentityKit::audit(new TransactionManager(self::connection()), $this->clock));
    }

    private function useCases(): IdentityUseCases
    {
        return IdentityKit::useCases(self::connection(), $this->clock, new StoredCredentialRevoker(new PgRepositoryFactory(), $this->clock));
    }

    /** A browser-session principal that authenticated `$ageSeconds` ago. */
    private function sessionPrincipal(?User $user = null, int $ageSeconds = 0): Principal
    {
        $user ??= $this->user;

        return new Principal(
            PrincipalKind::User,
            $user->id,
            $user->username->value,
            $user->displayName,
            Uuid::generate()->toString(),
            $this->clock->now()->modify(sprintf('-%d seconds', $ageSeconds)),
            true,
            'csrf-value',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(string $id): array
    {
        $row = self::connection()->fetchOne("SELECT *, encode(token_hash, 'hex') AS hash_hex, CAST(permissions AS text) AS permissions_text FROM cv_identity_token WHERE id = :id", ['id' => $id]);
        self::assertNotNull($row);

        return $row;
    }

    /** One timestamp column of a token row as text (null when NULL); the column name is a fixed literal of the tests. */
    private function column(string $id, string $column): ?string
    {
        self::assertContains($column, ['last_used_at', 'revoked_at', 'expires_at']);
        $row = self::connection()->fetchOne("SELECT CAST({$column} AS text) AS value FROM cv_identity_token WHERE id = :id", ['id' => $id]);
        self::assertNotNull($row);
        $value = $row['value'];

        return is_string($value) ? $value : null;
    }

    private function bearer(string $value): ServerRequest
    {
        return new ServerRequest('GET', '/api/v1/contents', ['Authorization' => 'Bearer ' . $value]);
    }

    private static function failureOf(\Closure $work): IdentityErrorCode
    {
        try {
            $work();
        } catch (IdentityException $e) {
            return $e->identityCode;
        }
        self::fail('Expected an identity failure.');
    }

    private static function sqlState(\Closure $work): string
    {
        try {
            $work();
        } catch (DatabaseException $e) {
            return (string) $e->sqlState;
        }
        self::fail('Expected a database failure.');
    }

    // ----------------------------------------------------------------- issue

    #[Test]
    public function issueStoresTheHashAndThePrefixButNeverTheTokenString(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci runner', null, null, null);
        $value = $issued->value();

        self::assertTrue(TokenSecret::isWellFormed($value));
        $row = self::row($issued->token->id->toString());
        self::assertSame(bin2hex(hash('sha256', $value, true)), $row['hash_hex']);
        self::assertSame(substr($value, 0, 12), $row['prefix']);
        self::assertSame($issued->token->prefix, $row['prefix']);
        self::assertSame('ci runner', $row['name']);
        self::assertNull($row['permissions']);
        self::assertNull($row['last_used_at']);
        self::assertNull($row['revoked_at']);
        // The token string is in no column of the table.
        $all = self::connection()->fetchAll("SELECT CAST(t AS text) AS line FROM cv_identity_token t");
        foreach ($all as $line) {
            self::assertStringNotContainsString(substr($value, 12), (string) $line['line']);
        }
        self::assertStringNotContainsString($value, print_r($issued, true));
        self::assertStringNotContainsString($value, var_export($issued->__debugInfo(), true));
    }

    #[Test]
    public function theDefaultExpiryIs90DaysAndAGivenNumberOfDaysIsUsed(): void
    {
        $default = $this->service->issue($this->sessionPrincipal(), 'a', null, null, null);
        $thirty = $this->service->issue($this->sessionPrincipal(), 'b', 30, null, null);
        $max = $this->service->issue($this->sessionPrincipal(), 'c', 365, null, null);

        self::assertEquals($this->clock->now()->modify('+90 days'), $default->token->expiresAt);
        self::assertEquals($this->clock->now()->modify('+30 days'), $thirty->token->expiresAt);
        self::assertEquals($this->clock->now()->modify('+365 days'), $max->token->expiresAt);
        self::assertSame(
            $this->clock->now()->modify('+30 days')->getTimestamp(),
            (new \DateTimeImmutable($this->column($thirty->token->id->toString(), 'expires_at') ?? ''))->getTimestamp(),
        );
    }

    #[Test]
    public function aLowerConfiguredMaximumCapsTheDefaultAndTheRequest(): void
    {
        $service = $this->service(30);

        self::assertEquals($this->clock->now()->modify('+30 days'), $service->issue($this->sessionPrincipal(), 'a', null, null, null)->token->expiresAt);
        self::assertSame(IdentityErrorCode::TokenInvalidExpiry, self::failureOf(fn() => $service->issue($this->sessionPrincipal(), 'b', 31, null, null)));
    }

    #[Test]
    public function aDateCanReplaceTheDays(): void
    {
        $date = $this->clock->now()->modify('+10 days');
        $issued = $this->service->issue($this->sessionPrincipal(), 'dated', null, $date, null);

        self::assertEquals($date, $issued->token->expiresAt);
    }

    /**
     * @return iterable<string, array{?int, ?string}>
     */
    public static function badExpiries(): iterable
    {
        yield 'zero days' => [0, null];
        yield 'negative days' => [-5, null];
        yield 'over the maximum' => [366, null];
        yield 'date in the past' => [null, '-1 second'];
        yield 'date now' => [null, '+0 seconds'];
        yield 'date over the maximum' => [null, '+366 days'];
        yield 'days and date' => [30, '+10 days'];
    }

    #[Test]
    #[DataProvider('badExpiries')]
    public function anInvalidExpiryIsRefusedAndNothingIsStored(?int $days, ?string $shift): void
    {
        $date = $shift === null ? null : $this->clock->now()->modify($shift);

        self::assertSame(IdentityErrorCode::TokenInvalidExpiry, self::failureOf(fn() => $this->service->issue($this->sessionPrincipal(), 'x', $days, $date, null)));
        self::assertSame(0, (int) (self::connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_token')['n'] ?? -1));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badNames(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ["  \t "];
        yield 'too long' => [str_repeat('a', 101)];
        yield 'control character' => ["bad\x00name"];
        yield 'newline inside' => ["two\nlines"];
        yield 'invalid utf-8' => ["bad\xFFname"];
    }

    #[Test]
    #[DataProvider('badNames')]
    public function anInvalidNameIsRefused(string $name): void
    {
        self::assertSame(IdentityErrorCode::TokenInvalidName, self::failureOf(fn() => $this->service->issue($this->sessionPrincipal(), $name, null, null, null)));
    }

    #[Test]
    public function aNameOf100MultibyteCharactersIsAccepted(): void
    {
        $name = str_repeat("\u{e9}", 100);

        self::assertSame($name, $this->service->issue($this->sessionPrincipal(), $name, null, null, null)->token->name);
    }

    #[Test]
    public function permissionsAreStoredSortedAndWithoutDuplicates(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'p', null, null, ['content.item.update', 'content.item.read', 'content.item.read']);
        $row = self::row($issued->token->id->toString());

        self::assertSame(['content.item.read', 'content.item.update'], $issued->token->permissions);
        self::assertSame('["content.item.read", "content.item.update"]', $row['permissions_text']);
        self::assertSame(['content.item.read', 'content.item.update'], $this->service->listOwn($this->sessionPrincipal())[0]->permissions);
    }

    #[Test]
    public function anEmptyListIsDifferentFromNoList(): void
    {
        $none = $this->service->issue($this->sessionPrincipal(), 'none', null, null, [])->token;
        $all = $this->service->issue($this->sessionPrincipal(), 'all', null, null, null)->token;

        self::assertSame([], $none->permissions);
        self::assertNull($all->permissions);
        self::assertSame('[]', self::row($none->id->toString())['permissions_text']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badPermissions(): iterable
    {
        yield 'two segments' => ['content.read'];
        yield 'four segments' => ['content.item.update.own'];
        yield 'upper case' => ['Content.item.read'];
        yield 'hyphen' => ['content.item.read-all'];
        yield 'empty' => [''];
        yield 'wildcard' => ['content.*.read'];
        yield 'leading digit' => ['content.item.1read'];
        yield 'space' => ['content.item.read '];
        yield 'trailing newline' => ["content.item.read\n"];
    }

    #[Test]
    #[DataProvider('badPermissions')]
    public function aMalformedPermissionIsRefused(string $permission): void
    {
        self::assertSame(IdentityErrorCode::TokenInvalidPermission, self::failureOf(fn() => $this->service->issue($this->sessionPrincipal(), 'p', null, null, [$permission])));
    }

    #[Test]
    public function moreThan100PermissionsAreRefused(): void
    {
        $many = array_map(static fn(int $i): string => 'content.item.action_' . $i, range(1, 101));

        self::assertSame(IdentityErrorCode::TokenInvalidPermission, self::failureOf(fn() => $this->service->issue($this->sessionPrincipal(), 'p', null, null, $many)));
        self::assertCount(100, $this->service->issue($this->sessionPrincipal(), 'p', null, null, array_slice($many, 0, 100))->token->permissions ?? []);
    }

    // --------------------------------------------------- recent authentication

    #[Test]
    public function issueListAndRevokeNeedARecentSession(): void
    {
        $fresh = $this->service->issue($this->sessionPrincipal(ageSeconds: 9 * 60), 'ok', null, null, null);
        self::assertCount(1, $this->service->listOwn($this->sessionPrincipal(ageSeconds: 9 * 60)));
        $this->service->revokeOwn($this->sessionPrincipal(ageSeconds: 9 * 60), $fresh->token->id);

        $stale = $this->sessionPrincipal(ageSeconds: 11 * 60);
        self::assertSame(IdentityErrorCode::AuthReauthenticationRequired, self::failureOf(fn() => $this->service->issue($stale, 'no', null, null, null)));
        self::assertSame(IdentityErrorCode::AuthReauthenticationRequired, self::failureOf(fn() => $this->service->listOwn($stale)));
        self::assertSame(IdentityErrorCode::AuthReauthenticationRequired, self::failureOf(fn() => $this->service->revokeOwn($stale, $fresh->token->id)));
        self::assertSame(1, (int) (self::connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_token')['n'] ?? -1));
    }

    #[Test]
    public function aBearerPrincipalCannotManageTokens(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'a', null, null, null);
        $result = $this->authenticator->authenticate($this->bearer($issued->value()));
        $bearer = $result->principal;
        self::assertNotNull($bearer);

        self::assertSame(IdentityErrorCode::AuthReauthenticationRequired, self::failureOf(fn() => $this->service->issue($bearer, 'b', null, null, null)));
        self::assertSame(IdentityErrorCode::AuthReauthenticationRequired, self::failureOf(fn() => $this->service->listOwn($bearer)));
        self::assertSame(IdentityErrorCode::AuthReauthenticationRequired, self::failureOf(fn() => $this->service->revokeOwn($bearer, $issued->token->id)));
        self::assertNull($this->column($issued->token->id->toString(), 'revoked_at'));
    }

    // ------------------------------------------------------- list and revoke

    #[Test]
    public function listOwnReturnsOnlyOwnNotRevokedTokensNewestFirst(): void
    {
        $other = $this->useCases()->createUser->execute('other', null, 'Other', self::PASSWORD);
        $first = $this->service->issue($this->sessionPrincipal(), 'first', null, null, null)->token;
        $this->clock->advance(5);
        $second = $this->service->issue($this->sessionPrincipal(), 'second', null, null, null)->token;
        $this->clock->advance(5);
        $gone = $this->service->issue($this->sessionPrincipal(), 'gone', null, null, null)->token;
        $this->service->issue($this->sessionPrincipal($other), 'foreign', null, null, null);
        $this->service->revokeOwn($this->sessionPrincipal(), $gone->id);

        $names = array_map(static fn($t): string => $t->name, $this->service->listOwn($this->sessionPrincipal()));

        self::assertSame(['second', 'first'], $names);
        self::assertSame([$second->id->toString(), $first->id->toString()], array_map(static fn($t): string => $t->id->toString(), $this->service->listOwn($this->sessionPrincipal())));
    }

    #[Test]
    public function aTokenOfAnotherUserLooksLikeAMissingToken(): void
    {
        $other = $this->useCases()->createUser->execute('other', null, 'Other', self::PASSWORD);
        $foreign = $this->service->issue($this->sessionPrincipal($other), 'foreign', null, null, null)->token;

        self::assertSame(IdentityErrorCode::TokenNotFound, self::failureOf(fn() => $this->service->revokeOwn($this->sessionPrincipal(), $foreign->id)));
        self::assertSame(IdentityErrorCode::TokenNotFound, self::failureOf(fn() => $this->service->revokeOwn($this->sessionPrincipal(), Uuid::generate())));
        self::assertNull($this->column($foreign->id->toString(), 'revoked_at'));
    }

    #[Test]
    public function revokingTwiceKeepsTheFirstRevocationTime(): void
    {
        $token = $this->service->issue($this->sessionPrincipal(), 'x', null, null, null)->token;
        $this->service->revokeOwn($this->sessionPrincipal(), $token->id);
        $first = $this->column($token->id->toString(), 'revoked_at');
        $this->clock->advance(30);
        $this->service->revokeOwn($this->sessionPrincipal(), $token->id);

        self::assertNotNull($first);
        self::assertSame($first, $this->column($token->id->toString(), 'revoked_at'));
    }

    #[Test]
    public function theOperatorSeesRevokedTokensAndCanRevokeAnyToken(): void
    {
        $kept = $this->service->issue($this->sessionPrincipal(), 'kept', null, null, null)->token;
        $gone = $this->service->issue($this->sessionPrincipal(), 'gone', null, null, null)->token;
        $this->service->revokeOwn($this->sessionPrincipal(), $gone->id);

        self::assertCount(2, $this->service->listForUsername('editor'));
        $this->service->revokeById($kept->id);
        self::assertNotNull($this->column($kept->id->toString(), 'revoked_at'));
        self::assertSame(IdentityErrorCode::TokenNotFound, self::failureOf(fn() => $this->service->revokeById(Uuid::generate())));
        self::assertSame(IdentityErrorCode::UserNotFound, self::failureOf(fn() => $this->service->listForUsername('ghost')));
    }

    // -------------------------------------------------------- authentication

    #[Test]
    public function aValidTokenAuthenticatesAsATokenPrincipalWithItsPermissions(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci', null, null, ['content.item.read']);
        $result = $this->authenticator->authenticate($this->bearer($issued->value()));
        $principal = $result->principal;

        self::assertNotNull($principal);
        self::assertSame(PrincipalKind::Token, $principal->kind);
        self::assertTrue($principal->mfaSatisfied);
        self::assertFalse($principal->isSession());
        self::assertNull($principal->csrfToken());
        self::assertTrue($principal->userId->equals($this->user->id));
        self::assertSame($issued->token->id->toString(), $principal->credentialId);
        self::assertSame(['content.item.read'], $principal->tokenPermissions);
        self::assertSame('editor', $principal->username);
    }

    #[Test]
    public function aTokenWithoutAListGivesANullPermissionList(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci', null, null, null);

        self::assertNull($this->authenticator->authenticate($this->bearer($issued->value()))->principal?->tokenPermissions);
    }

    #[Test]
    public function noAuthorizationHeaderOrAnotherSchemeIsAnonymous(): void
    {
        $none = $this->authenticator->authenticate(new ServerRequest('GET', '/api/v1/contents'));
        $basic = $this->authenticator->authenticate(new ServerRequest('GET', '/api/v1/contents', ['Authorization' => 'Basic dXNlcjpwYXNz']));

        foreach ([$none, $basic] as $result) {
            self::assertNull($result->principal);
            self::assertNull($result->failure);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badBearerValues(): iterable
    {
        yield 'empty' => [''];
        yield 'not a token' => ['abc'];
        yield 'session-like value' => [str_repeat('a', 43)];
        yield 'wrong prefix' => ['ghp_' . str_repeat('a', 45)];
        yield 'too short' => ['cvpat_' . str_repeat('a', 42)];
        yield 'too long' => ['cvpat_' . str_repeat('a', 44)];
        yield 'well formed but unknown' => ['cvpat_' . str_repeat('A', 43)];
        yield 'with a space inside' => ['cvpat_ ' . str_repeat('a', 42)];
    }

    #[Test]
    #[DataProvider('badBearerValues')]
    public function aMalformedOrUnknownBearerValueIsInvalid(string $value): void
    {
        $result = $this->authenticator->authenticate($this->bearer($value));

        self::assertNull($result->principal);
        self::assertSame(IdentityErrorCode::TokenInvalid, $result->failure);
    }

    #[Test]
    public function aBearerHeaderWithoutAValueIsInvalid(): void
    {
        $result = $this->authenticator->authenticate(new ServerRequest('GET', '/api/v1/contents', ['Authorization' => 'Bearer']));

        self::assertSame(IdentityErrorCode::TokenInvalid, $result->failure);
    }

    #[Test]
    public function twoBearerHeadersAreInvalidEvenWhenOneIsGood(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci', null, null, null);
        $request = new ServerRequest('GET', '/api/v1/contents', ['Authorization' => ['Bearer ' . $issued->value(), 'Bearer ' . $issued->value()]]);

        self::assertSame(IdentityErrorCode::TokenInvalid, $this->authenticator->authenticate($request)->failure);
    }

    #[Test]
    public function aTokenStopsWorkingAtItsExpiry(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci', 1, null, null);

        $this->clock->advance(86400 - 1);
        self::assertNotNull($this->authenticator->authenticate($this->bearer($issued->value()))->principal);
        $this->clock->advance(1);
        $result = $this->authenticator->authenticate($this->bearer($issued->value()));
        self::assertNull($result->principal);
        self::assertSame(IdentityErrorCode::TokenInvalid, $result->failure);
    }

    #[Test]
    public function aRevokedTokenGivesTheSameFailureAsAnUnknownOne(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci', null, null, null);
        $this->service->revokeOwn($this->sessionPrincipal(), $issued->token->id);

        $revoked = $this->authenticator->authenticate($this->bearer($issued->value()));
        $unknown = $this->authenticator->authenticate($this->bearer(TokenSecret::generate()));

        self::assertSame(IdentityErrorCode::TokenInvalid, $revoked->failure);
        self::assertSame($unknown->failure, $revoked->failure);
        self::assertNull($revoked->principal);
    }

    #[Test]
    public function aDisabledUsersTokenIsInvalid(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci', null, null, null);
        // The plain use cases (no revocation) leave the token row alone: the status check alone must refuse it.
        IdentityKit::useCases(self::connection(), $this->clock)->disableUser->execute('editor');

        self::assertNull($this->column($issued->token->id->toString(), 'revoked_at'));
        self::assertSame(IdentityErrorCode::TokenInvalid, $this->authenticator->authenticate($this->bearer($issued->value()))->failure);
    }

    #[Test]
    public function lastUsedIsWrittenAtMostOncePerMinute(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci', null, null, null);
        $id = $issued->token->id->toString();
        $before = $this->column($id, 'last_used_at');
        self::assertNull($before);

        $this->authenticator->authenticate($this->bearer($issued->value()));
        $first = $this->column($id, 'last_used_at');
        self::assertNotNull($first);

        $this->clock->advance(30);
        $this->authenticator->authenticate($this->bearer($issued->value()));
        self::assertSame($first, $this->column($id, 'last_used_at'), 'No write inside the minute.');

        $this->clock->advance(30);
        $this->authenticator->authenticate($this->bearer($issued->value()));
        $second = $this->column($id, 'last_used_at');
        self::assertNotSame($first, $second, 'A write after 60 seconds.');
        self::assertSame(
            $this->clock->now()->getTimestamp(),
            (new \DateTimeImmutable($second))->getTimestamp(),
        );
    }

    #[Test]
    public function aFailedAuthenticationWritesNothing(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci', 1, null, null);
        $this->clock->advance(2 * 86400);
        $this->authenticator->authenticate($this->bearer($issued->value()));

        self::assertNull($this->column($issued->token->id->toString(), 'last_used_at'));
    }

    // ------------------------------------------------------------ revocation

    #[Test]
    public function disablingAUserRevokesSessionsAndTokens(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci', null, null, null);
        $sessions = new SessionService(new TransactionManager(self::connection()), new PgRepositoryFactory(), $this->clock, 30, 12);
        $sessions->start($this->user->id);

        $this->useCases()->disableUser->execute('editor');

        self::assertNotNull($this->column($issued->token->id->toString(), 'revoked_at'));
        self::assertSame(0, (int) (self::connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_session')['n'] ?? -1));
        self::assertSame(IdentityErrorCode::TokenInvalid, $this->authenticator->authenticate($this->bearer($issued->value()))->failure);
    }

    #[Test]
    public function disablingOneUserLeavesTheTokensOfOthersAlone(): void
    {
        $other = $this->useCases()->createUser->execute('other', null, 'Other', self::PASSWORD);
        $mine = $this->service->issue($this->sessionPrincipal(), 'mine', null, null, null);
        $theirs = $this->service->issue($this->sessionPrincipal($other), 'theirs', null, null, null);

        $this->useCases()->disableUser->execute('editor');

        self::assertNotNull($this->column($mine->token->id->toString(), 'revoked_at'));
        self::assertNull($this->column($theirs->token->id->toString(), 'revoked_at'));
        self::assertNotNull($this->authenticator->authenticate($this->bearer($theirs->value()))->principal);
    }

    #[Test]
    public function aPasswordSetByAnAdministratorEndsSessionsButKeepsTokens(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci', null, null, null);
        $sessions = new SessionService(new TransactionManager(self::connection()), new PgRepositoryFactory(), $this->clock, 30, 12);
        $sessions->start($this->user->id);

        $this->useCases()->setPassword->execute('editor', 'another long synthetic phrase 42');

        self::assertSame(0, (int) (self::connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_session')['n'] ?? -1));
        self::assertNull($this->column($issued->token->id->toString(), 'revoked_at'));
        self::assertNotNull($this->authenticator->authenticate($this->bearer($issued->value()))->principal);
    }

    #[Test]
    public function aPasswordResetEndsSessionsButKeepsTokens(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci', null, null, null);
        $sessions = new SessionService(new TransactionManager(self::connection()), new PgRepositoryFactory(), $this->clock, 30, 12);
        $sessions->start($this->user->id);
        $reset = $this->useCases()->issueResetToken->execute('editor');

        $this->useCases()->redeemResetToken->execute($reset->token, 'another long synthetic phrase 42');

        self::assertSame(0, (int) (self::connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_session')['n'] ?? -1));
        self::assertNull($this->column($issued->token->id->toString(), 'revoked_at'));
        self::assertNotNull($this->authenticator->authenticate($this->bearer($issued->value()))->principal);
    }

    #[Test]
    public function aFailedDisableRollsTheRevocationBack(): void
    {
        $issued = $this->service->issue($this->sessionPrincipal(), 'ci', null, null, null);
        $failing = IdentityKit::useCases(self::connection(), $this->clock, new RecordingRevoker(fail: true));

        try {
            $failing->disableUser->execute('editor');
            self::fail('The revoker failure must propagate.');
        } catch (\RuntimeException) {
        }

        self::assertNull($this->column($issued->token->id->toString(), 'revoked_at'));
        self::assertSame('active', $this->useCases()->getUser->execute('editor')->status->value);
    }

    // ------------------------------------------------------ migration 0003

    /**
     * @param array<string, string|null> $overrides
     */
    private function insertRaw(string $userId, array $overrides = []): void
    {
        /** @var array<string, string|null> $row */
        $row = [
            'id' => Uuid::generate()->toString(),
            'user' => $userId,
            'name' => 'raw',
            'prefix' => 'cvpat_abcdef',
            'hash' => bin2hex(random_bytes(32)),
            'permissions' => null,
            'created' => '2026-12-13 10:00:00+00',
            'expires' => '2026-12-14 10:00:00+00',
            ...$overrides,
        ];
        self::connection()->execute(
            "INSERT INTO cv_identity_token (id, user_id, name, prefix, token_hash, permissions, created_at, expires_at)
             VALUES (:id, :user, :name, :prefix, decode(:hash, 'hex'), CAST(:permissions AS jsonb), CAST(:created AS timestamptz), CAST(:expires AS timestamptz))",
            $row,
        );
    }

    #[Test]
    public function theTableRejectsBadRows(): void
    {
        $user = $this->user->id->toString();
        $hash = bin2hex(random_bytes(32));
        $this->insertRaw($user, ['hash' => $hash]);

        self::assertSame('23505', self::sqlState(fn() => $this->insertRaw($user, ['hash' => $hash])), 'hash unique');
        self::assertSame('23514', self::sqlState(fn() => $this->insertRaw($user, ['hash' => bin2hex(random_bytes(31))])), 'hash length');
        self::assertSame('23514', self::sqlState(fn() => $this->insertRaw($user, ['name' => ''])), 'empty name');
        self::assertSame('23514', self::sqlState(fn() => $this->insertRaw($user, ['name' => str_repeat('a', 101)])), 'long name');
        self::assertSame('23514', self::sqlState(fn() => $this->insertRaw($user, ['prefix' => 'cvpat_abcde'])), 'short prefix');
        self::assertSame('23514', self::sqlState(fn() => $this->insertRaw($user, ['prefix' => 'xvpat_abcdef'])), 'wrong prefix');
        self::assertSame('23514', self::sqlState(fn() => $this->insertRaw($user, ['permissions' => '{"a": 1}'])), 'permissions not an array');
        self::assertSame('23514', self::sqlState(fn() => $this->insertRaw($user, ['expires' => '2026-12-13 10:00:00+00'])), 'expiry not after creation');
        self::assertSame('23503', self::sqlState(fn() => $this->insertRaw(Uuid::generate()->toString())), 'unknown user');
    }

    #[Test]
    public function twoTokensMayShareAPrefix(): void
    {
        $user = $this->user->id->toString();
        $this->insertRaw($user);
        $this->insertRaw($user);

        self::assertSame(2, (int) (self::connection()->fetchOne("SELECT count(*) AS n FROM cv_identity_token WHERE prefix = 'cvpat_abcdef'")['n'] ?? -1));
    }

    #[Test]
    public function deletingAUserDeletesTheTokens(): void
    {
        $this->service->issue($this->sessionPrincipal(), 'ci', null, null, null);
        self::connection()->execute('DELETE FROM cv_identity_user WHERE id = :id', ['id' => $this->user->id->toString()]);

        self::assertSame(0, (int) (self::connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_token')['n'] ?? -1));
    }
}
