<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Core\Application;
use ChartaVacua\Tests\Fixtures\Content\ContentDatabase;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__ . '/../content/ContentDatabase.php';
require_once __DIR__ . '/../core/Support.php';
require_once __DIR__ . '/../kernel/Support.php';
require_once __DIR__ . '/IdentityKit.php';

/**
 * `GET /api/v1/audit` and `audit:list` through `Application` (ADR-026 section 4): authorization, denial audit with the
 * request correlation ID, filters, cursor paging and the JSON lines of the CLI. Concrete classes name the engine.
 */
abstract class IdentityAuditHttpCases extends TestCase
{
    private const string ORIGIN = 'https://cms.example.com';
    private const string PASSWORD = 'correct horse battery staple';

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
        $this->project = new ProjectRoot();
        $this->project->config('{"i18n": {"supported_locales": ["en", "it"]}, "content": {"locales": ["en", "it"], "default_locale": "en"}, "http": {"allowed_origins": ["' . self::ORIGIN . '"]}, "identity": {"mfa": {"required_roles": []}}}');
        $this->app = new Application($this->project->dir, [
            ...$db->env(),
            'CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST' => '64',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__TIME_COST' => '1',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS' => '1',
        ], static function (string $line): void {});
        $useCases = IdentityKit::useCases($db->connection(), new FixedClock());
        foreach (['boss' => 'admin', 'writer' => 'editor'] as $name => $role) {
            $useCases->createUser->execute($name, null, ucfirst($name), self::PASSWORD);
            $db->connection()->execute('INSERT INTO cv_identity_user_role (user_id, role_key) SELECT id, :role FROM cv_identity_user WHERE username = :name', ['role' => $role, 'name' => $name]);
        }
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
    private function login(string $user, string $requestId = 'login-req-1'): array
    {
        $response = $this->send('POST', '/api/v1/auth/login', json_encode(['username' => $user, 'password' => self::PASSWORD], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json', 'X-Request-Id' => $requestId]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $csrf = self::json($response)['csrfToken'] ?? '';

        return ['cookie' => explode(';', $response->getHeaderLine('Set-Cookie'))[0], 'csrf' => is_string($csrf) ? $csrf : ''];
    }

    /**
     * @param array{cookie: string, csrf: string} $session
     */
    private function get(string $path, array $session, string $requestId = 'req-audit-1'): ResponseInterface
    {
        return $this->send('GET', $path, null, ['Cookie' => $session['cookie'], 'X-Request-Id' => $requestId]);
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

    #[Test]
    public function anAdminReadsTheAuditLogNewestFirstWithTheDocumentedShape(): void
    {
        $session = $this->login('boss');

        $response = $this->get('/api/v1/audit', $session);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $body = self::json($response);
        self::assertNull($body['nextCursor']);
        $items = $body['items'];
        self::assertIsArray($items);
        self::assertNotSame([], $items);
        $first = $items[0];
        self::assertIsArray($first);
        self::assertEqualsCanonicalizing(['id', 'owner', 'occurredAt', 'actorId', 'actorKind', 'action', 'resourceType', 'resourceId', 'outcome', 'correlationId', 'details'], array_keys($first));
        self::assertSame('charta/identity', $first['owner']);
        self::assertSame('identity.auth.login', $first['action']);
        self::assertSame('success', $first['outcome']);
        self::assertSame('user', $first['actorKind']);
        // The correlation ID of the login request is stored with the row.
        self::assertSame('login-req-1', $first['correlationId']);
        $text = (string) $response->getBody();
        self::assertStringNotContainsString(self::PASSWORD, $text);
        self::assertStringNotContainsString('192.0.2', $text);
    }

    #[Test]
    public function anEditorGets403AndTheDenialIsRecordedWithTheRequestCorrelationId(): void
    {
        $session = $this->login('writer');

        $response = $this->get('/api/v1/audit', $session, 'req-denied-7');

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('identity.access.denied', self::code($response));
        $row = self::db()->connection()->fetchOne("SELECT actor_kind, outcome, correlation_id, details FROM cv_identity_audit WHERE action = 'identity.audit.read'");
        self::assertNotNull($row);
        self::assertSame('user', $row['actor_kind']);
        self::assertSame('denied', $row['outcome']);
        self::assertSame('req-denied-7', $row['correlation_id']);
        self::assertSame(['reason' => 'not_granted'], json_decode((string) $row['details'], true, flags: JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function anAnonymousCallerGets401(): void
    {
        $response = $this->send('GET', '/api/v1/audit');

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([], self::db()->connection()->fetchAll("SELECT 1 FROM cv_identity_audit WHERE action = 'identity.audit.read'"));
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function badQueries(): iterable
    {
        yield 'garbage cursor' => ['cursor=not-a-cursor!', 400, 'identity.audit.invalid_cursor'];
        yield 'limit zero' => ['limit=0', 400, 'identity.audit.invalid_limit'];
        yield 'limit too large' => ['limit=201', 400, 'identity.audit.invalid_limit'];
        yield 'limit text' => ['limit=abc', 400, 'identity.audit.invalid_limit'];
        yield 'bad actor' => ['actorId=nope', 422, 'identity.audit.invalid_filter'];
        yield 'resource id alone' => ['resourceId=x', 422, 'identity.audit.invalid_filter'];
        yield 'unknown owner' => ['owner=charta/missing', 422, 'identity.audit.invalid_filter'];
        yield 'bad date' => ['from=yesterday', 422, 'identity.audit.invalid_filter'];
        yield 'inverted range' => ['from=2026-12-02T00:00:00Z&to=2026-12-01T00:00:00Z', 422, 'identity.audit.invalid_filter'];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('badQueries')]
    public function anInvalidQueryIsRefusedWithAStableCode(string $query, int $status, string $code): void
    {
        $session = $this->login('boss');

        $response = $this->get('/api/v1/audit?' . $query, $session);

        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame($code, self::code($response));
    }

    #[Test]
    public function theCursorPagesThroughEveryEntryOnce(): void
    {
        $session = $this->login('boss');
        $this->login('writer');
        $this->login('boss');
        $total = (int) (self::db()->connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_audit')['n'] ?? -1);
        self::assertGreaterThanOrEqual(3, $total);

        $ids = [];
        $cursor = null;
        $pages = 0;
        do {
            $response = $this->get('/api/v1/audit?limit=2' . ($cursor === null ? '' : '&cursor=' . $cursor), $session);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $body = self::json($response);
            $items = $body['items'];
            self::assertIsArray($items);
            self::assertLessThanOrEqual(2, count($items));
            foreach ($items as $item) {
                self::assertIsArray($item);
                self::assertIsString($item['id']);
                $ids[] = $item['id'];
            }
            $cursor = is_string($body['nextCursor']) ? $body['nextCursor'] : null;
            ++$pages;
        } while ($cursor !== null && $pages < 10);

        self::assertCount($total, $ids);
        self::assertSame(count($ids), count(array_unique($ids)));
    }

    #[Test]
    public function theFiltersNarrowTheResult(): void
    {
        $session = $this->login('boss');
        $this->login('writer');

        $response = $this->get('/api/v1/audit?action=identity.auth.login&owner=charta/identity&resourceType=user', $session);

        $items = self::json($response)['items'];
        self::assertIsArray($items);
        self::assertCount(2, $items);
        foreach ($items as $item) {
            self::assertIsArray($item);
            self::assertSame('identity.auth.login', $item['action']);
        }
        $none = self::json($this->get('/api/v1/audit?action=identity.auth.logout', $session))['items'];
        self::assertSame([], $none);
    }

    #[Test]
    public function logoutThroughTheApiIsAudited(): void
    {
        $session = $this->login('boss');
        $response = $this->send('POST', '/api/v1/auth/logout', null, ['Cookie' => $session['cookie'], 'X-CSRF-Token' => $session['csrf'], 'Origin' => self::ORIGIN, 'X-Request-Id' => 'logout-req']);
        self::assertSame(204, $response->getStatusCode());

        $row = self::db()->connection()->fetchOne("SELECT correlation_id, actor_kind FROM cv_identity_audit WHERE action = 'identity.auth.logout'");

        self::assertSame(['correlation_id' => 'logout-req', 'actor_kind' => 'user'], $row);
    }

    #[Test]
    public function auditListShowsAUserCreateEventAsJsonLines(): void
    {
        IdentityKit::useCases(self::db()->connection(), new FixedClock())->createUser->execute('carol', null, 'Carol', self::PASSWORD);

        [$code, $out, $err] = $this->cli(['audit:list', '--action=identity.user.create', '--resource-type=user']);

        self::assertSame(0, $code, $err);
        $lines = array_values(array_filter(explode("\n", $out), static fn(string $l): bool => $l !== ''));
        self::assertCount(1, $lines);
        $entry = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($entry);
        self::assertSame('identity.user.create', $entry['action']);
        self::assertSame('cli', $entry['actorKind']);
        self::assertNull($entry['actorId']);
        self::assertSame('charta/identity', $entry['owner']);
        self::assertSame((self::db()->connection()->fetchOne("SELECT id FROM cv_identity_user WHERE username = 'carol'")['id'] ?? null), $entry['resourceId']);
        self::assertStringNotContainsString(self::PASSWORD, $out);
    }

    #[Test]
    public function auditListPagesWithTheLimitAndTheCursor(): void
    {
        $useCases = IdentityKit::useCases(self::db()->connection(), new FixedClock());
        foreach (['carol', 'dave', 'erin'] as $name) {
            $useCases->createUser->execute($name, null, ucfirst($name), self::PASSWORD);
        }

        [$code, $out] = $this->cli(['audit:list', '--limit=2', '--action=identity.user.create']);
        self::assertSame(0, $code);
        $lines = array_values(array_filter(explode("\n", $out), static fn(string $l): bool => $l !== ''));
        self::assertCount(3, $lines, 'Two entries and the cursor line.');
        $last = json_decode($lines[2], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($last);
        self::assertIsString($last['nextCursor']);

        [$code, $out] = $this->cli(['audit:list', '--limit=2', '--action=identity.user.create', '--cursor=' . $last['nextCursor']]);
        self::assertSame(0, $code);
        $rest = array_values(array_filter(explode("\n", $out), static fn(string $l): bool => $l !== ''));
        // boss and writer were created in setUp, but their rows were cleared: three entries remain, two on page one.
        self::assertCount(1, $rest);
        self::assertStringNotContainsString('nextCursor', $out);
    }

    #[Test]
    public function auditListRefusesABadOptionAndABadCursor(): void
    {
        [$code] = $this->cli(['audit:list', '--limit=abc']);
        self::assertSame(2, $code);
        [$code] = $this->cli(['audit:list', '--actor=nope']);
        self::assertSame(2, $code);
        [$code, , $err] = $this->cli(['audit:list', '--cursor=garbage!']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.audit.invalid_cursor', $err);
    }
}
