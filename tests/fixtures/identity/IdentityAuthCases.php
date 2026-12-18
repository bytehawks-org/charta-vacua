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
 * Authentication flow through `Application::handleHttp` (ADR-025 sections 3, 4, 7, 8):
 * login, cookie attributes, CSRF and Origin checks, throttling, logout and password change.
 */
abstract class IdentityAuthCases extends TestCase
{
    private const string ORIGIN = 'https://cms.example.com';
    private const string PASSWORD = 'correct horse battery staple';
    private const string NEW_PASSWORD = 'another long synthetic phrase 42';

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
        $db = self::$db ?? throw new \LogicException('No database.');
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
        IdentityKit::useCases($db->connection(), new FixedClock())->createUser->execute('editor', null, 'Editor', self::PASSWORD);
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    /**
     * @param array<string, string> $headers
     */
    private function send(string $method, string $target, ?string $body = null, array $headers = []): ResponseInterface
    {
        return $this->app->handleHttp(new ServerRequest($method, $target, $headers, $body));
    }

    private function login(string $password = self::PASSWORD, string $user = 'editor'): ResponseInterface
    {
        return $this->send('POST', '/api/v1/auth/login', json_encode(['username' => $user, 'password' => $password], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']);
    }

    /**
     * @return array{cookie: string, csrf: string}
     */
    private function session(): array
    {
        $response = $this->login();
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $csrf = is_array($payload) ? ($payload['csrfToken'] ?? '') : '';

        return ['cookie' => explode(';', $response->getHeaderLine('Set-Cookie'))[0], 'csrf' => is_string($csrf) ? $csrf : ''];
    }

    private static function code(ResponseInterface $response): string
    {
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $code = is_array($payload) ? ($payload['code'] ?? '') : '';

        return is_string($code) ? $code : '';
    }

    #[Test]
    public function loginSetsAHardenedCookieAndNoStoreCaching(): void
    {
        $response = $this->login();

        self::assertSame(200, $response->getStatusCode());
        $cookie = $response->getHeaderLine('Set-Cookie');
        self::assertStringStartsWith('__Host-charta_session=', $cookie);
        foreach (['Path=/', 'Secure', 'HttpOnly', 'SameSite=Lax'] as $attribute) {
            self::assertStringContainsString($attribute, $cookie);
        }
        self::assertStringNotContainsString('Domain', $cookie);
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function badCredentialsLookTheSameForUnknownAndKnownUsers(): void
    {
        $known = $this->login('wrong password value');
        $unknown = $this->login('wrong password value', 'ghost');

        self::assertSame(401, $known->getStatusCode());
        self::assertSame(401, $unknown->getStatusCode());
        // The correlation id differs per request; everything else must be identical.
        self::assertSame(
            preg_replace('/"correlationId":"[^"]*"/', '', (string) $known->getBody()),
            preg_replace('/"correlationId":"[^"]*"/', '', (string) $unknown->getBody()),
        );
        self::assertSame('', $known->getHeaderLine('Set-Cookie'));
    }

    #[Test]
    public function repeatedFailuresAreThrottledWithRetryAfter(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(401, $this->login('wrong password value')->getStatusCode());
        }
        $blocked = $this->login('wrong password value');

        self::assertSame(429, $blocked->getStatusCode());
        self::assertGreaterThan(0, (int) $blocked->getHeaderLine('Retry-After'));
        // The correct password does not bypass the throttle.
        self::assertSame(429, $this->login()->getStatusCode());
    }

    #[Test]
    public function theApiNeedsASessionAndUnknownPathsAreUnauthorizedToo(): void
    {
        self::assertSame(401, $this->send('GET', '/api/v1/contents')->getStatusCode());
        self::assertSame(401, $this->send('GET', '/api/v1/nothing-here')->getStatusCode());
        self::assertSame(401, $this->send('GET', '/api/')->getStatusCode());
        self::assertSame(200, $this->send('GET', '/healthz')->getStatusCode());
    }

    #[Test]
    public function aSessionReadsTheApiAndAnonymousSessionProbeIsOpen(): void
    {
        $session = $this->session();

        self::assertSame(200, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $session['cookie']])->getStatusCode());
        self::assertSame(200, $this->send('GET', '/api/v1/auth/session', null, ['Cookie' => $session['cookie']])->getStatusCode());
        self::assertSame(200, $this->send('GET', '/api/v1/auth/session')->getStatusCode());
    }

