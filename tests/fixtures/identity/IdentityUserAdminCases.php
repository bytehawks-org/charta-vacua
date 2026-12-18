<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Core\Application;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Application\LastAdminGuard;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\Infrastructure\Persistence\PgRepositoryFactory;
use ChartaVacua\Tests\Fixtures\Content\ContentDatabase;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use Nyholm\Psr7\ServerRequest;
use OTPHP\InternalClock;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__ . '/../content/ContentDatabase.php';
require_once __DIR__ . '/../core/Support.php';
require_once __DIR__ . '/../kernel/Support.php';
require_once __DIR__ . '/IdentityKit.php';

/**
 * The admin API of users, roles, reset tokens, MFA reset and the tokens of other users (E15_T003), through `Application`.
 * Users: `boss` and `boss2` are administrators, `eddy` is an editor, `plain` has no role. Concrete classes name the engine.
 */
abstract class IdentityUserAdminCases extends TestCase
{
    private const string ORIGIN = 'https://cms.example.com';
    private const string PASSWORD = 'correct horse battery staple';
    private const string NEW_PASSWORD = 'another long synthetic phrase 42';
    private const string NIL = '00000000-0000-0000-0000-000000000000';

    private static ?ContentDatabase $db = null;

    private ProjectRoot $project;
    private Application $app;

    abstract protected static function dsnVariable(): string;

    public static function setUpBeforeClass(): void
    {
        self::$db = ContentDatabase::create(static::dsnVariable());
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->drop();
        self::$db = null;
    }

