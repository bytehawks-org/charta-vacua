<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Cli\Application as CliApplication;
use ChartaVacua\Cli\Output;
use ChartaVacua\Core\ArrayCatalogSource;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Http\OriginPolicy;
use ChartaVacua\Http\RequestContext;
use ChartaVacua\I18n\CatalogRepository;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\MessageFormatTranslator;
use ChartaVacua\Identity\Application\IdentityUseCases;
use ChartaVacua\Identity\Application\PruneExpired;
use ChartaVacua\Identity\Application\StoredCredentialRevoker;
use ChartaVacua\Identity\Application\SessionService;
use ChartaVacua\Identity\Application\ThrottleService;
use ChartaVacua\Identity\Auth\AuthenticationMiddleware;
use ChartaVacua\Identity\Auth\SessionAuthenticator;
use ChartaVacua\Identity\Domain\Secret\SecretKey;
use ChartaVacua\Identity\Domain\Throttle\ThrottleScope;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\IdentityModule;
use ChartaVacua\Identity\Infrastructure\Persistence\PgRepositoryFactory;
use ChartaVacua\Identity\Presentation\Cli\PruneCommand;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use ChartaVacua\Tests\TestSecretKey;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require_once __DIR__ . '/IdentityDatabase.php';
require_once __DIR__ . '/IdentityKit.php';
require_once __DIR__ . '/../kernel/Support.php';
require_once __DIR__ . '/../../TestSecretKey.php';

/**
 * Sessions, throttling, pruning and the 0002 constraints on a real engine with a controllable clock
 * (ADR-025 sections 3 and 4). Concrete classes name the engine.
 */
abstract class IdentitySessionCases extends TestCase
{
    private const string PASSWORD = 'correct horse battery staple';
    private const int IDLE_MINUTES = 30;
    private const int ABSOLUTE_HOURS = 12;

    private static ?IdentityDatabase $db = null;