    #[Test]
    public function unsafeMethodsNeedTheCsrfTokenAndAnAllowedOrigin(): void
    {
        $session = $this->session();
        $json = ['Content-Type' => 'application/json', 'Cookie' => $session['cookie']];
        $body = '{}';
        $cases = [
            'no token, no origin' => $json,
            'no token' => $json + ['Origin' => self::ORIGIN],
            'wrong token' => $json + ['Origin' => self::ORIGIN, 'X-CSRF-Token' => 'wrong'],
            'no origin' => $json + ['X-CSRF-Token' => $session['csrf']],
            'foreign origin' => $json + ['Origin' => 'https://evil.example.org', 'X-CSRF-Token' => $session['csrf']],
        ];

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            foreach ($cases as $label => $headers) {
                $response = $this->send($method, '/api/v1/contents/00000000-0000-4000-8000-000000000000', $body, $headers);
                self::assertSame(403, $response->getStatusCode(), $method . ' ' . $label);
                self::assertSame('identity.csrf.failed', self::code($response), $method . ' ' . $label);
            }
        }
    }

    #[Test]
    public function aCookieTogetherWithABearerIsAmbiguous(): void
    {
        $session = $this->session();
        $response = $this->send('GET', '/api/v1/contents', null, ['Cookie' => $session['cookie'], 'Authorization' => 'Bearer abc']);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('identity.auth.ambiguous_credentials', self::code($response));
    }

    #[Test]
    public function logoutEndsTheSession(): void
    {
        $session = $this->session();
        $headers = ['Cookie' => $session['cookie'], 'X-CSRF-Token' => $session['csrf'], 'Origin' => self::ORIGIN];

        self::assertSame(204, $this->send('POST', '/api/v1/auth/logout', null, $headers)->getStatusCode());
        self::assertSame(401, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $session['cookie']])->getStatusCode());
    }

    #[Test]
    public function logoutAllEndsEverySessionOfTheUser(): void
    {
        $first = $this->session();
        $second = $this->session();
        $headers = ['Cookie' => $second['cookie'], 'X-CSRF-Token' => $second['csrf'], 'Origin' => self::ORIGIN];

        self::assertSame(204, $this->send('POST', '/api/v1/auth/logout-all', null, $headers)->getStatusCode());
        self::assertSame(401, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $first['cookie']])->getStatusCode());
        self::assertSame(401, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $second['cookie']])->getStatusCode());
    }

    #[Test]
    public function aPasswordChangeRotatesTheSessionAndRevokesTheOthers(): void
    {
        $other = $this->session();
        $current = $this->session();
        $headers = ['Cookie' => $current['cookie'], 'X-CSRF-Token' => $current['csrf'], 'Origin' => self::ORIGIN, 'Content-Type' => 'application/json'];
        $body = json_encode(['currentPassword' => self::PASSWORD, 'newPassword' => self::NEW_PASSWORD], JSON_THROW_ON_ERROR);

        $response = $this->send('POST', '/api/v1/auth/password', $body, $headers);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $rotated = explode(';', $response->getHeaderLine('Set-Cookie'))[0];
        self::assertNotSame('', $rotated);
        self::assertNotSame($current['cookie'], $rotated);
        self::assertSame(401, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $other['cookie']])->getStatusCode());
        self::assertSame(401, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $current['cookie']])->getStatusCode());
        self::assertSame(200, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $rotated])->getStatusCode());
        self::assertSame(401, $this->login()->getStatusCode());
        self::assertSame(200, $this->login(self::NEW_PASSWORD)->getStatusCode());
    }

    #[Test]
    public function aPreflightFromAnAllowedOriginIsAnsweredWithoutAuthentication(): void
    {
        $env = self::$db?->env() ?? [];
        $app = new Application($this->project->dir, $env, static function (string $line): void {});
        $this->project->config('{"http": {"cors": {"allowed_origins": ["' . self::ORIGIN . '"]}}}');
        $app = new Application($this->project->dir, $env, static function (string $line): void {});
        $request = new ServerRequest('OPTIONS', '/api/v1/contents', ['Origin' => self::ORIGIN, 'Access-Control-Request-Method' => 'POST']);
        $response = $app->handleHttp($request);

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(self::ORIGIN, $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));

        $foreign = $app->handleHttp(new ServerRequest('OPTIONS', '/api/v1/contents', ['Origin' => 'https://evil.example.org', 'Access-Control-Request-Method' => 'POST']));
        self::assertSame('', $foreign->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function noTokenOrPasswordAppearsInFailureBodiesOrLogLines(): void
    {
        $wrong = 'wrong synthetic password 9911';
        $session = $this->session();
        $token = substr($session['cookie'], strlen('__Host-charta_session='));
        $attacker = 'attacker-csrf-value-5523';
        $reset = 'reset-token-value-7731';
        $json = ['Content-Type' => 'application/json'];
        $responses = [
            $this->login($wrong),
            $this->login($wrong, 'ghost'),
            $this->send('POST', '/api/v1/auth/login', '{"username":"editor","password":' . json_encode($wrong) . ',"extra":1}', $json),
            $this->send('POST', '/api/v1/auth/login', '{"username":', $json),
            $this->send('POST', '/api/v1/auth/password-reset', json_encode(['token' => $reset, 'newPassword' => $wrong], JSON_THROW_ON_ERROR), $json),
            $this->send('POST', '/api/v1/auth/password', json_encode(['currentPassword' => $wrong, 'newPassword' => $wrong], JSON_THROW_ON_ERROR), $json + ['Cookie' => $session['cookie'], 'X-CSRF-Token' => $attacker, 'Origin' => self::ORIGIN]),
            $this->send('POST', '/api/v1/auth/password', json_encode(['currentPassword' => $wrong, 'newPassword' => 'short'], JSON_THROW_ON_ERROR), $json + ['Cookie' => $session['cookie'], 'X-CSRF-Token' => $session['csrf'], 'Origin' => self::ORIGIN]),
            $this->send('GET', '/api/v1/contents', null, ['Cookie' => $session['cookie'], 'Authorization' => 'Bearer ' . $attacker]),
            $this->send('GET', '/api/v1/contents', null, ['Cookie' => '__Host-charta_session=' . str_repeat('Z', 43)]),
        ];
        // Throttle the account, then fail once more with the throttled response in the set.
        for ($i = 0; $i < 6; ++$i) {
            $responses[] = $this->login($wrong);
        }

        // An unexpected failure (the session table is missing) must give a plain 500 and a log line without secrets.
        $db = self::$db ?? throw new \LogicException('No database.');
        $db->connection()->execute('ALTER TABLE cv_identity_session RENAME TO cv_identity_session_gone');
        try {
            $responses[] = $this->send('GET', '/api/v1/contents', null, ['Cookie' => $session['cookie']]);
            $responses[] = $this->login();
        } finally {
            $db->connection()->execute('ALTER TABLE cv_identity_session_gone RENAME TO cv_identity_session');
        }
        self::assertSame(500, $responses[count($responses) - 2]->getStatusCode());

        $seen = implode("\n", [...array_map(static fn(ResponseInterface $r): string => (string) $r->getBody() . "\n" . json_encode($r->getHeaders()), $responses), ...$this->log]);
        foreach ([$wrong, $token, $session['csrf'], $attacker, $reset, self::PASSWORD] as $secret) {
            self::assertStringNotContainsString($secret, $seen);
        }
        // Only the login and session responses may carry the cookie.
        foreach ($responses as $response) {
            self::assertStringNotContainsString('__Host-charta_session=' . $token, (string) $response->getBody());
        }
        self::assertNotSame([], $this->log, 'The unexpected failure is logged.');
    }
}
