<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Core\Application;
use ChartaVacua\Tests\Fixtures\Content\ContentDatabase;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__ . '/../content/ContentDatabase.php';
require_once __DIR__ . '/../core/Support.php';
require_once __DIR__ . '/../kernel/Support.php';
require_once __DIR__ . '/IdentityKit.php';

/**
 * The token endpoints, Bearer authentication and the token CLI through `Application` (ADR-025 section 5).
 * Concrete classes name the engine.
 */
abstract class IdentityTokenHttpCases extends TestCase
{
    private const string ORIGIN = 'https://cms.example.com';
    private const string PASSWORD = 'correct horse battery staple';
    private const string TOKENS = '/api/v1/auth/tokens';

    private static ?ContentDatabase $db = null;

    private ProjectRoot $project;
    private Application $app;

    /** @var list<string> */
    private array $log = [];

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
        $this->project->config('{"i18n": {"supported_locales": ["en", "it"]}, "content": {"locales": ["en", "it"], "default_locale": "en"}, "http": {"allowed_origins": ["' . self::ORIGIN . '"]}}');
        $env = [
            ...$db->env(),
            'CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST' => '64',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__TIME_COST' => '1',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS' => '1',
        ];
        $this->log = [];
        $this->app = new Application($this->project->dir, $env, function (string $line): void {
            $this->log[] = $line;
        });
        $useCases = IdentityKit::useCases($db->connection(), new FixedClock());
        $useCases->createUser->execute('editor', null, 'Editor', self::PASSWORD);
        $useCases->createUser->execute('other', null, 'Other', self::PASSWORD);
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
    private function session(string $user = 'editor'): array
    {
        $response = $this->send('POST', '/api/v1/auth/login', json_encode(['username' => $user, 'password' => self::PASSWORD], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $payload = self::json($response);

        return ['cookie' => explode(';', $response->getHeaderLine('Set-Cookie'))[0], 'csrf' => is_string($payload['csrfToken'] ?? null) ? $payload['csrfToken'] : ''];
    }

    /**
     * @param array{cookie: string, csrf: string} $session
     *
     * @return array<string, string>
     */
    private static function unsafe(array $session): array
    {
        return ['Cookie' => $session['cookie'], 'X-CSRF-Token' => $session['csrf'], 'Origin' => self::ORIGIN, 'Content-Type' => 'application/json'];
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

    /**
     * @return array{id: string, token: string, prefix: string, name: string, permissions: mixed, expiresAt: string, lastUsedAt: mixed}
     */
    private static function created(ResponseInterface $response): array
    {
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $data = self::json($response);
        foreach (['id', 'token', 'prefix', 'name', 'expiresAt'] as $key) {
            self::assertIsString($data[$key] ?? null, $key);
        }

        return [
            'id' => $data['id'],
            'token' => $data['token'],
            'prefix' => $data['prefix'],
            'name' => $data['name'],
            'permissions' => $data['permissions'] ?? null,
            'expiresAt' => $data['expiresAt'],
            'lastUsedAt' => $data['lastUsedAt'] ?? null,
        ];
    }

    private static function code(ResponseInterface $response): string
    {
        $code = self::json($response)['code'] ?? '';

        return is_string($code) ? $code : '';
    }

    /**
     * Creates a token through a fresh session.
     *
     * @param array<string, mixed> $body
     *
     * @return array{id: string, token: string, prefix: string, name: string, permissions: mixed, expiresAt: string, lastUsedAt: mixed}
     */
    private function createToken(array $body = ['name' => 'ci'], string $user = 'editor'): array
    {
        return self::created($this->send('POST', self::TOKENS, json_encode($body, JSON_THROW_ON_ERROR), self::unsafe($this->session($user))));
    }

    private function backdateSessions(int $minutes): void
    {
        self::db()->connection()->execute('UPDATE cv_identity_session SET authenticated_at = now() - make_interval(mins => :m)', ['m' => $minutes]);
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

    // ------------------------------------------------------------- creation

    #[Test]
    public function creationReturnsTheTokenOnceAndNeverTheHash(): void
    {
        $session = $this->session();
        $response = $this->send('POST', self::TOKENS, '{"name":"ci runner","expiresInDays":30,"permissions":["content.item.read"]}', self::unsafe($session));

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        $raw = self::json($response);
        $created = self::created($response);
        $token = $created['token'];
        self::assertMatchesRegularExpression('/\Acvpat_[A-Za-z0-9_-]{43}\z/D', $token);
        self::assertSame(substr($token, 0, 12), $created['prefix']);
        self::assertSame('ci runner', $created['name']);
        self::assertSame(['content.item.read'], $created['permissions']);
        self::assertNull($created['lastUsedAt']);
        self::assertArrayNotHasKey('tokenHash', $raw);
        self::assertArrayNotHasKey('hash', $raw);
        self::assertStringNotContainsString(bin2hex(hash('sha256', $token, true)), (string) $response->getBody());

        $listed = $this->send('GET', self::TOKENS, null, ['Cookie' => $session['cookie']]);
        self::assertSame(200, $listed->getStatusCode());
        $body = (string) $listed->getBody();
        self::assertStringNotContainsString($token, $body);
        self::assertStringNotContainsString(substr($token, 12), $body);
        self::assertStringNotContainsString(bin2hex(hash('sha256', $token, true)), $body);
        $items = self::json($listed)['items'] ?? null;
        self::assertIsArray($items);
        self::assertCount(1, $items);
        $item = $items[0];
        self::assertIsArray($item);
        self::assertSame($created['id'], $item['id']);
        self::assertSame(['id', 'name', 'prefix', 'permissions', 'createdAt', 'expiresAt', 'lastUsedAt'], array_keys($item));
    }

    #[Test]
    public function aTokenWithoutPermissionsAndWithADateIsAccepted(): void
    {
        $date = gmdate('Y-m-d\TH:i:s\Z', time() + 10 * 86400);
        $created = $this->createToken(['name' => 'dated', 'expiresAt' => $date]);

        self::assertNull($created['permissions']);
        self::assertSame($date, $created['expiresAt']);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'no name' => ['{}', 422, 'identity.validation.failed'];
        yield 'name not a string' => ['{"name":5}', 422, 'identity.validation.failed'];
        yield 'empty name' => ['{"name":""}', 422, 'identity.token.invalid_name'];
        yield 'days not an integer' => ['{"name":"a","expiresInDays":"30"}', 422, 'identity.validation.failed'];
        yield 'days out of range' => ['{"name":"a","expiresInDays":366}', 422, 'identity.token.invalid_expiry'];
        yield 'days and date' => ['{"name":"a","expiresInDays":5,"expiresAt":"2099-01-01T00:00:00Z"}', 422, 'identity.token.invalid_expiry'];
        yield 'date not a date' => ['{"name":"a","expiresAt":"tomorrow"}', 422, 'identity.validation.failed'];
        yield 'date in the past' => ['{"name":"a","expiresAt":"2001-01-01T00:00:00Z"}', 422, 'identity.token.invalid_expiry'];
        yield 'permissions not a list' => ['{"name":"a","permissions":"content.item.read"}', 422, 'identity.validation.failed'];
        yield 'permission not a string' => ['{"name":"a","permissions":[1]}', 422, 'identity.validation.failed'];
        yield 'bad permission format' => ['{"name":"a","permissions":["content.read"]}', 422, 'identity.token.invalid_permission'];
        yield 'unknown member' => ['{"name":"a","admin":true}', 422, 'identity.validation.failed'];
        yield 'not json' => ['{"name":', 400, 'http.bad_request'];
    }

    #[Test]
    #[DataProvider('invalidBodies')]
    public function aBadRequestBodyIsRefusedAndNothingIsStored(string $body, int $status, string $code): void
    {
        $response = $this->send('POST', self::TOKENS, $body, self::unsafe($this->session()));

        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame($code, self::code($response));
        self::assertSame(0, (int) (self::db()->connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_token')['n'] ?? -1));
    }

    #[Test]
    public function aFieldErrorNamesTheFieldNotTheValue(): void
    {
        $response = $this->send('POST', self::TOKENS, '{"name":"a","permissions":["SECRET-looking-value"]}', self::unsafe($this->session()));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('/permissions', (string) $response->getBody());
        self::assertStringNotContainsString('SECRET-looking-value', (string) $response->getBody());
    }

    // ------------------------------------------------- session-only management

    #[Test]
    public function anAnonymousCallerGets401OnEveryTokenOperation(): void
    {
        $id = '00000000-0000-4000-8000-000000000000';

        self::assertSame(401, $this->send('GET', self::TOKENS)->getStatusCode());
        self::assertSame(401, $this->send('POST', self::TOKENS, '{"name":"a"}', ['Content-Type' => 'application/json'])->getStatusCode());
        self::assertSame(401, $this->send('DELETE', self::TOKENS . '/' . $id)->getStatusCode());
    }

    #[Test]
    public function creationNeedsTheCsrfTokenAndAnAllowedOrigin(): void
    {
        $session = $this->session();
        $base = ['Cookie' => $session['cookie'], 'Content-Type' => 'application/json'];

        foreach ([
            'no token' => $base + ['Origin' => self::ORIGIN],
            'wrong token' => $base + ['Origin' => self::ORIGIN, 'X-CSRF-Token' => 'wrong'],
            'no origin' => $base + ['X-CSRF-Token' => $session['csrf']],
            'foreign origin' => $base + ['Origin' => 'https://evil.example.org', 'X-CSRF-Token' => $session['csrf']],
        ] as $label => $headers) {
            $response = $this->send('POST', self::TOKENS, '{"name":"a"}', $headers);
            self::assertSame(403, $response->getStatusCode(), $label);
            self::assertSame('identity.csrf.failed', self::code($response), $label);
        }
        self::assertSame(0, (int) (self::db()->connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_token')['n'] ?? -1));
    }

    #[Test]
    public function aSessionOlderThanTenMinutesMustSignInAgain(): void
    {
        $session = $this->session();
        $created = self::created($this->send('POST', self::TOKENS, '{"name":"a"}', self::unsafe($session)));
        $this->backdateSessions(11);

        foreach ([
            $this->send('GET', self::TOKENS, null, ['Cookie' => $session['cookie']]),
            $this->send('POST', self::TOKENS, '{"name":"b"}', self::unsafe($session)),
            $this->send('DELETE', self::TOKENS . '/' . $created['id'], null, self::unsafe($session)),
        ] as $response) {
            self::assertSame(403, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame('identity.auth.reauthentication_required', self::code($response));
        }
        self::assertSame(1, (int) (self::db()->connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_token WHERE revoked_at IS NULL')['n'] ?? -1));

        // The session itself still works for other operations, and a new login restores the right.
        self::assertSame(200, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $session['cookie']])->getStatusCode());
        self::assertSame(200, $this->send('GET', self::TOKENS, null, ['Cookie' => $this->session()['cookie']])->getStatusCode());
    }

    #[Test]
    public function aSessionJustUnderTenMinutesStillWorks(): void
    {
        $session = $this->session();
        $this->backdateSessions(9);

        self::assertSame(201, $this->send('POST', self::TOKENS, '{"name":"a"}', self::unsafe($session))->getStatusCode());
    }

    #[Test]
    public function aBearerRequestCanNeverCreateListOrRevokeTokens(): void
    {
        $created = $this->createToken();
        $bearer = ['Authorization' => 'Bearer ' . $created['token'], 'Content-Type' => 'application/json'];

        foreach ([
            $this->send('POST', self::TOKENS, '{"name":"more"}', $bearer),
            $this->send('GET', self::TOKENS, null, $bearer),
            $this->send('DELETE', self::TOKENS . '/' . $created['id'], null, $bearer),
        ] as $response) {
            self::assertSame(403, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame('identity.auth.reauthentication_required', self::code($response));
        }
        self::assertSame(1, (int) (self::db()->connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_token WHERE revoked_at IS NULL')['n'] ?? -1));
    }

    // --------------------------------------------------------------- revoke

    #[Test]
    public function revokeEndsTheTokenAndHidesItFromTheList(): void
    {
        $session = $this->session();
        $created = self::created($this->send('POST', self::TOKENS, '{"name":"a"}', self::unsafe($session)));
        $bearer = ['Authorization' => 'Bearer ' . $created['token']];
        self::assertSame(200, $this->send('GET', '/api/v1/contents', null, $bearer)->getStatusCode());

        $response = $this->send('DELETE', self::TOKENS . '/' . $created['id'], null, self::unsafe($session));

        self::assertSame(204, $response->getStatusCode());
        $after = $this->send('GET', '/api/v1/contents', null, $bearer);
        self::assertSame(401, $after->getStatusCode());
        self::assertSame('identity.token.invalid', self::code($after));
        self::assertSame([], self::json($this->send('GET', self::TOKENS, null, ['Cookie' => $session['cookie']]))['items']);
        // Revoking again is not an error.
        self::assertSame(204, $this->send('DELETE', self::TOKENS . '/' . $created['id'], null, self::unsafe($session))->getStatusCode());
    }

    #[Test]
    public function anotherUsersTokenAndAnUnknownIdBothGive404AndChangeNothing(): void
    {
        $foreign = $this->createToken(['name' => 'theirs'], 'other');
        $session = $this->session();

        foreach ([$foreign['id'], '00000000-0000-4000-8000-000000000000', 'not-a-uuid'] as $id) {
            $response = $this->send('DELETE', self::TOKENS . '/' . $id, null, self::unsafe($session));
            self::assertSame(404, $response->getStatusCode(), $id);
            self::assertSame('identity.token.not_found', self::code($response));
        }
        self::assertSame(200, $this->send('GET', '/api/v1/contents', null, ['Authorization' => 'Bearer ' . $foreign['token']])->getStatusCode());
        self::assertSame([], self::json($this->send('GET', self::TOKENS, null, ['Cookie' => $session['cookie']]))['items']);
    }

    // -------------------------------------------------------------- bearer

    #[Test]
    public function aBearerTokenReadsTheApiAndWritesWithoutCsrfOrOrigin(): void
    {
        $created = $this->createToken();
        $bearer = ['Authorization' => 'Bearer ' . $created['token']];

        self::assertSame(200, $this->send('GET', '/api/v1/contents', null, $bearer)->getStatusCode());
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $response = $this->send($method, '/api/v1/contents/00000000-0000-4000-8000-000000000000', '{}', $bearer + ['Content-Type' => 'application/json']);
            self::assertNotSame('identity.csrf.failed', self::code($response), $method);
            self::assertNotSame(401, $response->getStatusCode(), $method);
        }
        $post = $this->send('POST', '/api/v1/contents', '{}', $bearer + ['Content-Type' => 'application/json', 'Origin' => 'https://evil.example.org']);
        self::assertNotSame('identity.csrf.failed', self::code($post));
    }

    #[Test]
    public function aBearerTokenCannotUseTheSessionOnlyOperations(): void
    {
        $created = $this->createToken();
        $response = $this->send('POST', '/api/v1/auth/logout-all', null, ['Authorization' => 'Bearer ' . $created['token']]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('identity.auth.session_required', self::code($response));
    }

    #[Test]
    public function aCookieTogetherWithABearerTokenIsStillAmbiguous(): void
    {
        $created = $this->createToken();
        $session = $this->session();
        $response = $this->send('GET', '/api/v1/contents', null, ['Cookie' => $session['cookie'], 'Authorization' => 'Bearer ' . $created['token']]);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('identity.auth.ambiguous_credentials', self::code($response));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badAuthorization(): iterable
    {
        yield 'not a token' => ['Bearer abc'];
        yield 'session-like' => ['Bearer ' . 'abcdefghijklmnopqrstuvwxyzabcdefghijklmnopq'];
        yield 'unknown well formed' => ['Bearer cvpat_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'];
        yield 'no value' => ['Bearer'];
        yield 'lower case scheme, bad value' => ['bearer cvpat_short'];
    }

    #[Test]
    #[DataProvider('badAuthorization')]
    public function aMalformedOrUnknownBearerGivesOne401(string $header): void
    {
        $response = $this->send('GET', '/api/v1/contents', null, ['Authorization' => $header]);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('identity.token.invalid', self::code($response));
    }

    #[Test]
    public function anExpiredAndARevokedTokenGiveTheSameResponseAsAnUnknownOne(): void
    {
        $expired = $this->createToken(['name' => 'old']);
        $revoked = $this->createToken(['name' => 'gone']);
        $db = self::db()->connection();
        $db->execute("UPDATE cv_identity_token SET created_at = now() - interval '2 days', expires_at = now() - interval '1 day' WHERE id = :id", ['id' => $expired['id']]);
        $db->execute('UPDATE cv_identity_token SET revoked_at = now() WHERE id = :id', ['id' => $revoked['id']]);

        $strip = static fn(ResponseInterface $r): string => (string) preg_replace('/"correlationId":"[^"]*"/', '', (string) $r->getBody());
        $unknown = $this->send('GET', '/api/v1/contents', null, ['Authorization' => 'Bearer cvpat_' . str_repeat('B', 43)]);
        foreach ([$expired, $revoked] as $token) {
            $response = $this->send('GET', '/api/v1/contents', null, ['Authorization' => 'Bearer ' . $token['token']]);
            self::assertSame(401, $response->getStatusCode());
            self::assertSame('identity.token.invalid', self::code($response));
            self::assertSame($strip($unknown), $strip($response));
        }
    }

    #[Test]
    public function aDisabledUsersTokenGivesTheSame401(): void
    {
        $created = $this->createToken();
        $code = $this->cli(['user:disable', 'editor'])[0];
        self::assertSame(0, $code);

        $response = $this->send('GET', '/api/v1/contents', null, ['Authorization' => 'Bearer ' . $created['token']]);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('identity.token.invalid', self::code($response));
        self::assertNotNull(self::db()->connection()->fetchOne('SELECT revoked_at FROM cv_identity_token WHERE revoked_at IS NOT NULL'), 'Disabling revoked the token row.');
    }

    #[Test]
    public function aPasswordChangeKeepsTokensValid(): void
    {
        $created = $this->createToken();
        $session = $this->session();
        $body = json_encode(['currentPassword' => self::PASSWORD, 'newPassword' => 'another long synthetic phrase 42'], JSON_THROW_ON_ERROR);

        self::assertSame(200, $this->send('POST', '/api/v1/auth/password', $body, self::unsafe($session))->getStatusCode());

        self::assertSame(200, $this->send('GET', '/api/v1/contents', null, ['Authorization' => 'Bearer ' . $created['token']])->getStatusCode());
    }

    #[Test]
    public function lastUsedIsRecordedByARealRequest(): void
    {
        $created = $this->createToken();
        $this->send('GET', '/api/v1/contents', null, ['Authorization' => 'Bearer ' . $created['token']]);

        $row = self::db()->connection()->fetchOne('SELECT last_used_at FROM cv_identity_token WHERE id = :id', ['id' => $created['id']]);
        self::assertNotNull($row['last_used_at'] ?? null);
        $listed = self::json($this->send('GET', self::TOKENS, null, ['Cookie' => $this->session()['cookie']]));
        $items = $listed['items'] ?? null;
        self::assertIsArray($items);
        $item = $items[0] ?? null;
        self::assertIsArray($item);
        self::assertNotNull($item['lastUsedAt']);
    }

    #[Test]
    public function noTokenValueAppearsInFailureBodiesOrLogLines(): void
    {
        $created = $this->createToken();
        $token = $created['token'];
        $session = $this->session();
        $responses = [
            $this->send('GET', '/api/v1/contents', null, ['Authorization' => 'Bearer ' . $token . 'x']),
            $this->send('GET', '/api/v1/contents', null, ['Authorization' => 'Bearer ' . substr($token, 0, 40)]),
            $this->send('POST', self::TOKENS, '{"name":"a"}', ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json']),
            $this->send('GET', '/api/v1/contents', null, ['Authorization' => 'Bearer ' . $token, 'Cookie' => $session['cookie']]),
        ];
        // An unexpected failure: the token table is missing.
        $db = self::db()->connection();
        $db->execute('ALTER TABLE cv_identity_token RENAME TO cv_identity_token_gone');
        try {
            $responses[] = $this->send('GET', '/api/v1/contents', null, ['Authorization' => 'Bearer ' . $token]);
        } finally {
            $db->execute('ALTER TABLE cv_identity_token_gone RENAME TO cv_identity_token');
        }
        self::assertSame(500, $responses[4]->getStatusCode());

        $seen = implode("\n", [...array_map(static fn(ResponseInterface $r): string => (string) $r->getBody() . "\n" . json_encode($r->getHeaders()), $responses), ...$this->log]);
        self::assertStringNotContainsString($token, $seen);
        self::assertStringNotContainsString(substr($token, 12), $seen);
        self::assertStringNotContainsString(bin2hex(hash('sha256', $token, true)), $seen);
        self::assertNotSame([], $this->log);
    }

    // ------------------------------------------------------------------ CLI

    #[Test]
    public function theCliListsTokensWithoutTheirValuesAndRevokesById(): void
    {
        $created = $this->createToken(['name' => 'ci runner']);

        [$code, $out, $err] = $this->cli(['user:token:list', 'editor']);
        self::assertSame(0, $code, $err);
        self::assertStringContainsString($created['id'], $out);
        self::assertStringContainsString('ci runner', $out);
        self::assertStringContainsString($created['prefix'], $out);
        self::assertStringNotContainsString($created['token'], $out);
        self::assertStringNotContainsString(substr($created['token'], 12), $out);

        [$code, $out, $err] = $this->cli(['user:token:revoke', $created['id']]);
        self::assertSame(0, $code, $err);
        self::assertStringContainsString($created['id'], $out);
        self::assertSame(401, $this->send('GET', '/api/v1/contents', null, ['Authorization' => 'Bearer ' . $created['token']])->getStatusCode());

        // Revoked tokens stay in the operator list.
        [, $out] = $this->cli(['user:token:list', 'editor']);
        self::assertStringContainsString($created['id'], $out);
    }

    #[Test]
    public function theCliReportsMissingUsersAndTokens(): void
    {
        self::assertSame(1, $this->cli(['user:token:list', 'ghost'])[0]);
        self::assertSame(1, $this->cli(['user:token:revoke', '00000000-0000-4000-8000-000000000000'])[0]);
        self::assertSame(1, $this->cli(['user:token:revoke', 'not-a-uuid'])[0]);
        [$code, $out] = $this->cli(['user:token:list', 'other']);
        self::assertSame(0, $code);
        self::assertStringContainsString('no tokens', $out);
    }

    #[Test]
    public function theCliCannotCreateTokens(): void
    {
        self::assertSame(2, $this->cli(['user:token:create', 'editor'])[0]);
    }
}