    private FixedClock $clock;
    private SessionService $sessions;
    private ThrottleService $throttle;
    private UserId $userId;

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
        $transactions = new TransactionManager(self::connection());
        $this->sessions = new SessionService($transactions, new PgRepositoryFactory(), $this->clock, self::IDLE_MINUTES, self::ABSOLUTE_HOURS);
        $this->throttle = new ThrottleService($transactions, new PgRepositoryFactory(), $this->clock, SecretKey::fromBase64(TestSecretKey::BASE64));
        $this->userId = $this->createUser('editor')->id;
    }

    private static function db(): IdentityDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    private static function connection(): PdoConnection
    {
        return self::db()->connection();
    }

    private function useCases(): IdentityUseCases
    {
        return IdentityKit::useCases(self::connection(), $this->clock, new StoredCredentialRevoker(new PgRepositoryFactory(), $this->clock));
    }

    private function createUser(string $name): \ChartaVacua\Identity\Domain\User\User
    {
        return $this->useCases()->createUser->execute($name, null, ucfirst($name), self::PASSWORD);
    }

    private static function rows(string $table, string $where = 'TRUE'): int
    {
        $row = self::connection()->fetchOne("SELECT count(*) AS n FROM {$table} WHERE {$where}");

        return (int) (is_scalar($row['n'] ?? null) ? $row['n'] : -1);
    }

    private static function epoch(string $column): int
    {
        $row = self::connection()->fetchOne("SELECT CAST(extract(epoch FROM {$column}) AS bigint) AS e FROM cv_identity_session");

        return (int) (is_scalar($row['e'] ?? null) ? $row['e'] : -1);
    }

    /** Runs a request through the real authenticator and middleware; returns the problem code or 'ok'. */
    private function codeFor(string $token, string $method = 'GET', string $path = '/api/v1/contents'): string
    {
        $middleware = new AuthenticationMiddleware(
            new SessionAuthenticator($this->sessions, new TransactionManager(self::connection()), new PgRepositoryFactory()),
            new OriginPolicy(['https://cms.example.com']),
        );
        $request = (new ServerRequest($method, 'https://cms.example.com' . $path, ['Cookie' => '__Host-charta_session=' . $token]))
            ->withAttribute(RequestContext::class, new RequestContext('corr1234', LocaleTag::fromString('en')));
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Psr17Factory())->createResponse(200);
            }
        };
        try {
            $middleware->process($request, $handler);
        } catch (HttpProblem $e) {
            return (string) $e->errorCode()->value;
        }

        return 'ok';
    }

    #[Test]
    public function aSessionIsValidInsideTheIdleWindowAndExpiredOutsideIt(): void
    {
        $inside = $this->sessions->start($this->userId);
        $this->clock->advance(29 * 60);
        self::assertSame('ok', $this->codeFor($inside->token()));
        self::assertSame(1, self::rows('cv_identity_session'));

        self::db()->clear();
        $this->userId = $this->createUser('editor')->id;
        $outside = $this->sessions->start($this->userId);
        $this->clock->advance(31 * 60);
        self::assertSame('identity.session.expired', $this->codeFor($outside->token()));
        self::assertSame(0, self::rows('cv_identity_session'), 'The expired row is deleted.');
        // A later request with the same cookie is unknown, not expired: the caller sees plain 401.
        self::assertSame('identity.auth.required', $this->codeFor($outside->token()));
    }

    #[Test]
    public function theAbsoluteLifetimeEndsASessionThatStaysActive(): void
    {
        $issued = $this->sessions->start($this->userId);
        // Activity every 25 minutes keeps the idle window open for 11 hours 40 minutes.
        for ($i = 0; $i < 28; ++$i) {
            $this->clock->advance(25 * 60);
            self::assertSame('ok', $this->codeFor($issued->token()), 'Step ' . $i);
        }
        // 11 h 40 min elapsed: 20 minutes before the limit. The idle window is capped at the absolute limit.
        self::assertSame(self::epoch('absolute_expires_at'), self::epoch('idle_expires_at'));
        $this->clock->advance(21 * 60);

        self::assertSame('identity.session.expired', $this->codeFor($issued->token()));
        self::assertSame(0, self::rows('cv_identity_session'));
    }

    #[Test]
    public function theIdleWindowExtendsOnlyAfterSixtySeconds(): void
    {
        $issued = $this->sessions->start($this->userId);
        $start = self::epoch('last_seen_at');
        $idle = self::epoch('idle_expires_at');
        self::assertSame($start + self::IDLE_MINUTES * 60, $idle);

        $this->clock->advance(59);
        self::assertSame('ok', $this->codeFor($issued->token()));
        self::assertSame($start, self::epoch('last_seen_at'), 'No write inside 60 seconds.');
        self::assertSame($idle, self::epoch('idle_expires_at'));

        $this->clock->advance(1);
        self::assertSame('ok', $this->codeFor($issued->token()));
        self::assertSame($start + 60, self::epoch('last_seen_at'));
        self::assertSame($start + 60 + self::IDLE_MINUTES * 60, self::epoch('idle_expires_at'));
    }

    #[Test]
    public function aMalformedTokenIsUnknown(): void
    {
        self::assertSame('identity.auth.required', $this->codeFor('short'));
        self::assertSame('identity.auth.required', $this->codeFor(str_repeat('A', 43)));
    }

    #[Test]
    public function rotationDeletesTheOldSessionAndEndAllAndEndOthersWork(): void
    {
        $first = $this->sessions->start($this->userId);
        $second = $this->sessions->start($this->userId, replaces: $first->session->id);
        self::assertSame('identity.auth.required', $this->codeFor($first->token()));
        self::assertSame('ok', $this->codeFor($second->token()));

        $third = $this->sessions->start($this->userId);
        self::assertSame(1, $this->sessions->endOthers($this->userId, $third->session->id));
        self::assertSame(1, self::rows('cv_identity_session'));
        self::assertSame(1, $this->sessions->endAll($this->userId));
        self::assertSame(0, self::rows('cv_identity_session'));
    }

    #[Test]
    public function aFailureWindowBlocksAtTheLimitAndReportsTheRemainingSeconds(): void
    {
        for ($i = 0; $i < 4; ++$i) {
            $this->throttle->recordFailure(ThrottleScope::Account, 'alice');
        }
        self::assertSame(0, $this->throttle->retryAfter(ThrottleScope::Account, 'alice'), 'Four failures are below the limit of five.');

        $this->throttle->recordFailure(ThrottleScope::Account, 'alice');
        self::assertSame(900, $this->throttle->retryAfter(ThrottleScope::Account, 'alice'));

        $this->clock->advance(300);
        self::assertSame(600, $this->throttle->retryAfter(ThrottleScope::Account, 'alice'));
        // A blocked scope does not count further failures: the window does not slide.
        $this->throttle->recordFailure(ThrottleScope::Account, 'alice');
        self::assertSame(600, $this->throttle->retryAfter(ThrottleScope::Account, 'alice'));

        $this->clock->advance(599);
        self::assertSame(1, $this->throttle->retryAfter(ThrottleScope::Account, 'alice'));
        $this->clock->advance(1);
        self::assertSame(0, $this->throttle->retryAfter(ThrottleScope::Account, 'alice'), 'The window is over after 15 minutes.');

        $this->throttle->recordFailure(ThrottleScope::Account, 'alice');
        self::assertSame(1, self::rows('cv_identity_throttle', "failures = 1 AND scope = 'account'"), 'A new window starts at one failure.');
    }

    #[Test]
    public function scopesKeysAndLimitsAreIndependent(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->throttle->recordFailure(ThrottleScope::Account, 'alice');
        }
        self::assertGreaterThan(0, $this->throttle->retryAfter(ThrottleScope::Account, 'alice'));
        self::assertSame(0, $this->throttle->retryAfter(ThrottleScope::Account, 'bob'));
        self::assertSame(0, $this->throttle->retryAfter(ThrottleScope::Address, 'alice'));

        for ($i = 0; $i < 19; ++$i) {
            $this->throttle->recordFailure(ThrottleScope::Address, '203.0.113.7');
        }
        self::assertSame(0, $this->throttle->retryAfter(ThrottleScope::Address, '203.0.113.7'));
        $this->throttle->recordFailure(ThrottleScope::Address, '203.0.113.7');
        self::assertSame(900, $this->throttle->retryAfter(ThrottleScope::Address, '203.0.113.7'));

        $this->throttle->reset(ThrottleScope::Account, 'alice');
        self::assertSame(0, $this->throttle->retryAfter(ThrottleScope::Account, 'alice'));
    }

    #[Test]
    public function theAccountKeyIsNormalizedAndNeverStoredInClear(): void
    {
        $this->throttle->recordFailure(ThrottleScope::Account, ThrottleService::accountKey('  Ghost-User '));
        $this->throttle->recordFailure(ThrottleScope::Account, ThrottleService::accountKey('ghost-user'));

        self::assertSame(1, self::rows('cv_identity_throttle'));
        self::assertSame(1, self::rows('cv_identity_throttle', 'failures = 2 AND octet_length(key_hash) = 32'));
        self::assertSame(0, self::rows('cv_identity_throttle', "position(convert_to('ghost', 'UTF8') IN key_hash) > 0"));
    }

    #[Test]
    public function pruneRemovesOnlyExpiredRows(): void
    {
        $oldSession = $this->sessions->start($this->userId);
        $this->throttle->recordFailure(ThrottleScope::Account, 'old');
        $useCases = $this->useCases();
        $expiring = $useCases->issueResetToken->execute('editor');
        $used = $useCases->issueResetToken->execute('editor');
        self::connection()->execute('UPDATE cv_identity_password_reset SET used_at = now() WHERE token_hash = decode(:h, \'hex\')', ['h' => hash('sha256', $used->token)]);

        $this->clock->advance(2 * 3600);
        $liveSession = $this->sessions->start($this->userId);
        $this->throttle->recordFailure(ThrottleScope::Address, 'live');
        $live = $useCases->issueResetToken->execute('editor');
        self::assertNotSame('', $expiring->token . $live->token);

        $prune = new PruneExpired(new TransactionManager(self::connection()), new PgRepositoryFactory(), $this->clock);
        $result = $prune->execute();

        self::assertSame([1, 1, 2], [$result->sessions, $result->throttles, $result->resetTokens]);
        self::assertSame(1, self::rows('cv_identity_session'));
        self::assertSame(1, self::rows('cv_identity_throttle', "scope = 'address'"));
        self::assertSame(1, self::rows('cv_identity_password_reset'));
        self::assertSame('ok', $this->codeFor($liveSession->token()));
        self::assertNotSame('ok', $this->codeFor($oldSession->token()));
        self::assertSame([0, 0, 0], (static fn($r): array => [$r->sessions, $r->throttles, $r->resetTokens])($prune->execute()));
    }

    #[Test]
    public function theCommandPrintsTheCounts(): void
    {
        $this->sessions->start($this->userId);
        $this->clock->advance(13 * 3600);
        $prune = new PruneExpired(new TransactionManager(self::connection()), new PgRepositoryFactory(), $this->clock);
        $app = new CliApplication([new PruneCommand(static fn(): PruneExpired => $prune)]);
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $root = dirname(__DIR__, 3) . '/packages';
        $translator = new MessageFormatTranslator(
            new CatalogRepository(new ArrayCatalogSource(['charta/core' => $root . '/kernel/locales', IdentityModule::OWNER => $root . '/identity/locales'])),
            LocaleTag::fromString('en'),
        );

        $code = $app->run(['identity:prune'], new Output($out, $err, $translator, LocaleTag::fromString('en')));
        rewind($out);

        self::assertSame(0, $code);
        self::assertStringContainsString('Deleted 1 expired sessions, 0 throttle counters and 0 reset tokens.', (string) stream_get_contents($out));
        self::assertSame(0, self::rows('cv_identity_session'));
    }

    /**
     * Inserts a raw session row; returns the number of rows (the statement throws on a violated constraint).
     */
    private static function insertSession(string $userId, string $tokenHex, string $state = 'active', int $csrfBytes = 32): void
    {
        self::connection()->execute(
            "INSERT INTO cv_identity_session (id, token_hash, user_id, csrf_token, state, idle_expires_at, absolute_expires_at)
             VALUES (gen_random_uuid(), decode(:h, 'hex'), CAST(:u AS uuid), decode(:c, 'hex'), :s, now() + interval '30 minutes', now() + interval '12 hours')",
            ['h' => $tokenHex, 'u' => $userId, 'c' => str_repeat('ab', $csrfBytes), 's' => $state],
        );
    }

    #[Test]
    public function theSessionTableEnforcesItsConstraints(): void
    {
        $user = $this->userId->toString();
        self::insertSession($user, str_repeat('11', 32), 'mfa_pending');
        self::assertSame(1, self::rows('cv_identity_session'));

        $bad = [
            'unknown state' => static fn() => self::insertSession($user, str_repeat('22', 32), 'admin'),
            'duplicate token hash' => static fn() => self::insertSession($user, str_repeat('11', 32)),
            'short token hash' => static fn() => self::insertSession($user, str_repeat('33', 16)),
            'short csrf token' => static fn() => self::insertSession($user, str_repeat('44', 32), 'active', 16),
            'unknown user' => static fn() => self::insertSession('00000000-0000-4000-8000-000000000000', str_repeat('55', 32)),
        ];
        foreach ($bad as $label => $work) {
            try {
                $work();
                self::fail('Accepted: ' . $label);
            } catch (\Throwable $e) {
                self::assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e, $label);
            }
        }
        self::assertSame(1, self::rows('cv_identity_session'));
    }

    #[Test]
    public function theThrottleTableEnforcesItsConstraints(): void
    {
        foreach ([['sso', 32, 1], ['account', 16, 1], ['account', 32, 0]] as [$scope, $bytes, $failures]) {
            try {
                self::connection()->execute(
                    "INSERT INTO cv_identity_throttle (scope, key_hash, window_start, failures) VALUES (:s, decode(:h, 'hex'), now(), :f)",
                    ['s' => $scope, 'h' => str_repeat('ab', $bytes), 'f' => $failures],
                );
                self::fail('Accepted ' . $scope . '/' . $bytes . '/' . $failures);
            } catch (\Throwable $e) {
                self::assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
            }
        }
        self::assertSame(0, self::rows('cv_identity_throttle'));
    }

    #[Test]
    public function deletingAUserDeletesItsSessions(): void
    {
        $this->sessions->start($this->userId);
        $this->sessions->start($this->userId);
        $other = $this->createUser('other');
        $this->sessions->start($other->id);

        self::connection()->execute('DELETE FROM cv_identity_user WHERE id = CAST(:u AS uuid)', ['u' => $this->userId->toString()]);

        self::assertSame(1, self::rows('cv_identity_session'));
    }

    #[Test]
    public function disablingAUserEndsItsSessions(): void
    {
        $a = $this->sessions->start($this->userId);
        $this->sessions->start($this->userId);
        $other = $this->createUser('other');
        $this->sessions->start($other->id);

        $this->useCases()->disableUser->execute('editor');

        self::assertSame(1, self::rows('cv_identity_session'), 'Only the session of the other user is left.');
        self::assertSame('identity.auth.required', $this->codeFor($a->token()));
    }

    #[Test]
    public function aPasswordResetAndASetPasswordEndTheSessions(): void
    {
        $useCases = $this->useCases();
        $this->sessions->start($this->userId);
        $token = $useCases->issueResetToken->execute('editor');
        $useCases->redeemResetToken->execute($token->token, 'another long synthetic phrase 42');
        self::assertSame(0, self::rows('cv_identity_session'), 'Redeeming a reset token ends every session.');

        $this->sessions->start($this->userId);
        $useCases->setPassword->execute('editor', 'yet another long synthetic phrase 7');
        self::assertSame(0, self::rows('cv_identity_session'), 'The CLI password reset ends every session.');
    }
}
