<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Core\Application;
use ChartaVacua\Identity\Application\RoleService;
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
 * Role commands and the enforcement of `identity.mfa.required_roles` through `Application` (ADR-025 section 6, ADR-026).
 * The application uses the system clock, so TOTP codes are computed for the real time. Concrete classes name the engine.
 */
abstract class IdentityRoleHttpCases extends TestCase
{
    private const string ORIGIN = 'https://cms.example.com';
    private const string PASSWORD = 'correct horse battery staple';
    private const string TOTP = '/api/v1/auth/mfa/totp';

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
        $this->boot('["admin"]');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    private static function db(): ContentDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    private function boot(string $requiredRoles): void
    {
        $db = self::db();
        $db->clear();
        $db->connection()->execute("DELETE FROM cv_identity_role_permission WHERE permission NOT IN (SELECT permission FROM cv_identity_role_permission WHERE role_key = 'admin')");
        $this->project = new ProjectRoot();
        $this->project->config('{"i18n": {"supported_locales": ["en", "it"]}, "content": {"locales": ["en", "it"], "default_locale": "en"}, "http": {"allowed_origins": ["' . self::ORIGIN . '"]}, "identity": {"mfa": {"required_roles": ' . $requiredRoles . '}}}');
        $this->app = new Application($this->project->dir, $this->env(), static function (string $line): void {});
        $useCases = IdentityKit::useCases($db->connection(), new FixedClock());
        foreach (['boss', 'writer', 'plain'] as $name) {
            $useCases->createUser->execute($name, null, ucfirst($name), self::PASSWORD);
        }
    }

