<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Core\Application;
use ChartaVacua\Tests\Fixtures\Authz\AuthorizationMatrix;
use ChartaVacua\Tests\Fixtures\Content\ContentDatabase;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use ChartaVacua\Tests\Fixtures\OpenApi\RouteSurface;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__ . '/../content/ContentDatabase.php';
require_once __DIR__ . '/../core/Support.php';
require_once __DIR__ . '/../kernel/Support.php';
require_once __DIR__ . '/../openapi/RouteSurface.php';
require_once __DIR__ . '/../authz/AuthorizationMatrix.php';
require_once __DIR__ . '/IdentityKit.php';

/**
 * Runs the authorization matrix against the real application (ADR-026 section 3):
 *  - `public` entries answer an anonymous caller with anything but 401;
 *  - `authenticated` entries answer an anonymous caller with 401;
 *  - `permission` entries: a user with the allowed role is not refused (not 401, not 403); a user with the denied role gets 403 or 404.
 * Concrete classes name the engine.
 */
abstract class IdentityAuthorizationMatrixCases extends TestCase
{
    private const string ORIGIN = 'https://cms.example.com';
    private const string PASSWORD = 'correct horse battery staple';
    private const string UUID = '018f0000-0000-7000-8000-000000000001';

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
        $db = self::$db ?? throw new \LogicException('No database.');
        $db->clear();
        $this->project = new ProjectRoot();
        $this->project->config('{"i18n": {"supported_locales": ["en", "it"]}, "content": {"locales": ["en", "it"], "default_locale": "en"}, "http": {"allowed_origins": ["' . self::ORIGIN . '"]}, "identity": {"mfa": {"required_roles": []}}}');
        $this->app = new Application($this->project->dir, [
            ...$db->env(),
            'CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST' => '64',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__TIME_COST' => '1',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS' => '1',
        ], static function (string $line): void {});
        IdentityKit::useCases($db->connection(), new FixedClock());
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    /**
     * @return array<string, array{method: string, path: string}>
     */
    private static function routes(): array
    {
        $project = new ProjectRoot();
        try {
            return AuthorizationMatrix::routesByOperation(RouteSurface::routes(dirname(__DIR__, 3) . '/packages', $project->stateDir()));
        } finally {
            $project->remove();
        }
    }

    private static function concretePath(string $template): string
    {
        return str_replace(['{id}', '{tokenId}', '{number}'], [self::UUID, self::UUID, '1'], $template);
    }

    /**
     * @param array<string, string> $headers
     */
    private function send(string $method, string $path, array $headers = []): ResponseInterface
    {
        return $this->app->handleHttp(new ServerRequest($method, $path, $headers + ['Content-Type' => 'application/json'], in_array($method, ['POST', 'PUT', 'PATCH'], true) ? '{}' : null));
    }

    /**
     * @return array<string, string> headers of an authenticated user with the given role
     */
    private function headersFor(string $role): array
    {
        $db = self::$db ?? throw new \LogicException('No database.');
        $name = 'user_' . $role;
        if ($db->connection()->fetchOne('SELECT 1 AS present FROM cv_identity_user WHERE username = :name', ['name' => $name]) === null) {
            IdentityKit::useCases($db->connection(), new FixedClock())->createUser->execute($name, null, ucfirst($name), self::PASSWORD);
            if ($role !== 'none') {
                $db->connection()->execute(
                    'INSERT INTO cv_identity_user_role (user_id, role_key) SELECT id, :role FROM cv_identity_user WHERE username = :name',
                    ['role' => $role, 'name' => $name],
                );
            }
        }
        $response = $this->app->handleHttp(new ServerRequest('POST', '/api/v1/auth/login', ['Content-Type' => 'application/json'], json_encode(['username' => $name, 'password' => self::PASSWORD], JSON_THROW_ON_ERROR)));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $csrf = is_array($payload) && is_string($payload['csrfToken'] ?? null) ? $payload['csrfToken'] : '';

        return ['Cookie' => explode(';', $response->getHeaderLine('Set-Cookie'))[0], 'X-CSRF-Token' => $csrf, 'Origin' => self::ORIGIN];
    }

    #[Test]
    public function publicOperationsDoNotAskForAuthentication(): void
    {
        $routes = self::routes();
        foreach (AuthorizationMatrix::load()['operations'] as $operationId => $entry) {
            if ($entry !== 'public') {
                continue;
            }
            $response = $this->send($routes[$operationId]['method'], self::concretePath($routes[$operationId]['path']));
            self::assertNotSame(401, $response->getStatusCode(), $operationId);
        }
    }

    #[Test]
    public function authenticatedOperationsRefuseAnAnonymousCaller(): void
    {
        $routes = self::routes();
        foreach (AuthorizationMatrix::load()['operations'] as $operationId => $entry) {
            if ($entry !== 'authenticated') {
                continue;
            }
            $response = $this->send($routes[$operationId]['method'], self::concretePath($routes[$operationId]['path']));
            self::assertSame(401, $response->getStatusCode(), $operationId);
        }
    }

    #[Test]
    public function noOperationIsPending(): void
    {
        self::assertSame([], AuthorizationMatrix::load()['pending']);
    }

    #[Test]
    public function permissionOperationsAllowTheAllowedRoleAndRefuseTheDeniedRole(): void
    {
        $routes = self::routes();
        $checked = 0;
        foreach (AuthorizationMatrix::load()['operations'] as $operationId => $entry) {
            if (is_string($entry)) {
                continue;
            }
            $method = $routes[$operationId]['method'];
            $path = self::concretePath($routes[$operationId]['path']);

            $allowed = $this->send($method, $path, $this->headersFor($entry['allowedRole']));
            self::assertNotContains($allowed->getStatusCode(), [401, 403], $operationId . ' as ' . $entry['allowedRole']);

            $denied = $this->send($method, $path, $this->headersFor($entry['deniedRole']));
            self::assertContains($denied->getStatusCode(), [$entry['deniedStatus'] ?? 403, 404], $operationId . ' as ' . $entry['deniedRole']);
            ++$checked;
        }
        self::assertSame(count(array_filter(AuthorizationMatrix::load()['operations'], is_array(...))), $checked);
    }
}
