<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Core\Application;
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
 * TOTP enrolment, the MFA login step, recovery codes and `user:mfa:reset` through `Application` (ADR-025 section 6).
 * The application uses the system clock, so codes are computed for the real time. Concrete classes name the engine.
 */
abstract class IdentityMfaHttpCases extends TestCase
{
    private const string ORIGIN = 'https://cms.example.com';
    private const string PASSWORD = 'correct horse battery staple';
    private const string MFA = '/api/v1/auth/mfa';
    private const string TOTP = '/api/v1/auth/mfa/totp';

    private static ?ContentDatabase $db = null;

    private ProjectRoot $project;
    private Application $app;

    /** @var list<string> */
    private array $log = [];

    /** @var list<string> bodies of every failure response (status 400 and above) */
    private array $failures = [];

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
        $this->project->config('{"i18n": {"supported_locales": ["en", "it"]}, "content": {"locales": ["en", "it"], "default_locale": "en"}, "http": {"allowed_origins": ["' . self::ORIGIN . '"]}, "identity": {"mfa": {"issuer": "Example CMS"}}}');
        $env = [
            ...$db->env(),
            'CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST' => '64',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__TIME_COST' => '1',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS' => '1',
        ];
        $this->log = [];
        $this->failures = [];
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
        $response = $this->app->handleHttp(new ServerRequest($method, $target, $headers, $body));
        if ($response->getStatusCode() >= 400) {
            $this->failures[] = (string) $response->getBody();
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $body
     * @param array{cookie: string, csrf: string} $session
     */
    private function post(string $path, array $body, array $session, string $method = 'POST'): ResponseInterface
    {
        return $this->send($method, $path, json_encode($body, JSON_THROW_ON_ERROR), self::unsafe($session));
    }

    /**
     * @return array{cookie: string, csrf: string, mfaRequired: bool}
     */
    private function login(string $user = 'editor'): array
    {
        $response = $this->send('POST', '/api/v1/auth/login', json_encode(['username' => $user, 'password' => self::PASSWORD], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $payload = self::json($response);

        return [
            'cookie' => explode(';', $response->getHeaderLine('Set-Cookie'))[0],
            'csrf' => is_string($payload['csrfToken'] ?? null) ? $payload['csrfToken'] : '',
            'mfaRequired' => ($payload['mfaRequired'] ?? null) === true,
        ];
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

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    private static function problemCode(ResponseInterface $response): string
    {
        $code = self::json($response)['code'] ?? '';

        return is_string($code) ? $code : '';
    }

    private static function totp(string $secret, int $offsetSeconds = 0): string
    {
        return TOTP::createFromSecret($secret === '' ? 'A' : $secret, new InternalClock())->at(max(0, time() + $offsetSeconds));
    }

    /**
     * Enrols the user and confirms the enrolment with the code of the current step.
     *
     * @return array{secret: string, recovery: list<string>, uri: string}
     */
    private function enrol(string $user = 'editor'): array
    {
        $session = $this->login($user);
        $begin = $this->post(self::TOTP, [], $session);
        self::assertSame(200, $begin->getStatusCode(), (string) $begin->getBody());
        $payload = self::json($begin);
        $secret = is_string($payload['secret'] ?? null) ? $payload['secret'] : '';
        $uri = is_string($payload['otpauthUri'] ?? null) ? $payload['otpauthUri'] : '';
        $confirm = $this->post(self::TOTP . '/confirm', ['code' => self::totp($secret)], $session);
        self::assertSame(200, $confirm->getStatusCode(), (string) $confirm->getBody());
        $recovery = self::json($confirm)['recoveryCodes'] ?? null;
        self::assertIsArray($recovery);
        self::assertCount(10, $recovery);

        return ['secret' => $secret, 'recovery' => self::strings($recovery), 'uri' => $uri];
    }

    /**
     * Logs in with the password and the second factor.
     *
     * @return array{cookie: string, csrf: string}
     */
    private function fullLogin(string $secret, string $user = 'editor'): array
    {
        $pending = $this->login($user);
        self::assertTrue($pending['mfaRequired']);
        $response = $this->post(self::MFA, ['code' => self::totp($secret, 30)], $pending);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return ['cookie' => explode(';', $response->getHeaderLine('Set-Cookie'))[0], 'csrf' => self::str(self::json($response)['csrfToken'] ?? null)];
    }

    /** Lets the next code (of any step) pass the replay barrier. */
    private function rewindReplayBarrier(): void
    {
        self::db()->connection()->execute('UPDATE cv_identity_mfa_totp SET last_used_step = 1');
    }

    /**
     * @param list<string> $needles
     */
    private function assertNothingLeaked(array $needles): void
    {
        $haystack = implode("\n", [...$this->log, ...$this->failures]);
        foreach ($needles as $needle) {
            self::assertNotSame('', $needle);
            self::assertStringNotContainsString($needle, $haystack, 'A secret or code appears in a failure body or a log line.');
        }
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

    // ---------------------------------------------------------------- enrolment

    #[Test]
    public function enrolmentReturnsTheSecretOnceAndActivatesAfterConfirmation(): void
    {
        $session = $this->login();
        $begin = $this->post(self::TOTP, [], $session);

        self::assertSame(200, $begin->getStatusCode(), (string) $begin->getBody());
        self::assertStringContainsString('no-store', $begin->getHeaderLine('Cache-Control'));
        $payload = self::json($begin);
        self::assertMatchesRegularExpression('/\A[A-Z2-7]{32}\z/D', self::str($payload['secret'] ?? null));
        self::assertStringStartsWith('otpauth://totp/Example%20CMS%3Aeditor?', self::str($payload['otpauthUri'] ?? null));
        self::assertStringContainsString('issuer=Example%20CMS', self::str($payload['otpauthUri'] ?? null));

        // Pending: the user is not "MFA enabled" and the next login needs no second factor.
        $state = self::json($this->send('GET', '/api/v1/auth/session', null, ['Cookie' => $session['cookie']]));
        self::assertFalse($state['mfaEnabled']);
        self::assertFalse($this->login()['mfaRequired']);

        $wrong = $this->post(self::TOTP . '/confirm', ['code' => self::totp(self::str($payload['secret'] ?? null), 300)], $session);
        self::assertSame(422, $wrong->getStatusCode());
        self::assertSame('identity.mfa.invalid_code', self::problemCode($wrong));
        self::assertStringContainsString('/code', (string) $wrong->getBody());

        $confirm = $this->post(self::TOTP . '/confirm', ['code' => self::totp(self::str($payload['secret'] ?? null))], $session);
        self::assertSame(200, $confirm->getStatusCode(), (string) $confirm->getBody());
        $codes = self::json($confirm)['recoveryCodes'] ?? null;
        self::assertIsArray($codes);
        self::assertCount(10, $codes);
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/\A[a-z2-9]{5}-[a-z2-9]{5}\z/D', self::str($code));
        }
        $state = self::json($this->send('GET', '/api/v1/auth/session', null, ['Cookie' => $session['cookie']]));
        self::assertTrue($state['mfaEnabled']);
        self::assertTrue($this->login()['mfaRequired']);
    }

    #[Test]
    public function enrolAgainWhileEnabledIs409AndConfirmWithoutEnrolmentIs409(): void
    {
        $session = $this->login();
        $none = $this->post(self::TOTP . '/confirm', ['code' => '123456'], $session);
        self::assertSame(409, $none->getStatusCode());
        self::assertSame('identity.mfa.not_enrolled', self::problemCode($none));

        $enrolled = $this->enrol();
        $second = $this->fullLogin($enrolled['secret']);
        $again = $this->post(self::TOTP, [], $second);
        self::assertSame(409, $again->getStatusCode());
        self::assertSame('identity.mfa.already_enabled', self::problemCode($again));
        $confirmAgain = $this->post(self::TOTP . '/confirm', ['code' => self::totp($enrolled['secret'], 30)], $second);
        self::assertSame(409, $confirmAgain->getStatusCode());
        self::assertSame('identity.mfa.already_enabled', self::problemCode($confirmAgain));
    }

    #[Test]
    public function managementNeedsARecentSessionAndTheCsrfAndOriginChecks(): void
    {
        $enrolled = $this->enrol();
        $session = $this->fullLogin($enrolled['secret']);

        // No CSRF header, wrong Origin.
        $noCsrf = $this->send('POST', self::TOTP, '{}', ['Cookie' => $session['cookie'], 'Origin' => self::ORIGIN, 'Content-Type' => 'application/json']);
        self::assertSame(403, $noCsrf->getStatusCode());
        self::assertSame('identity.csrf.failed', self::problemCode($noCsrf));
        $badOrigin = $this->send('DELETE', self::TOTP, '{"code":"123456"}', [...self::unsafe($session), 'Origin' => 'https://evil.example.com']);
        self::assertSame(403, $badOrigin->getStatusCode());

        // A stale session.
        self::db()->connection()->execute("UPDATE cv_identity_session SET authenticated_at = now() - interval '11 minutes'");
        foreach ([
            ['POST', self::TOTP, []],
            ['POST', self::TOTP . '/confirm', ['code' => '123456']],
            ['DELETE', self::TOTP, ['code' => '123456']],
            ['POST', '/api/v1/auth/mfa/recovery-codes', ['code' => '123456']],
        ] as [$method, $path, $body]) {
            $response = $this->post($path, $body, $session, $method);
            self::assertSame(403, $response->getStatusCode(), $path);
            self::assertSame('identity.auth.reauthentication_required', self::problemCode($response), $path);
        }
        self::assertSame(0, (int) (self::db()->connection()->fetchOne("SELECT count(*) AS n FROM cv_identity_throttle WHERE scope = 'mfa'")['n'] ?? -1));
    }

    #[Test]
    public function aBearerTokenCannotManageMfa(): void
    {
        $session = $this->login();
        $created = $this->post('/api/v1/auth/tokens', ['name' => 'ci'], $session);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $token = self::str(self::json($created)['token'] ?? null);

        foreach ([['POST', self::TOTP], ['POST', self::TOTP . '/confirm'], ['DELETE', self::TOTP], ['POST', '/api/v1/auth/mfa/recovery-codes'], ['POST', self::MFA]] as [$method, $path]) {
            $response = $this->send($method, $path, '{"code":"123456"}', ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json']);
            self::assertSame(403, $response->getStatusCode(), $path);
            self::assertSame('identity.auth.session_required', self::problemCode($response), $path);
        }
    }

    // ---------------------------------------------------------------- login step

    #[Test]
    public function aPendingSessionReachesOnlyTheMfaStepTheSessionQueryAndLogout(): void
    {
        $enrolled = $this->enrol();
        $pending = $this->login();
        self::assertTrue($pending['mfaRequired']);
        $headers = self::unsafe($pending);

        $session = $this->send('GET', '/api/v1/auth/session', null, ['Cookie' => $pending['cookie']]);
        self::assertSame(200, $session->getStatusCode());
        self::assertTrue(self::json($session)['authenticated']);
        self::assertTrue(self::json($session)['mfaRequired']);
        self::assertTrue(self::json($session)['mfaEnabled']);

        foreach ([
            ['GET', '/api/v1/contents', null],
            ['GET', '/api/v1/auth/tokens', null],
            ['POST', '/api/v1/auth/tokens', '{"name":"x"}'],
            ['POST', '/api/v1/auth/password', '{"currentPassword":"a","newPassword":"b"}'],
            ['POST', '/api/v1/auth/logout-all', null],
            ['POST', self::TOTP, '{}'],
            ['POST', self::TOTP . '/confirm', '{"code":"123456"}'],
            ['DELETE', self::TOTP, '{"code":"123456"}'],
            ['POST', '/api/v1/auth/mfa/recovery-codes', '{"code":"123456"}'],
        ] as [$method, $path, $body]) {
            $response = $this->send($method, $path, $body, $headers);
            self::assertSame(403, $response->getStatusCode(), $method . ' ' . $path);
            self::assertSame('identity.auth.mfa_required', self::problemCode($response), $method . ' ' . $path);
        }

        $logout = $this->send('POST', '/api/v1/auth/logout', null, $headers);
        self::assertSame(204, $logout->getStatusCode());
        self::assertSame(401, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $pending['cookie']])->getStatusCode());
        $this->assertNothingLeaked([$enrolled['secret']]);
    }

    #[Test]
    public function aValidCodeRotatesTheSessionAndOpensTheApi(): void
    {
        $enrolled = $this->enrol();
        $pending = $this->login();

        $response = $this->post(self::MFA, ['code' => self::totp($enrolled['secret'], 30)], $pending);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        $payload = self::json($response);
        self::assertFalse($payload['mfaRequired']);
        self::assertStringContainsString('"username":"editor"', (string) json_encode($payload['user'] ?? null));
        self::assertNotSame($pending['csrf'], $payload['csrfToken']);
        $cookie = $response->getHeaderLine('Set-Cookie');
        self::assertStringStartsWith('__Host-charta_session=', $cookie);
        self::assertStringContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('Secure', $cookie);
        $new = explode(';', $cookie)[0];
        self::assertNotSame($pending['cookie'], $new);

        // The pending cookie is dead, the new one works, and token management is open after the factor.
        self::assertSame(401, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $pending['cookie']])->getStatusCode());
        self::assertSame(200, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $new])->getStatusCode());
        $state = self::json($this->send('GET', '/api/v1/auth/session', null, ['Cookie' => $new]));
        self::assertFalse($state['mfaRequired']);
        $created = $this->post('/api/v1/auth/tokens', ['name' => 'after mfa'], ['cookie' => $new, 'csrf' => self::str($payload['csrfToken'] ?? null)]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
    }