    /**
     * @return array<string, string>
     */
    private function env(): array
    {
        return [
            ...self::db()->env(),
            'CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST' => '64',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__TIME_COST' => '1',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS' => '1',
        ];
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

    private function grant(string $user, string $role): void
    {
        [$code, , $err] = $this->cli(['user:role:grant', $user, $role]);
        self::assertSame(0, $code, $err);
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
    private function login(string $user): array
    {
        $response = $this->send('POST', '/api/v1/auth/login', json_encode(['username' => $user, 'password' => self::PASSWORD], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $payload = self::json($response);
        $csrf = $payload['csrfToken'] ?? '';

        return ['cookie' => explode(';', $response->getHeaderLine('Set-Cookie'))[0], 'csrf' => is_string($csrf) ? $csrf : ''];
    }

    /**
     * @param array{cookie: string, csrf: string} $session
     * @param array<string, mixed> $body
     */
    private function post(string $path, array $body, array $session): ResponseInterface
    {
        return $this->send('POST', $path, json_encode($body, JSON_THROW_ON_ERROR), ['Cookie' => $session['cookie'], 'X-CSRF-Token' => $session['csrf'], 'Origin' => self::ORIGIN, 'Content-Type' => 'application/json']);
    }

    /**
     * @param array{cookie: string, csrf: string} $session
     */
    private function get(string $path, array $session): ResponseInterface
    {
        return $this->send('GET', $path, null, ['Cookie' => $session['cookie']]);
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

    // ------------------------------------------------- MFA required roles

    #[Test]
    public function aRequiredRoleWithoutTotpReachesOnlyEnrolmentSessionLogoutAndPassword(): void
    {
        $this->grant('boss', 'admin');
        $session = $this->login('boss');

        foreach ([['/api/v1/contents'], ['/api/v1/content-types'], ['/api/v1/auth/tokens']] as [$path]) {
            $response = $this->get($path, $session);
            self::assertSame(403, $response->getStatusCode(), $path);
            self::assertSame('identity.mfa.enrolment_required', self::code($response), $path);
        }
        self::assertSame('identity.mfa.enrolment_required', self::code($this->post('/api/v1/auth/tokens', ['name' => 'x'], $session)));
        self::assertSame('identity.mfa.enrolment_required', self::code($this->post('/api/v1/auth/logout-all', [], $session)));

        $info = $this->get('/api/v1/auth/session', $session);
        self::assertSame(200, $info->getStatusCode());
        self::assertTrue(self::json($info)['mfaEnrolmentRequired'] ?? null);

        // A wrong current password is a 422, not the enrolment barrier: the operation is allowed.
        self::assertSame(422, $this->post('/api/v1/auth/password', ['currentPassword' => 'wrong wrong wrong', 'newPassword' => 'another long synthetic phrase 42'], $session)->getStatusCode());
        self::assertSame(204, $this->post('/api/v1/auth/logout', [], $session)->getStatusCode());
    }

    #[Test]
    public function enrolmentEndsTheBarrier(): void
    {
        $this->grant('boss', 'admin');
        $session = $this->login('boss');
        $begin = $this->post(self::TOTP, [], $session);
        self::assertSame(200, $begin->getStatusCode(), (string) $begin->getBody());
        $secret = self::json($begin)['secret'] ?? '';
        self::assertIsString($secret);
        self::assertSame('identity.mfa.enrolment_required', self::code($this->get('/api/v1/contents', $session)), 'A pending enrolment does not lift the barrier.');

        $confirm = $this->post(self::TOTP . '/confirm', ['code' => TOTP::createFromSecret($secret === '' ? 'A' : $secret, new InternalClock())->now()], $session);
        self::assertSame(200, $confirm->getStatusCode(), (string) $confirm->getBody());

        $after = $this->get('/api/v1/contents', $session);
        self::assertNotSame('identity.mfa.enrolment_required', self::code($after));
        self::assertSame(200, $after->getStatusCode());
        self::assertFalse(self::json($this->get('/api/v1/auth/session', $session))['mfaEnrolmentRequired'] ?? null);
    }

    #[Test]
    public function aUserWithoutARequiredRoleIsNotBlocked(): void
    {
        $this->grant('writer', 'editor');

        foreach (['writer', 'plain'] as $name) {
            $session = $this->login($name);
            self::assertSame(200, $this->get('/api/v1/contents', $session)->getStatusCode(), $name);
            self::assertFalse(self::json($this->get('/api/v1/auth/session', $session))['mfaEnrolmentRequired'] ?? null, $name);
        }
    }

    #[Test]
    public function theRequiredRolesSettingDecidesWhoIsBlocked(): void
    {
        $this->project->remove();
        $this->boot('["editor"]');
        $this->grant('writer', 'editor');
        $this->grant('boss', 'admin');

        self::assertSame('identity.mfa.enrolment_required', self::code($this->get('/api/v1/contents', $this->login('writer'))));
        self::assertSame(200, $this->get('/api/v1/contents', $this->login('boss'))->getStatusCode(), 'Admin is no longer a required role.');
    }

    #[Test]
    public function aRoleGrantedWhileLoggedInTakesEffectOnTheNextRequest(): void
    {
        $session = $this->login('boss');
        self::assertSame(200, $this->get('/api/v1/contents', $session)->getStatusCode());

        $this->grant('boss', 'admin');

        self::assertSame('identity.mfa.enrolment_required', self::code($this->get('/api/v1/contents', $session)));
    }

    // --------------------------------------------------------------- CLI

    #[Test]
    public function grantAndRevokePrintAMessageAndAreIdempotent(): void
    {
        [$code, $out] = $this->cli(['user:role:grant', 'writer', 'editor']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Gave role editor to user writer.', $out);

        [, $out] = $this->cli(['user:role:grant', 'writer', 'editor']);
        self::assertStringContainsString('already has role editor', $out);

        [$code, $out] = $this->cli(['user:role:revoke', 'writer', 'editor']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Took role editor from user writer.', $out);
        [, $out] = $this->cli(['user:role:revoke', 'writer', 'editor']);
        self::assertStringContainsString('does not have role editor', $out);
    }

    #[Test]
    public function unknownUsersAndRolesFailWithStableCodes(): void
    {
        [$code, , $err] = $this->cli(['user:role:grant', 'ghost', 'editor']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.user.not_found', $err);

        [$code, , $err] = $this->cli(['user:role:grant', 'writer', 'ghost']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.role.not_found', $err);

        [$code, , $err] = $this->cli(['role:permission:add', 'ghost', 'identity.user.read']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.role.not_found', $err);
    }

    #[Test]
    public function roleListShowsRolesPermissionsAndMarksInactiveOnes(): void
    {
        self::db()->connection()->execute("INSERT INTO cv_identity_role_permission (role_key, permission) VALUES ('reader', 'billing.invoice.read')");

        try {
            [$code, $out, $err] = $this->cli(['role:list']);
        } finally {
            self::db()->connection()->execute("DELETE FROM cv_identity_role_permission WHERE permission = 'billing.invoice.read'");
        }

        self::assertSame(0, $code, $err);
        $lines = explode("\n", trim($out));
        self::assertSame("Role\tBuilt-in\tPermission\tStatus", $lines[0]);
        self::assertContains("admin\tyes\tidentity.role.manage\tactive", $lines);
        self::assertContains("reader\tyes\tbilling.invoice.read\tinactive", $lines);
    }

    #[Test]
    public function permissionAddNeedsAnActivePermissionAndRemoveUndoesIt(): void
    {
        [$code, , $err] = $this->cli(['role:permission:add', 'reader', 'billing.invoice.read']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.role.invalid_permission', $err);

        [$code, $out, $err] = $this->cli(['role:permission:add', 'reader', 'identity.user.read']);
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('Added permission identity.user.read to role reader.', $out);
        [, $list] = $this->cli(['role:list']);
        self::assertStringContainsString("reader\tyes\tidentity.user.read\tactive", $list);

        [$code, $out] = $this->cli(['role:permission:remove', 'reader', 'identity.user.read']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Removed permission identity.user.read from role reader.', $out);
        [, $list] = $this->cli(['role:permission:remove', 'reader', 'identity.user.read']);
        self::assertStringContainsString('does not list permission', $list);
    }

    #[Test]
    public function theApplicationDeclaresTheFiveIdentityPermissionsAsActive(): void
    {
        [, $out] = $this->cli(['role:list']);

        foreach (['identity.user.read', 'identity.user.manage', 'identity.role.manage', 'identity.token.manage', 'identity.audit.read'] as $permission) {
            self::assertStringContainsString("admin\tyes\t" . $permission . "\tactive", $out);
        }
        self::assertContains(RoleService::PERMISSION, ['identity.role.manage']);
    }
}