    protected function setUp(): void
    {
        $db = self::db();
        $db->clear();
        $db->connection()->execute("DELETE FROM cv_identity_role_permission WHERE role_key = 'reader' AND permission LIKE 'identity.%'");
        $this->project = new ProjectRoot();
        $this->project->config('{"i18n": {"supported_locales": ["en", "it"]}, "content": {"locales": ["en", "it"], "default_locale": "en"}, "http": {"allowed_origins": ["' . self::ORIGIN . '"]}, "identity": {"mfa": {"required_roles": []}}}');
        $this->app = new Application($this->project->dir, [
            ...$db->env(),
            'CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST' => '64',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__TIME_COST' => '1',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS' => '1',
        ], static function (string $line): void {});
        $useCases = IdentityKit::useCases($db->connection(), new FixedClock());
        foreach (['boss' => 'admin', 'boss2' => 'admin', 'eddy' => 'editor', 'plain' => null] as $name => $role) {
            $useCases->createUser->execute($name, $name . '@example.com', ucfirst($name), self::PASSWORD);
            if ($role !== null) {
                $db->connection()->execute('INSERT INTO cv_identity_user_role (user_id, role_key) SELECT id, :role FROM cv_identity_user WHERE username = :name', ['role' => $role, 'name' => $name]);
            }
        }
        // The seeding wrote audit rows as the operator: the tests count only what they cause.
        $db->connection()->execute('DELETE FROM cv_identity_audit');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    private static function db(): ContentDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param array<string, string> $headers
     */
    private function send(string $method, string $target, ?string $body = null, array $headers = []): ResponseInterface
    {
        return $this->app->handleHttp(new ServerRequest($method, $target, $headers, $body));
    }

    /**
     * @return array{cookie: string, csrf: string}
     */
    private function login(string $user, string $password = self::PASSWORD): array
    {
        $response = $this->send('POST', '/api/v1/auth/login', json_encode(['username' => $user, 'password' => $password], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $csrf = self::json($response)['csrfToken'] ?? '';

        return ['cookie' => explode(';', $response->getHeaderLine('Set-Cookie'))[0], 'csrf' => is_string($csrf) ? $csrf : ''];
    }

    /**
     * @param array{cookie: string, csrf: string} $session
     * @param array<array-key, mixed>|null $body
     */
    private function call(string $method, string $path, ?array $body, array $session, bool $csrf = true): ResponseInterface
    {
        $headers = ['Cookie' => $session['cookie']];
        if ($method !== 'GET') {
            $headers['Origin'] = self::ORIGIN;
            $headers['Content-Type'] = 'application/json';
            if ($csrf) {
                $headers['X-CSRF-Token'] = $session['csrf'];
            }
        }

        return $this->send($method, $path, $body === null ? ($method === 'GET' || $method === 'DELETE' ? null : '{}') : json_encode($body, JSON_THROW_ON_ERROR), $headers);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function json(ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private static function code(ResponseInterface $response): string
    {
        $code = self::json($response)['code'] ?? '';

        return is_string($code) ? $code : '';
    }

    private static function str(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private function userId(string $username): string
    {
        $row = self::db()->connection()->fetchOne('SELECT id FROM cv_identity_user WHERE username = :name', ['name' => $username]);
        self::assertNotNull($row);

        return self::str($row['id']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function audit(string $action): array
    {
        return self::db()->connection()->fetchAll('SELECT actor_id, actor_kind, action, resource_type, resource_id, outcome, details FROM cv_identity_audit WHERE action = :action ORDER BY occurred_at, id', ['action' => $action]);
    }

    private function rows(string $sql): int
    {
        $row = self::db()->connection()->fetchOne($sql);
        self::assertNotNull($row);

        return (int) $row['n'];
    }

    /**
     * @param list<string> $argv
     *
     * @return array{int, string, string}
     */
    private function cli(array $argv): array
    {
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = $this->app->runCli($argv, $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    /**
     * @param array{cookie: string, csrf: string} $session
     * @param array<string, mixed>|null $extra
     *
     * @return array<array-key, mixed>
     */
    private function createUser(array $session, string $name, ?array $extra = null): array
    {
        $response = $this->call('POST', '/api/v1/users', ['username' => $name, ...($extra ?? [])], $session);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return self::json($response);
    }

    // ------------------------------------------------------------------ reads

    #[Test]
    public function anAnonymousCallerGets401OnEveryOperation(): void
    {
        $id = $this->userId('plain');
        foreach ([['GET', '/api/v1/users'], ['GET', '/api/v1/users/' . $id], ['POST', '/api/v1/users'], ['PATCH', '/api/v1/users/' . $id], ['POST', '/api/v1/users/' . $id . '/password-reset'], ['PUT', '/api/v1/users/' . $id . '/roles'], ['POST', '/api/v1/users/' . $id . '/mfa/reset'], ['GET', '/api/v1/users/' . $id . '/tokens'], ['DELETE', '/api/v1/users/' . $id . '/tokens/' . self::NIL], ['GET', '/api/v1/roles']] as [$method, $path]) {
            self::assertSame(401, $this->send($method, $path, $method === 'GET' || $method === 'DELETE' ? null : '{}', ['Content-Type' => 'application/json'])->getStatusCode(), $method . ' ' . $path);
        }
    }

    #[Test]
    public function theListPagesByUsernameFiltersAndNeverShowsAHash(): void
    {
        $session = $this->login('boss');
        $this->call('PATCH', '/api/v1/users/' . $this->userId('plain'), ['status' => 'disabled'], $session);

        $first = $this->call('GET', '/api/v1/users?limit=2', null, $session);
        self::assertSame(200, $first->getStatusCode());
        self::assertSame('no-store', $first->getHeaderLine('Cache-Control'));
        $page = self::json($first);
        $items = $page['items'] ?? null;
        self::assertIsArray($items);
        self::assertSame(['boss', 'boss2'], array_column($items, 'username'));
        $cursor = $page['nextCursor'] ?? null;
        self::assertIsString($cursor);

        $second = self::json($this->call('GET', '/api/v1/users?limit=2&cursor=' . $cursor, null, $session));
        $secondItems = $second['items'] ?? null;
        self::assertIsArray($secondItems);
        self::assertSame(['eddy', 'plain'], array_column($secondItems, 'username'));
        self::assertArrayHasKey('nextCursor', $second);
        self::assertNull($second['nextCursor']);

        $disabled = self::json($this->call('GET', '/api/v1/users?status=disabled', null, $session));
        self::assertSame(['plain'], array_column(is_array($disabled['items'] ?? null) ? $disabled['items'] : [], 'username'));
        $prefix = self::json($this->call('GET', '/api/v1/users?q=BOSS', null, $session));
        self::assertSame(['boss', 'boss2'], array_column(is_array($prefix['items'] ?? null) ? $prefix['items'] : [], 'username'));

        $body = (string) $first->getBody();
        self::assertStringNotContainsString('argon2', $body);
        self::assertStringNotContainsString('password_hash', $body);
        self::assertStringNotContainsString('passwordHash', $body);
        self::assertIsArray($items[0]);
        self::assertSame(['admin'], $items[0]['roles'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badListQueries(): iterable
    {
        yield 'status' => ['status=deleted', '/status'];
        yield 'limit zero' => ['limit=0', 'identity.user.invalid_filter'];
        yield 'limit big' => ['limit=201', 'identity.user.invalid_filter'];
        yield 'limit text' => ['limit=abc', '/limit'];
        yield 'prefix' => ['q=' . 'a%20b', 'identity.user.invalid_filter'];
        yield 'cursor' => ['cursor=!!!', 'identity.user.invalid_filter'];
        yield 'cursor not a name' => ['cursor=' . 'IA', 'identity.user.invalid_filter'];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('badListQueries')]
    public function aBadFilterGives422(string $query, string $expected): void
    {
        $response = $this->call('GET', '/api/v1/users?' . $query, null, $this->login('boss'));

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString($expected, (string) $response->getBody());
        self::assertSame('identity.user.invalid_filter', self::code($response));
    }

    #[Test]
    public function theDetailShowsRolesMfaStatusAndTimestamps(): void
    {
        $session = $this->login('boss');

        $user = self::json($this->call('GET', '/api/v1/users/' . $this->userId('eddy'), null, $session));

        self::assertSame('eddy', $user['username'] ?? null);
        self::assertSame('eddy@example.com', $user['email'] ?? null);
        self::assertSame('active', $user['status'] ?? null);
        self::assertSame(['editor'], $user['roles'] ?? null);
        self::assertFalse($user['mfaEnabled'] ?? null);
        self::assertTrue($user['hasPassword'] ?? null);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', self::str($user['createdAt'] ?? null));
        self::assertArrayNotHasKey('passwordHash', $user);
    }

    #[Test]
    public function anUnknownOrMalformedIdGives404ForAnAdminAndALoginIsNotNeededToLearnNothing(): void
    {
        $session = $this->login('boss');
        $other = $this->login('eddy');

        foreach (['/api/v1/users/018f0000-0000-7000-8000-000000000099', '/api/v1/users/not-a-uuid', '/api/v1/users/' . self::NIL] as $path) {
            $admin = $this->call('GET', $path, null, $session);
            self::assertSame(404, $admin->getStatusCode(), $path);
            self::assertSame('identity.user.not_found', self::code($admin), $path);
            // The editor cannot tell an unknown ID from a user that exists.
            self::assertSame(404, $this->call('GET', $path, null, $other)->getStatusCode(), $path);
        }
        self::assertSame(404, $this->call('GET', '/api/v1/users/' . $this->userId('plain'), null, $other)->getStatusCode());
        self::assertSame(404, $this->call('PATCH', '/api/v1/users/not-a-uuid', ['displayName' => 'X'], $session)->getStatusCode());
        self::assertSame(404, $this->call('PUT', '/api/v1/users/not-a-uuid/roles', ['roles' => []], $session)->getStatusCode());
        self::assertSame(404, $this->call('DELETE', '/api/v1/users/' . $this->userId('plain') . '/tokens/not-a-uuid', null, $session)->getStatusCode());
    }

    #[Test]
    public function theRoleListShowsPermissionsWithLabelKeys(): void
    {
        $response = $this->call('GET', '/api/v1/roles', null, $this->login('boss'));

        self::assertSame(200, $response->getStatusCode());
        $items = self::json($response)['items'] ?? null;
        self::assertIsArray($items);
        self::assertSame(['admin', 'author', 'editor', 'reader'], array_column($items, 'key'));
        $admin = $items[0];
        self::assertIsArray($admin);
        self::assertSame('identity.role.label.admin', $admin['labelKey'] ?? null);
        self::assertTrue($admin['builtin'] ?? null);
        $permissions = $admin['permissions'] ?? null;
        self::assertIsArray($permissions);
        self::assertContains(['permission' => 'identity.user.read', 'labelKey' => 'identity.permission.label.user_read', 'active' => true], $permissions);
    }

    // ------------------------------------------------------------------ denials

    #[Test]
    public function readsWithoutPermissionGive404AndTheListGives403AndEveryDenialIsAudited(): void
    {
        $session = $this->login('eddy');
        $id = $this->userId('plain');

        self::assertSame(403, $this->call('GET', '/api/v1/users', null, $session)->getStatusCode());
        self::assertSame(403, $this->call('GET', '/api/v1/roles', null, $session)->getStatusCode());
        $get = $this->call('GET', '/api/v1/users/' . $id, null, $session);
        self::assertSame(404, $get->getStatusCode());
        self::assertSame('identity.user.not_found', self::code($get));
        self::assertSame(404, $this->call('GET', '/api/v1/users/' . $id . '/tokens', null, $session)->getStatusCode());

        $denied = $this->audit('identity.user.read');
        self::assertCount(3, $denied);
        self::assertSame('denied', $denied[0]['outcome']);
        self::assertSame('user', $denied[0]['actor_kind']);
        self::assertSame($this->userId('eddy'), $denied[0]['actor_id']);
        self::assertCount(1, $this->audit('identity.token.manage'));
    }

    #[Test]
    public function unsafeOperationsWithoutPermissionGive403ChangeNothingAndAreAudited(): void
    {
        $session = $this->login('eddy');
        $id = $this->userId('plain');
        $before = $this->rows('SELECT count(*) AS n FROM cv_identity_user');

        foreach ([
            ['POST', '/api/v1/users', ['username' => 'newbie']],
            ['PATCH', '/api/v1/users/' . $id, ['status' => 'disabled']],
            ['POST', '/api/v1/users/' . $id . '/password-reset', null],
            ['PUT', '/api/v1/users/' . $id . '/roles', ['roles' => ['admin']]],
            ['POST', '/api/v1/users/' . $id . '/mfa/reset', null],
            ['DELETE', '/api/v1/users/' . $id . '/tokens/' . self::NIL, null],
        ] as [$method, $path, $body]) {
            $response = $this->call($method, $path, $body, $session);
            self::assertSame(403, $response->getStatusCode(), $method . ' ' . $path);
            self::assertSame('identity.access.denied', self::code($response), $method . ' ' . $path);
        }

        self::assertSame($before, $this->rows('SELECT count(*) AS n FROM cv_identity_user'));
        self::assertSame(0, $this->rows("SELECT count(*) AS n FROM cv_identity_user_role WHERE user_id = '" . $id . "'"));
        self::assertSame('active', self::db()->connection()->fetchOne('SELECT status FROM cv_identity_user WHERE username = :n', ['n' => 'plain'])['status'] ?? null);
        self::assertCount(4, $this->audit('identity.user.manage'));
        self::assertCount(1, $this->audit('identity.role.manage'));
        self::assertCount(1, $this->audit('identity.token.manage'));
        foreach ([...$this->audit('identity.user.manage'), ...$this->audit('identity.role.manage')] as $row) {
            self::assertSame('denied', $row['outcome']);
        }
    }

    #[Test]
    public function aDenialComesBeforeBodyValidation(): void
    {
        $session = $this->login('eddy');

        $response = $this->call('POST', '/api/v1/users', ['bogus' => 1], $session);

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function aSessionWithoutTheCsrfTokenCannotChangeAUser(): void
    {
        $session = $this->login('boss');

        $response = $this->call('PATCH', '/api/v1/users/' . $this->userId('plain'), ['displayName' => 'Z'], $session, false);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('identity.csrf.failed', self::code($response));
    }

    #[Test]
    public function aTokenIsLimitedByItsPermissionList(): void
    {
        $session = $this->login('boss');
        $created = $this->call('POST', '/api/v1/auth/tokens', ['name' => 'reader', 'permissions' => ['identity.user.read']], $session);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $bearer = ['Authorization' => 'Bearer ' . self::str(self::json($created)['token'] ?? null)];

        self::assertSame(200, $this->send('GET', '/api/v1/users', null, $bearer)->getStatusCode());
        $write = $this->send('PATCH', '/api/v1/users/' . $this->userId('plain'), '{"displayName":"X"}', $bearer + ['Content-Type' => 'application/json']);
        self::assertSame(403, $write->getStatusCode());
        $row = $this->audit('identity.user.manage')[0] ?? [];
        self::assertSame('token', $row['actor_kind'] ?? null);
    }

    // ------------------------------------------------------------------ create

    #[Test]
    public function aCreatedUserGetsAOneTimeResetTokenThatSetsThePassword(): void
    {
        $session = $this->login('boss');

        $response = $this->call('POST', '/api/v1/users', ['username' => 'NewUser', 'email' => 'new@example.com', 'displayName' => 'New User', 'roles' => ['author', 'author']], $session);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $body = self::json($response);
        $user = $body['user'] ?? null;
        self::assertIsArray($user);
        self::assertSame('newuser', $user['username'] ?? null);
        self::assertSame(['author'], $user['roles'] ?? null);
        self::assertFalse($user['hasPassword'] ?? null);
        self::assertSame('/api/v1/users/' . self::str($user['id'] ?? null), $response->getHeaderLine('Location'));
        $token = self::str($body['resetToken'] ?? null);
        self::assertSame(43, strlen($token));

        // The user cannot log in yet, and the token sets the first password.
        $noPassword = $this->send('POST', '/api/v1/auth/login', '{"username":"newuser","password":"' . self::PASSWORD . '"}', ['Content-Type' => 'application/json']);
        self::assertSame(401, $noPassword->getStatusCode());
        $redeem = $this->send('POST', '/api/v1/auth/password-reset', json_encode(['token' => $token, 'newPassword' => self::NEW_PASSWORD], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']);
        self::assertSame(204, $redeem->getStatusCode(), (string) $redeem->getBody());
        self::assertSame(200, $this->send('POST', '/api/v1/auth/login', '{"username":"newuser","password":"' . self::NEW_PASSWORD . '"}', ['Content-Type' => 'application/json'])->getStatusCode());
        $reuse = $this->send('POST', '/api/v1/auth/password-reset', json_encode(['token' => $token, 'newPassword' => self::NEW_PASSWORD . 'x'], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']);
        self::assertSame(400, $reuse->getStatusCode());

        // Audit: actor = admin, same transaction; no personal data or token in the details.
        $create = $this->audit('identity.user.create');
        self::assertCount(1, $create);
        self::assertSame($this->userId('boss'), $create[0]['actor_id']);
        self::assertSame($user['id'], $create[0]['resource_id']);
        self::assertSame(['roles' => ['author']], json_decode(self::str($create[0]['details']), true));
        $issue = $this->audit('identity.password.reset_issue');
        self::assertCount(1, $issue);
        $dump = json_encode(self::db()->connection()->fetchAll('SELECT details FROM cv_identity_audit'), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($token, $dump);
        self::assertStringNotContainsString('new@example.com', $dump);
        self::assertStringNotContainsString('New User', $dump);
    }

    #[Test]
    public function aFailedCreateLeavesNeitherAUserNorAnAuditRow(): void
    {
        $session = $this->login('boss');
        $users = $this->rows('SELECT count(*) AS n FROM cv_identity_user');

        $unknown = $this->call('POST', '/api/v1/users', ['username' => 'ghost', 'roles' => ['author', 'nosuchrole']], $session);
        self::assertSame(422, $unknown->getStatusCode());
        self::assertSame('identity.role.unknown', self::code($unknown));
        self::assertStringContainsString('/roles', (string) $unknown->getBody());
        $malformed = $this->call('POST', '/api/v1/users', ['username' => 'ghost', 'roles' => ['Bad Role!']], $session);
        self::assertSame('identity.role.unknown', self::code($malformed));

        self::assertSame($users, $this->rows('SELECT count(*) AS n FROM cv_identity_user'));
        self::assertSame([], $this->audit('identity.user.create'));
        self::assertSame([], $this->audit('identity.password.reset_issue'));
    }

    #[Test]
    public function createRefusesDuplicatesAndInvalidInput(): void
    {
        $session = $this->login('boss');

        $name = $this->call('POST', '/api/v1/users', ['username' => 'BOSS'], $session);
        self::assertSame(409, $name->getStatusCode());
        self::assertSame('identity.user.username_taken', self::code($name));
        $mail = $this->call('POST', '/api/v1/users', ['username' => 'fresh', 'email' => 'eddy@example.com'], $session);
        self::assertSame(409, $mail->getStatusCode());
        self::assertSame('identity.user.email_taken', self::code($mail));

        foreach ([
            [['username' => 'ab'], 'identity.user.invalid_username', '/username'],
            [['username' => 'fresh', 'email' => 'not an address'], 'identity.user.invalid_email', '/email'],
            [['username' => 'fresh', 'displayName' => "bad\x01name"], 'identity.user.invalid_display_name', '/displayName'],
        ] as [$body, $code, $pointer]) {
            $response = $this->call('POST', '/api/v1/users', $body, $session);
            self::assertSame(422, $response->getStatusCode(), $code);
            self::assertSame($code, self::code($response));
            self::assertStringContainsString($pointer, (string) $response->getBody());
        }
        foreach ([['displayName' => 'x'], ['username' => 5], ['username' => 'fresh', 'roles' => 'admin'], ['username' => 'fresh', 'extra' => true]] as $body) {
            self::assertSame(422, $this->call('POST', '/api/v1/users', $body, $session)->getStatusCode());
        }
        self::assertSame(0, $this->rows("SELECT count(*) AS n FROM cv_identity_user WHERE username = 'fresh'"));
    }

    #[Test]
    public function rolesInACreateNeedTheRoleManagePermissionToo(): void
    {
        // A role that may manage users but not roles.
        self::db()->connection()->execute("INSERT INTO cv_identity_role_permission (role_key, permission) VALUES ('reader', 'identity.user.manage')");
        self::db()->connection()->execute("INSERT INTO cv_identity_user_role (user_id, role_key) SELECT id, 'reader' FROM cv_identity_user WHERE username = 'plain'");
        $session = $this->login('plain');

        $withRoles = $this->call('POST', '/api/v1/users', ['username' => 'fresh', 'roles' => ['author']], $session);
        self::assertSame(403, $withRoles->getStatusCode());
        self::assertSame(0, $this->rows("SELECT count(*) AS n FROM cv_identity_user WHERE username = 'fresh'"));

        self::assertSame(201, $this->call('POST', '/api/v1/users', ['username' => 'fresh'], $session)->getStatusCode());
        self::assertCount(1, $this->audit('identity.role.manage'));
    }

    // ------------------------------------------------------------------ update, disable, enable

    #[Test]
    public function patchChangesTheProfileAndAuditsFieldNamesOnly(): void
    {
        $session = $this->login('boss');
        $id = $this->userId('plain');

        $response = $this->call('PATCH', '/api/v1/users/' . $id, ['displayName' => ' Plain Person ', 'email' => 'plain.person@example.com'], $session);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $user = self::json($response);
        self::assertSame('Plain Person', $user['displayName'] ?? null);
        self::assertSame('plain.person@example.com', $user['email'] ?? null);
        $rows = $this->audit('identity.user.update');
        self::assertCount(1, $rows);
        self::assertSame(['fields' => ['displayName', 'email']], json_decode(self::str($rows[0]['details']), true));

        $cleared = self::json($this->call('PATCH', '/api/v1/users/' . $id, ['email' => null], $session));
        self::assertArrayHasKey('email', $cleared);
        self::assertNull($cleared['email']);
        // The same value again changes nothing and writes no row.
        $this->call('PATCH', '/api/v1/users/' . $id, ['displayName' => 'Plain Person'], $session);
        self::assertCount(2, $this->audit('identity.user.update'));

        $taken = $this->call('PATCH', '/api/v1/users/' . $id, ['email' => 'eddy@example.com'], $session);
        self::assertSame(409, $taken->getStatusCode());
        self::assertSame('identity.user.email_taken', self::code($taken));
        self::assertSame(422, $this->call('PATCH', '/api/v1/users/' . $id, [], $session)->getStatusCode());
        self::assertSame(422, $this->call('PATCH', '/api/v1/users/' . $id, ['status' => 'deleted'], $session)->getStatusCode());
        self::assertSame(422, $this->call('PATCH', '/api/v1/users/' . $id, ['displayName' => ''], $session)->getStatusCode());
    }

    #[Test]
    public function disablingEndsSessionsAndRevokesTokensAndEnablingRestoresLogin(): void
    {
        $admin = $this->login('boss');
        $victim = $this->login('plain');
        $created = $this->call('POST', '/api/v1/auth/tokens', ['name' => 'script'], $victim);
        self::assertSame(201, $created->getStatusCode());
        $bearer = ['Authorization' => 'Bearer ' . self::str(self::json($created)['token'] ?? null)];
        self::assertSame(200, $this->send('GET', '/api/v1/auth/session', null, $bearer)->getStatusCode());
        $id = $this->userId('plain');

        $response = $this->call('PATCH', '/api/v1/users/' . $id, ['status' => 'disabled'], $admin);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('disabled', self::json($response)['status'] ?? null);
        self::assertFalse(self::json($this->send('GET', '/api/v1/auth/session', null, ['Cookie' => $victim['cookie']]))['authenticated'] ?? true);
        self::assertSame(401, $this->send('GET', '/api/v1/auth/tokens', null, $bearer)->getStatusCode());
        self::assertSame(401, $this->send('POST', '/api/v1/auth/login', '{"username":"plain","password":"' . self::PASSWORD . '"}', ['Content-Type' => 'application/json'])->getStatusCode());
        self::assertSame(1, $this->rows("SELECT count(*) AS n FROM cv_identity_token WHERE revoked_at IS NOT NULL"));
        self::assertCount(1, $this->audit('identity.user.disable'));

        $enabled = $this->call('PATCH', '/api/v1/users/' . $id, ['status' => 'active'], $admin);
        self::assertSame('active', self::json($enabled)['status'] ?? null);
        self::assertSame(200, $this->send('POST', '/api/v1/auth/login', '{"username":"plain","password":"' . self::PASSWORD . '"}', ['Content-Type' => 'application/json'])->getStatusCode());
        self::assertSame(401, $this->send('GET', '/api/v1/auth/tokens', null, $bearer)->getStatusCode(), 'A revoked token stays revoked.');
        self::assertCount(1, $this->audit('identity.user.enable'));
    }

    #[Test]
    public function anAdministratorCannotDisableTheOwnAccount(): void
    {
        $session = $this->login('boss');

        $response = $this->call('PATCH', '/api/v1/users/' . $this->userId('boss'), ['status' => 'disabled'], $session);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('identity.user.self_disable', self::code($response));
        self::assertStringContainsString('/status', (string) $response->getBody());
        self::assertSame('active', self::db()->connection()->fetchOne("SELECT status FROM cv_identity_user WHERE username = 'boss'")['status'] ?? null);
        self::assertSame([], $this->audit('identity.user.disable'));
    }

    #[Test]
    public function theLastActiveAdministratorCannotBeDisabledButAnotherAdminCan(): void
    {
        $boss = $this->login('boss');
        $boss2 = $this->login('boss2');

        // Two administrators: boss2 disables boss. Now boss2 is the last one.
        self::assertSame(200, $this->call('PATCH', '/api/v1/users/' . $this->userId('boss'), ['status' => 'disabled'], $boss2)->getStatusCode());
        self::assertSame(401, $this->send('GET', '/api/v1/users', null, ['Cookie' => $boss['cookie']])->getStatusCode());

        // A new administrator (plain) may disable boss2, because plain is another active administrator.
        $this->call('PUT', '/api/v1/users/' . $this->userId('plain') . '/roles', ['roles' => ['admin']], $boss2);
        $plain = $this->login('plain');
        self::assertSame(200, $this->call('PATCH', '/api/v1/users/' . $this->userId('boss2'), ['status' => 'disabled'], $plain)->getStatusCode());
        self::assertSame(401, $this->send('POST', '/api/v1/auth/login', '{"username":"boss2","password":"' . self::PASSWORD . '"}', ['Content-Type' => 'application/json'])->getStatusCode());
        self::assertSame('active', self::db()->connection()->fetchOne("SELECT status FROM cv_identity_user WHERE username = 'plain'")['status'] ?? null);
    }

    #[Test]
    public function disablingTheLastAdminByAnotherPrincipalGives409(): void
    {
        // boss2 holds the role but is disabled: boss is the last ACTIVE administrator. An editor-turned-admin cannot disable boss.
        self::db()->connection()->execute("UPDATE cv_identity_user SET status = 'disabled' WHERE username = 'boss2'");
        self::db()->connection()->execute("INSERT INTO cv_identity_role_permission (role_key, permission) VALUES ('reader', 'identity.user.manage')");
        self::db()->connection()->execute("INSERT INTO cv_identity_user_role (user_id, role_key) SELECT id, 'reader' FROM cv_identity_user WHERE username = 'plain'");
        $session = $this->login('plain');

        $response = $this->call('PATCH', '/api/v1/users/' . $this->userId('boss'), ['status' => 'disabled'], $session);

        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('identity.role.last_admin', self::code($response));
        self::assertSame('active', self::db()->connection()->fetchOne("SELECT status FROM cv_identity_user WHERE username = 'boss'")['status'] ?? null);
        self::assertSame([], $this->audit('identity.user.disable'));
    }

    // ------------------------------------------------------------------ reset token

    #[Test]
    public function anAdminResetTokenSetsANewPasswordAndEndsTheSessions(): void
    {
        $admin = $this->login('boss');
        $victim = $this->login('plain');

        $response = $this->call('POST', '/api/v1/users/' . $this->userId('plain') . '/password-reset', null, $admin);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $token = self::str(self::json($response)['resetToken'] ?? null);
        self::assertFalse(self::json($this->send('GET', '/api/v1/auth/session', null, ['Cookie' => $victim['cookie']]))['authenticated'] ?? true);
        self::assertSame(204, $this->send('POST', '/api/v1/auth/password-reset', json_encode(['token' => $token, 'newPassword' => self::NEW_PASSWORD], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json'])->getStatusCode());
        self::assertSame(200, $this->send('POST', '/api/v1/auth/login', '{"username":"plain","password":"' . self::NEW_PASSWORD . '"}', ['Content-Type' => 'application/json'])->getStatusCode());

        $rows = $this->audit('identity.password.reset_issue');
        self::assertCount(1, $rows);
        self::assertSame($this->userId('boss'), $rows[0]['actor_id']);
        self::assertSame($this->userId('plain'), $rows[0]['resource_id']);
        self::assertStringNotContainsString($token, json_encode(self::db()->connection()->fetchAll('SELECT details FROM cv_identity_audit'), JSON_THROW_ON_ERROR));
        $issuedBy = self::db()->connection()->fetchOne("SELECT issued_by_kind, issued_by FROM cv_identity_password_reset ORDER BY created_at DESC LIMIT 1");
        self::assertSame('user', $issuedBy['issued_by_kind'] ?? null);
        self::assertSame($this->userId('boss'), $issuedBy['issued_by'] ?? null);
    }

    #[Test]
    public function aResetTokenForADisabledOrUnknownUserIsRefused(): void
    {
        $admin = $this->login('boss');
        $this->call('PATCH', '/api/v1/users/' . $this->userId('plain'), ['status' => 'disabled'], $admin);

        $disabled = $this->call('POST', '/api/v1/users/' . $this->userId('plain') . '/password-reset', null, $admin);
        self::assertSame(409, $disabled->getStatusCode());
        self::assertSame('identity.user.disabled', self::code($disabled));
        self::assertSame(404, $this->call('POST', '/api/v1/users/' . self::NIL . '/password-reset', null, $admin)->getStatusCode());
        self::assertSame([], $this->audit('identity.password.reset_issue'));
    }

    // ------------------------------------------------------------------ roles

    #[Test]
    public function putReplacesTheRolesAndAuditsEveryChange(): void
    {
        $session = $this->login('boss');
        $id = $this->userId('eddy');

        $response = $this->call('PUT', '/api/v1/users/' . $id . '/roles', ['roles' => ['author', 'reader', 'reader']], $session);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['author', 'reader'], self::json($response)['roles'] ?? null);
        $revoked = $this->audit('identity.role.revoke');
        $granted = $this->audit('identity.role.grant');
        self::assertCount(1, $revoked);
        self::assertSame(['role' => 'editor'], json_decode(self::str($revoked[0]['details']), true));
        self::assertCount(2, $granted);
        self::assertSame($id, $granted[0]['resource_id']);

        // Roles act on the next request: the editor lost the editor permissions.
        self::assertSame(403, $this->call('GET', '/api/v1/users', null, $this->login('eddy'))->getStatusCode());
        self::assertSame(200, $this->call('PUT', '/api/v1/users/' . $id . '/roles', ['roles' => []], $session)->getStatusCode());
        self::assertSame(0, $this->rows("SELECT count(*) AS n FROM cv_identity_user_role WHERE user_id = '" . $id . "'"));
    }

    #[Test]
    public function anUnknownRoleGives422AndChangesNothing(): void
    {
        $session = $this->login('boss');
        $id = $this->userId('eddy');

        $response = $this->call('PUT', '/api/v1/users/' . $id . '/roles', ['roles' => ['author', 'nosuchrole']], $session);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('identity.role.unknown', self::code($response));
        self::assertSame(['editor'], self::json($this->call('GET', '/api/v1/users/' . $id, null, $session))['roles'] ?? null);
        self::assertSame([], $this->audit('identity.role.grant'));
        foreach ([[], ['roles' => 'admin'], ['roles' => [1]], ['roles' => ['admin'], 'x' => 1]] as $body) {
            self::assertSame(422, $this->call('PUT', '/api/v1/users/' . $id . '/roles', $body, $session)->getStatusCode());
        }
    }

    #[Test]
    public function theLastActiveAdministratorCannotLoseTheRole(): void
    {
        $boss = $this->login('boss');
        $bossId = $this->userId('boss');

        // Two administrators: boss may give up the role.
        self::assertSame(200, $this->call('PUT', '/api/v1/users/' . $this->userId('boss2') . '/roles', ['roles' => ['editor']], $boss)->getStatusCode());
        // Now boss is the last one.
        $response = $this->call('PUT', '/api/v1/users/' . $bossId . '/roles', ['roles' => ['editor']], $boss);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('identity.role.last_admin', self::code($response));
        self::assertSame(['admin'], self::json($this->call('GET', '/api/v1/users/' . $bossId, null, $boss))['roles'] ?? null);
        // Keeping the role in the list is fine.
        self::assertSame(200, $this->call('PUT', '/api/v1/users/' . $bossId . '/roles', ['roles' => ['admin', 'editor']], $boss)->getStatusCode());
    }

    #[Test]
    public function aDisabledAdministratorDoesNotCountAsAnAdministrator(): void
    {
        $boss = $this->login('boss');
        self::db()->connection()->execute("UPDATE cv_identity_user SET status = 'disabled' WHERE username = 'boss2'");

        $response = $this->call('PUT', '/api/v1/users/' . $this->userId('boss') . '/roles', ['roles' => []], $boss);

        self::assertSame(409, $response->getStatusCode());
        // The disabled administrator may lose the role: it is not an active holder.
        self::assertSame(200, $this->call('PUT', '/api/v1/users/' . $this->userId('boss2') . '/roles', ['roles' => []], $boss)->getStatusCode());
    }

    #[Test]
    public function theCliAppliesTheSameLastAdminGuard(): void
    {
        [$code] = $this->cli(['user:role:revoke', 'boss2', 'admin']);
        self::assertSame(0, $code);

        [$code, , $err] = $this->cli(['user:role:revoke', 'boss', 'admin']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.role.last_admin', $err);
        [$code, , $err] = $this->cli(['user:disable', 'boss']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.role.last_admin', $err);
        self::assertSame('active', self::db()->connection()->fetchOne("SELECT status FROM cv_identity_user WHERE username = 'boss'")['status'] ?? null);

        // A user that is not an administrator can still be disabled.
        [$code] = $this->cli(['user:disable', 'plain']);
        self::assertSame(0, $code);
    }

    #[Test]
    public function theGuardHoldsLocksThatSerializeConcurrentChanges(): void
    {
        $db = self::db();
        $first = $db->connection();
        $first->execute('BEGIN');
        try {
            $first->fetchAll("SELECT id FROM cv_identity_user WHERE username = 'boss' FOR UPDATE");

            // A second connection that runs the guard waits for the lock of the first one and gives up at the statement timeout.
            $second = new PdoConnection($db->settings(300));
            $caught = null;
            try {
                (new TransactionManager($second))->run(function (\ChartaVacua\Database\Connection $connection): void {
                    $repositories = (new PgRepositoryFactory())->create($connection);
                    $user = $repositories->users->findByUsername(\ChartaVacua\Identity\Domain\User\Username::of('boss2'));
                    self::assertNotNull($user);
                    LastAdminGuard::assertMayLoseAdmin($repositories, $user->id);
                });
            } catch (\Throwable $e) {
                $caught = $e;
            }
            self::assertNotNull($caught, 'The guard must wait for the lock of the other transaction.');
            self::assertNotInstanceOf(IdentityException::class, $caught);
        } finally {
            $first->execute('ROLLBACK');
        }
    }

    // ------------------------------------------------------------------ MFA reset and audit gaps

    /**
     * Enrols TOTP for the user through the API and returns the secret.
     *
     * @param array{cookie: string, csrf: string} $session
     */
    private function enrol(array $session): string
    {
        $begin = $this->call('POST', '/api/v1/auth/mfa/totp', null, $session);
        self::assertSame(200, $begin->getStatusCode(), (string) $begin->getBody());
        $secret = self::str(self::json($begin)['secret'] ?? null);
        $confirm = $this->call('POST', '/api/v1/auth/mfa/totp/confirm', ['code' => TOTP::createFromSecret($secret === '' ? 'A' : $secret, new InternalClock())->now()], $session);
        self::assertSame(200, $confirm->getStatusCode(), (string) $confirm->getBody());

        return $secret;
    }

    #[Test]
    public function anMfaResetDeletesTheFactorsAndEndsTheSessions(): void
    {
        $victim = $this->login('plain');
        $this->enrol($victim);
        $id = $this->userId('plain');
        $admin = $this->login('boss');
        self::assertTrue(self::json($this->call('GET', '/api/v1/users/' . $id, null, $admin))['mfaEnabled'] ?? false);

        $response = $this->call('POST', '/api/v1/users/' . $id . '/mfa/reset', null, $admin);

        self::assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        self::assertFalse(self::json($this->call('GET', '/api/v1/users/' . $id, null, $admin))['mfaEnabled'] ?? true);
        self::assertSame(0, $this->rows("SELECT count(*) AS n FROM cv_identity_recovery_code WHERE user_id = '" . $id . "'"));
        self::assertFalse(self::json($this->send('GET', '/api/v1/auth/session', null, ['Cookie' => $victim['cookie']]))['authenticated'] ?? true);
        $rows = $this->audit('identity.mfa.reset');
        self::assertCount(1, $rows);
        self::assertSame($this->userId('boss'), $rows[0]['actor_id']);
        self::assertSame(['hadMfa' => true], json_decode(self::str($rows[0]['details']), true));
        // A user without factors: still 204.
        self::assertSame(204, $this->call('POST', '/api/v1/users/' . $this->userId('eddy') . '/mfa/reset', null, $admin)->getStatusCode());
        self::assertSame(404, $this->call('POST', '/api/v1/users/' . self::NIL . '/mfa/reset', null, $admin)->getStatusCode());
    }

    #[Test]
    public function aFailedSecondFactorIsAudited(): void
    {
        $session = $this->login('plain');
        $this->enrol($session);
        $pending = $this->login('plain');

        $wrong = $this->call('POST', '/api/v1/auth/mfa', ['code' => '000000'], $pending);

        self::assertSame(401, $wrong->getStatusCode());
        $rows = $this->audit('identity.mfa.verify');
        self::assertCount(1, $rows);
        self::assertSame('failure', $rows[0]['outcome']);
        self::assertSame($this->userId('plain'), $rows[0]['actor_id']);
        self::assertSame(['factor' => 'totp'], json_decode(self::str($rows[0]['details']), true));
        self::assertStringNotContainsString('000000', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function logoutAllIsAudited(): void
    {
        $one = $this->login('plain');
        $two = $this->login('plain');

        self::assertSame(204, $this->call('POST', '/api/v1/auth/logout-all', null, $one)->getStatusCode());

        self::assertFalse(self::json($this->send('GET', '/api/v1/auth/session', null, ['Cookie' => $two['cookie']]))['authenticated'] ?? true);
        $rows = $this->audit('identity.auth.logout_all');
        self::assertCount(1, $rows);
        self::assertSame($this->userId('plain'), $rows[0]['actor_id']);
        self::assertSame($this->userId('plain'), $rows[0]['resource_id']);
    }

    #[Test]
    public function theCliResetTokenIsAuditedWithoutAnActorId(): void
    {
        [$code, $out] = $this->cli(['user:password:reset', 'plain']);

        self::assertSame(0, $code);
        $rows = $this->audit('identity.password.reset_issue');
        self::assertCount(1, $rows);
        self::assertSame('cli', $rows[0]['actor_kind']);
        self::assertNull($rows[0]['actor_id']);
        self::assertSame($this->userId('plain'), $rows[0]['resource_id']);
        self::assertSame(1, preg_match('/[A-Za-z0-9_-]{43}/', $out));
        preg_match('/[A-Za-z0-9_-]{43}/', $out, $match);
        self::assertStringNotContainsString($match[0] ?? 'x', json_encode(self::db()->connection()->fetchAll('SELECT details FROM cv_identity_audit'), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aLoginWithAnUnknownUsernameWritesNoAuditRow(): void
    {
        $response = $this->send('POST', '/api/v1/auth/login', '{"username":"nobody","password":"whatever long enough"}', ['Content-Type' => 'application/json']);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([], $this->audit('identity.auth.login'));
    }

    // ------------------------------------------------------------------ tokens of other users

    #[Test]
    public function anAdminListsAndRevokesTheTokensOfAnotherUser(): void
    {
        $victim = $this->login('plain');
        $created = self::json($this->call('POST', '/api/v1/auth/tokens', ['name' => 'script', 'permissions' => ['content.item.read']], $victim));
        $tokenId = self::str($created['id'] ?? null);
        $bearer = ['Authorization' => 'Bearer ' . self::str($created['token'] ?? null)];
        $admin = $this->login('boss');
        $id = $this->userId('plain');

        $list = $this->call('GET', '/api/v1/users/' . $id . '/tokens', null, $admin);
        self::assertSame(200, $list->getStatusCode());
        $items = self::json($list)['items'] ?? null;
        self::assertIsArray($items);
        self::assertCount(1, $items);
        $item = $items[0];
        self::assertIsArray($item);
        self::assertSame($tokenId, $item['id'] ?? null);
        self::assertSame(['content.item.read'], $item['permissions'] ?? null);
        self::assertArrayHasKey('revokedAt', $item);
        self::assertNull($item['revokedAt']);
        self::assertStringNotContainsString($bearer['Authorization'], (string) $list->getBody());
        self::assertArrayNotHasKey('token', $item);

        $revoke = $this->call('DELETE', '/api/v1/users/' . $id . '/tokens/' . $tokenId, null, $admin);
        self::assertSame(204, $revoke->getStatusCode(), (string) $revoke->getBody());
        self::assertSame(401, $this->send('GET', '/api/v1/auth/tokens', null, $bearer)->getStatusCode());
        $after = self::json($this->call('GET', '/api/v1/users/' . $id . '/tokens', null, $admin))['items'] ?? null;
        self::assertIsArray($after);
        self::assertIsArray($after[0]);
        self::assertIsString($after[0]['revokedAt'] ?? null);
        // Revoking again succeeds.
        self::assertSame(204, $this->call('DELETE', '/api/v1/users/' . $id . '/tokens/' . $tokenId, null, $admin)->getStatusCode());

        $audit = $this->audit('identity.token.revoke');
        self::assertCount(2, $audit);
        self::assertSame($this->userId('boss'), $audit[0]['actor_id']);
        self::assertSame($tokenId, $audit[0]['resource_id']);
        self::assertSame(['userId' => $id], json_decode(self::str($audit[0]['details']), true));
    }

    #[Test]
    public function aTokenOfAnotherUserOrAnUnknownTokenGives404(): void
    {
        $victim = $this->login('plain');
        $tokenId = self::str(self::json($this->call('POST', '/api/v1/auth/tokens', ['name' => 'script'], $victim))['id'] ?? null);
        $admin = $this->login('boss');

        $wrongUser = $this->call('DELETE', '/api/v1/users/' . $this->userId('eddy') . '/tokens/' . $tokenId, null, $admin);
        self::assertSame(404, $wrongUser->getStatusCode());
        self::assertSame('identity.token.not_found', self::code($wrongUser));
        self::assertSame(404, $this->call('DELETE', '/api/v1/users/' . $this->userId('plain') . '/tokens/' . self::NIL, null, $admin)->getStatusCode());
        self::assertSame('identity.user.not_found', self::code($this->call('DELETE', '/api/v1/users/' . self::NIL . '/tokens/' . $tokenId, null, $admin)));
        self::assertSame(404, $this->call('GET', '/api/v1/users/' . self::NIL . '/tokens', null, $admin)->getStatusCode());
        self::assertSame(1, $this->rows('SELECT count(*) AS n FROM cv_identity_token WHERE revoked_at IS NULL'));
    }

    // ------------------------------------------------------------------ no secrets

    #[Test]
    public function noResponseOfTheAdminApiHoldsASecretExceptTheOneTimeResetToken(): void
    {
        $session = $this->login('boss');
        $bodies = [];
        $created = $this->createUser($session, 'fresh', ['roles' => ['author']]);
        $id = self::str(is_array($created['user'] ?? null) ? ($created['user']['id'] ?? null) : null);
        foreach ([
            $this->call('GET', '/api/v1/users', null, $session),
            $this->call('GET', '/api/v1/users/' . $id, null, $session),
            $this->call('PATCH', '/api/v1/users/' . $id, ['displayName' => 'Fresh'], $session),
            $this->call('PUT', '/api/v1/users/' . $id . '/roles', ['roles' => ['reader']], $session),
            $this->call('GET', '/api/v1/users/' . $id . '/tokens', null, $session),
            $this->call('GET', '/api/v1/roles', null, $session),
        ] as $response) {
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
            $bodies[] = (string) $response->getBody();
        }

        $all = implode("\n", $bodies);
        self::assertStringNotContainsString('$argon2', $all);
        self::assertStringNotContainsString('hash', strtolower($all));
        self::assertStringNotContainsString(self::str($created['resetToken'] ?? null), $all);
    }
}