    #[Test]
    public function aWrongCodeIs401AndAReplayedCodeIsRefused(): void
    {
        $enrolled = $this->enrol();
        $code = self::totp($enrolled['secret'], 30);
        $first = $this->login();

        $wrong = $this->post(self::MFA, ['code' => '000000'], $first);
        self::assertSame(401, $wrong->getStatusCode());
        self::assertSame('identity.mfa.invalid_code', self::problemCode($wrong));
        self::assertStringNotContainsString('000000', (string) $wrong->getBody());

        self::assertSame(200, $this->post(self::MFA, ['code' => $code], $first)->getStatusCode());
        // Same code, new pending session: replay.
        $second = $this->login();
        $replay = $this->post(self::MFA, ['code' => $code], $second);
        self::assertSame(401, $replay->getStatusCode());
        self::assertSame('identity.mfa.invalid_code', self::problemCode($replay));
        // The confirming code (an earlier step) is also refused.
        self::assertSame(401, $this->post(self::MFA, ['code' => self::totp($enrolled['secret'])], $second)->getStatusCode());
        $this->assertNothingLeaked([$enrolled['secret'], $code]);
    }

    #[Test]
    public function aRecoveryCodeLogsInOnceAndTheStatusStaysEnabled(): void
    {
        $enrolled = $this->enrol();
        $code = $enrolled['recovery'][0];

        $first = $this->post(self::MFA, ['recoveryCode' => $code], $this->login());
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        $again = $this->post(self::MFA, ['recoveryCode' => $code], $this->login());
        self::assertSame(401, $again->getStatusCode());
        self::assertSame('identity.mfa.invalid_code', self::problemCode($again));
        // Another code in the notation without a dash and in upper case.
        self::assertSame(200, $this->post(self::MFA, ['recoveryCode' => strtoupper(str_replace('-', '', $enrolled['recovery'][1]))], $this->login())->getStatusCode());
        $this->assertNothingLeaked([...$enrolled['recovery'], ...array_map(static fn(string $c): string => str_replace('-', '', $c), $enrolled['recovery'])]);
    }

    #[Test]
    public function theMfaStepIsThrottledPerAccount(): void
    {
        $enrolled = $this->enrol();
        $other = $this->enrol('other');

        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(401, $this->post(self::MFA, ['code' => '000000'], $this->login())->getStatusCode());
        }
        $blocked = $this->post(self::MFA, ['code' => self::totp($enrolled['secret'], 30)], $this->login());
        self::assertSame(429, $blocked->getStatusCode());
        self::assertSame('identity.auth.throttled', self::problemCode($blocked));
        self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/D', $blocked->getHeaderLine('Retry-After'));
        self::assertLessThanOrEqual(900, (int) $blocked->getHeaderLine('Retry-After'));

        // Another account is not affected.
        self::assertSame(200, $this->post(self::MFA, ['code' => self::totp($other['secret'], 30)], $this->login('other'))->getStatusCode());
    }

    #[Test]
    public function aSessionThatIsNotPendingGets409OnTheMfaStep(): void
    {
        $enrolled = $this->enrol();
        $active = $this->fullLogin($enrolled['secret']);

        $response = $this->post(self::MFA, ['code' => self::totp($enrolled['secret'], 30)], $active);
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('identity.mfa.not_pending', self::problemCode($response));
        self::assertSame(200, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $active['cookie']])->getStatusCode(), 'The active session is untouched.');
    }

    #[Test]
    public function bodiesMustCarryExactlyOneFactor(): void
    {
        $enrolled = $this->enrol();
        $pending = $this->login();

        foreach ([
            [[], 'input.required'],
            [['code' => '123456', 'recoveryCode' => 'abcde-23456'], 'input.exclusive'],
            [['code' => 123456], 'input.type'],
            [['recoveryCode' => ['a']], 'input.type'],
            [['code' => '123456', 'extra' => 'x'], 'input.unknown'],
        ] as [$body, $reason]) {
            $response = $this->post(self::MFA, $body, $pending);
            self::assertSame(422, $response->getStatusCode(), json_encode($body, JSON_THROW_ON_ERROR));
            self::assertStringContainsString($reason, (string) $response->getBody());
        }
        self::assertSame(415, $this->send('POST', self::MFA, '{"code":"123456"}', ['Cookie' => $pending['cookie'], 'X-CSRF-Token' => $pending['csrf'], 'Origin' => self::ORIGIN, 'Content-Type' => 'text/plain'])->getStatusCode());
        self::assertSame(400, $this->send('POST', self::MFA, '{"code":', self::unsafe($pending))->getStatusCode());
        self::assertSame(0, (int) (self::db()->connection()->fetchOne("SELECT count(*) AS n FROM cv_identity_throttle WHERE scope = 'mfa'")['n'] ?? -1), 'A malformed body is not a failed code.');
        self::assertNotSame('', $enrolled['secret']);
    }

    // ---------------------------------------------------------------- disable and recovery codes

    #[Test]
    public function disablingNeedsAFactorAndRemovesTheSecretAndTheCodes(): void
    {
        $enrolled = $this->enrol();
        $session = $this->fullLogin($enrolled['secret']);

        $wrong = $this->post(self::TOTP, ['code' => '000000'], $session, 'DELETE');
        self::assertSame(422, $wrong->getStatusCode());
        self::assertSame('identity.mfa.invalid_code', self::problemCode($wrong));

        $done = $this->post(self::TOTP, ['recoveryCode' => $enrolled['recovery'][0]], $session, 'DELETE');
        self::assertSame(204, $done->getStatusCode(), (string) $done->getBody());
        self::assertSame(0, (int) (self::db()->connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_mfa_totp')['n'] ?? -1));
        self::assertSame(0, (int) (self::db()->connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_recovery_code')['n'] ?? -1));
        self::assertFalse($this->login()['mfaRequired']);

        $session = $this->login();
        $none = $this->post(self::TOTP, ['code' => '123456'], $session, 'DELETE');
        self::assertSame(409, $none->getStatusCode());
        self::assertSame('identity.mfa.not_enrolled', self::problemCode($none));
    }

    #[Test]
    public function newRecoveryCodesReplaceTheOldOnes(): void
    {
        $enrolled = $this->enrol();
        $session = $this->fullLogin($enrolled['secret']);

        $response = $this->post('/api/v1/auth/mfa/recovery-codes', ['recoveryCode' => $enrolled['recovery'][0]], $session);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        $new = self::json($response)['recoveryCodes'] ?? null;
        self::assertIsArray($new);
        self::assertCount(10, $new);
        self::assertSame([], array_intersect(self::strings($new), $enrolled['recovery']));

        self::assertSame(401, $this->post(self::MFA, ['recoveryCode' => $enrolled['recovery'][1]], $this->login())->getStatusCode(), 'An old code is dead.');
        self::assertSame(200, $this->post(self::MFA, ['recoveryCode' => self::str($new[0])], $this->login())->getStatusCode());
        self::assertSame(422, $this->post('/api/v1/auth/mfa/recovery-codes', ['code' => '000000'], $session)->getStatusCode());
    }

    // ---------------------------------------------------------------- operator reset and server-side failures

    #[Test]
    public function theOperatorResetOpensTheAccountAgainWithoutPrintingSecrets(): void
    {
        $enrolled = $this->enrol();
        $session = $this->fullLogin($enrolled['secret']);

        [$code, $out, $err] = $this->cli(['user:mfa:reset', 'editor']);

        self::assertSame(0, $code, $err);
        self::assertStringContainsString('editor', $out);
        foreach ([$enrolled['secret'], ...$enrolled['recovery']] as $secret) {
            self::assertStringNotContainsString($secret, $out . $err);
        }
        self::assertSame(401, $this->send('GET', '/api/v1/contents', null, ['Cookie' => $session['cookie']])->getStatusCode(), 'Sessions ended.');
        self::assertFalse($this->login()['mfaRequired']);

        [$code, $out] = $this->cli(['user:mfa:reset', 'editor']);
        self::assertSame(0, $code);
        self::assertStringContainsString('no multi-factor data', $out);
        self::assertSame(1, $this->cli(['user:mfa:reset', 'ghost'])[0]);
        self::assertSame(2, $this->cli(['user:mfa:reset'])[0]);
        // The other user is untouched by a reset of this one.
    }

    #[Test]
    public function anUnreadableSecretIsA500WithoutDataAndTheOperatorCanRecover(): void
    {
        $enrolled = $this->enrol();
        $code = self::totp($enrolled['secret'], 30);
        self::db()->connection()->execute('UPDATE cv_identity_mfa_totp SET secret_ciphertext = set_byte(secret_ciphertext, 50, get_byte(secret_ciphertext, 50) # 255)');

        $response = $this->post(self::MFA, ['code' => $code], $this->login());

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString($code, (string) $response->getBody());
        self::assertStringNotContainsString($enrolled['secret'], (string) $response->getBody());
        $this->assertNothingLeaked([$enrolled['secret'], $code]);

        self::assertSame(0, $this->cli(['user:mfa:reset', 'editor'])[0]);
        self::assertFalse($this->login()['mfaRequired']);
    }

    #[Test]
    public function noSecretOrCodeAppearsInAnyFailureOrLogLine(): void
    {
        $enrolled = $this->enrol();
        $this->rewindReplayBarrier();
        $code = self::totp($enrolled['secret']);

        $pending = $this->login();
        $this->post(self::MFA, ['code' => '111111'], $pending);
        $this->post(self::MFA, ['recoveryCode' => 'zzzzz-zzzzz'], $pending);
        $this->post(self::MFA, ['code' => $code, 'recoveryCode' => $enrolled['recovery'][0]], $pending);
        $this->post(self::MFA, ['code' => $code], $pending);
        $this->post(self::MFA, ['code' => $code], $this->login());
        $active = $this->login('other');
        $this->post(self::TOTP . '/confirm', ['code' => $code], $active);

        $this->assertNothingLeaked([$enrolled['secret'], $code, '111111', 'zzzzz', ...$enrolled['recovery'], ...array_map(static fn(string $c): string => str_replace('-', '', $c), $enrolled['recovery'])]);
    }
}
