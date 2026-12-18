<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Cli\Application as CliApplication;
use ChartaVacua\Cli\Output;
use ChartaVacua\Core\ArrayCatalogSource;
use ChartaVacua\I18n\CatalogRepository;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\MessageFormatTranslator;
use ChartaVacua\Identity\Application\IdentityUseCases;
use ChartaVacua\Identity\Application\ResetTokens;
use ChartaVacua\Identity\IdentityModule;
use ChartaVacua\Identity\Presentation\Cli\PasswordSource;
use ChartaVacua\Identity\Presentation\Cli\UserCreateCommand;
use ChartaVacua\Identity\Presentation\Cli\UserDisableCommand;
use ChartaVacua\Identity\Presentation\Cli\UserListCommand;
use ChartaVacua\Identity\Presentation\Cli\UserPasswordResetCommand;
use ChartaVacua\Identity\Presentation\Cli\UserShowCommand;
use ChartaVacua\Kernel\Clock\SystemClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/IdentityDatabase.php';
require_once __DIR__ . '/IdentityKit.php';

/**
 * A scripted password source: one line, or no input.
 */
final class ScriptedPasswords implements PasswordSource
{
    public int $reads = 0;

    public function __construct(private readonly ?string $line, private readonly bool $interactive = false) {}

    public function read(): ?string
    {
        ++$this->reads;

        return $this->line;
    }

    public function isInteractive(): bool
    {
        return $this->interactive;
    }
}

/**
 * The `user:*` emergency commands (ADR-025 section 2) on a real engine. Most tests run the command
 * objects in process with a scripted password source; two tests run `bin/charta` as a child process
 * to prove that the password comes from standard input and never from the command line.
 * Concrete classes name the engine.
 */
abstract class IdentityCliCases extends TestCase
{
    private const string PASSWORD = 'correct horse battery staple';

    private static ?IdentityDatabase $db = null;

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
    }

    private static function db(): IdentityDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    private static function useCases(): IdentityUseCases
    {
        return IdentityKit::useCases(self::db()->connection(), new SystemClock());
    }

    /**
     * Runs a command line in process.
     *
     * @param list<string> $argv
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private static function cli(array $argv, ?string $stdin = null, string $locale = 'en'): array
    {
        $useCases = self::useCases();
        $provider = static fn(): IdentityUseCases => $useCases;
        $passwords = new ScriptedPasswords($stdin);
        $app = new CliApplication([
            new UserCreateCommand($provider, $passwords),
            new UserPasswordResetCommand($provider, $passwords),
            new UserDisableCommand($provider, $passwords),
            new UserListCommand($provider, $passwords),
            new UserShowCommand($provider, $passwords),
        ]);
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $root = dirname(__DIR__, 3) . '/packages';
        $translator = new MessageFormatTranslator(
            new CatalogRepository(new ArrayCatalogSource(['charta/core' => $root . '/kernel/locales', IdentityModule::OWNER => $root . '/identity/locales'])),
            LocaleTag::fromString('en'),
        );
        $code = $app->run($argv, new Output($out, $err, $translator, LocaleTag::fromString($locale)));
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    /**
     * Runs `bin/charta` as a child process with the test database and the given standard input.
     *
     * @param list<string> $argv
     *
     * @return array{int, string, string}
     */
    private static function runProcess(array $argv, string $stdin): array
    {
        $root = dirname(__DIR__, 3);
        $stateDir = sys_get_temp_dir() . '/charta-cli-state-' . bin2hex(random_bytes(6));
        $process = proc_open(
            [PHP_BINARY, $root . '/bin/charta', ...$argv],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            ['PATH' => (string) getenv('PATH'), 'CHARTA_KERNEL__STATE_DIR' => $stateDir, ...self::db()->env()],
        );
        self::assertIsResource($process);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        $files = glob($stateDir . '/*');
        foreach ($files === false ? [] : $files as $file) {
            @unlink($file);
        }
        @rmdir($stateDir);

        return [$code, $out, $err];
    }

    // -------------------------------------------------------------- user:create

    #[Test]
    public function createReadsThePasswordFromTheInputAndStoresOnlyAHash(): void
    {
        [$code, $out, $err] = self::cli(['user:create', 'Alice', '--email=Alice@Example.com', '--display-name=Alice A.'], self::PASSWORD);

        self::assertSame(0, $code, $err);
        self::assertMatchesRegularExpression('/^Created user alice \([0-9a-f-]{36}\)\.$/m', $out);
        self::assertStringNotContainsString(self::PASSWORD, $out . $err);
        $user = self::useCases()->getUser->execute('alice');
        self::assertTrue(password_verify(self::PASSWORD, (string) $user->passwordHash()));
        self::assertSame('alice@example.com', (string) $user->email);
    }

    #[Test]
    public function createWithoutInputMakesAUserWithoutPasswordAndPrintsAUsableResetToken(): void
    {
        [$code, $out, $err] = self::cli(['user:create', 'bob']);

        self::assertSame(0, $code, $err);
        self::assertFalse(self::useCases()->getUser->execute('bob')->hasPassword());
        self::assertSame(1, preg_match('/^Reset token \(shown once\): (\S+)$/m', $out, $m), $out);
        self::assertTrue(ResetTokens::hasValidFormat($m[1]));
        self::assertMatchesRegularExpression('/^The token expires at \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\.$/m', $out);

        self::useCases()->redeemResetToken->execute($m[1], self::PASSWORD);
        self::assertTrue(self::useCases()->getUser->execute('bob')->hasPassword());
    }

    #[Test]
    public function createRejectsABadPasswordAndSaysWhichRuleFailed(): void
    {
        [$code, $out, $err] = self::cli(['user:create', 'alice'], 'short');

        self::assertSame(1, $code);
        self::assertStringContainsString('identity.password.too_short', $err);
        self::assertStringNotContainsString('short' . "\n", $out);
        self::assertSame([], self::useCases()->listUsers->execute());
    }

    #[Test]
    public function createRejectsDuplicatesAndBadNames(): void
    {
        self::cli(['user:create', 'alice']);

        [$code, , $err] = self::cli(['user:create', 'alice']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.user.username_taken', $err);

        [$code, , $err] = self::cli(['user:create', 'a']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.user.invalid_username', $err);

        [$code, , $err] = self::cli(['user:create', 'carol', '--email=not-an-email']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.user.invalid_email', $err);
    }

    #[Test]
    public function noCommandTakesAPasswordAsAnArgumentOrOption(): void
    {
        $provider = static fn(): IdentityUseCases => self::useCases();
        foreach ([new UserCreateCommand($provider), new UserPasswordResetCommand($provider), new UserDisableCommand($provider), new UserListCommand($provider), new UserShowCommand($provider)] as $command) {
            $names = [
                ...array_map(static fn($a): string => $a->name, $command->definition()->arguments),
                ...array_map(static fn($o): string => $o->name, $command->definition()->options),
            ];
            foreach ($names as $name) {
                self::assertDoesNotMatchRegularExpression('/pass|secret|token/i', $name, $command->name());
            }
        }
        // An attempt to pass it anyway is a usage error (exit 2) and the value is not stored.
        [$code] = self::cli(['user:create', 'alice', '--password=' . self::PASSWORD]);
        self::assertSame(2, $code);
        self::assertSame([], self::useCases()->listUsers->execute());
    }

    // ------------------------------------------------------ user:password:reset

    #[Test]
    public function passwordResetPrintsAOneTimeTokenThatWorksOnce(): void
    {
        self::cli(['user:create', 'alice'], self::PASSWORD);

        [$code, $out, $err] = self::cli(['user:password:reset', 'alice']);

        self::assertSame(0, $code, $err);
        self::assertSame(1, preg_match('/^Reset token \(shown once\): (\S+)$/m', $out, $m), $out);
        self::useCases()->redeemResetToken->execute($m[1], 'another long passphrase 42');
        $this->expectExceptionMessage('The reset token is not valid.');
        self::useCases()->redeemResetToken->execute($m[1], 'third long passphrase 43');
    }

    #[Test]
    public function passwordResetWithSetReadsTheNewPasswordFromTheInput(): void
    {
        self::cli(['user:create', 'alice'], self::PASSWORD);

        [$code, $out, $err] = self::cli(['user:password:reset', 'alice', '--set'], 'another long passphrase 42');

        self::assertSame(0, $code, $err);
        self::assertStringContainsString('Password set for user alice.', $out);
        self::assertStringNotContainsString('another long passphrase 42', $out . $err);
        self::assertTrue(password_verify('another long passphrase 42', (string) self::useCases()->getUser->execute('alice')->passwordHash()));
    }

    #[Test]
    public function passwordResetWithSetNeedsAnInputAndAValidPassword(): void
    {
        self::cli(['user:create', 'alice'], self::PASSWORD);

        [$code, , $err] = self::cli(['user:password:reset', 'alice', '--set']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.password.too_short', $err);

        [$code, , $err] = self::cli(['user:password:reset', 'alice', '--set'], 'alice');
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.password.equals_username', $err);
        self::assertTrue(password_verify(self::PASSWORD, (string) self::useCases()->getUser->execute('alice')->passwordHash()));
    }

    #[Test]
    public function passwordResetFailsForAnUnknownOrDisabledUser(): void
    {
        self::cli(['user:create', 'alice']);
        self::cli(['user:disable', 'alice']);

        [$code, $out, $err] = self::cli(['user:password:reset', 'alice']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.user.disabled', $err);
        self::assertStringNotContainsString('Reset token', $out);

        [$code, , $err] = self::cli(['user:password:reset', 'ghost']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.user.not_found', $err);
    }

    // ------------------------------------------------------------ the rest

    #[Test]
    public function disableListAndShow(): void
    {
        self::cli(['user:create', 'alice', '--email=alice@example.com', '--display-name=Alice'], self::PASSWORD);
        self::cli(['user:create', 'bob']);

        [$code, $out] = self::cli(['user:disable', 'alice']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Disabled user alice.', $out);

        [$code, $out] = self::cli(['user:list']);
        self::assertSame(0, $code);
        $lines = explode("\n", trim($out));
        self::assertSame("ID\tUsername\tStatus\tEmail\tDisplay name", $lines[0]);
        self::assertMatchesRegularExpression("/^[0-9a-f-]{36}\talice\tdisabled\talice@example.com\tAlice$/", $lines[1]);
        self::assertMatchesRegularExpression("/^[0-9a-f-]{36}\tbob\tactive\t\tbob$/", $lines[2]);

        [$code, $out] = self::cli(['user:show', 'alice']);
        self::assertSame(0, $code);
        self::assertStringContainsString("Status\tdisabled", $out);
        self::assertStringContainsString("Has password\tyes", $out);
        self::assertStringNotContainsString('argon2', $out);
        [, $out] = self::cli(['user:show', 'bob']);
        self::assertStringContainsString("Has password\tno", $out);

        [$code, , $err] = self::cli(['user:show', 'ghost']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.user.not_found', $err);
        [$code, , $err] = self::cli(['user:disable', 'ghost']);
        self::assertSame(1, $code);
        self::assertStringContainsString('identity.user.not_found', $err);
    }

    #[Test]
    public function listWithoutUsersSaysSo(): void
    {
        [$code, $out] = self::cli(['user:list']);

        self::assertSame(0, $code);
        self::assertSame("No users found.\n", $out);
    }

    #[Test]
    public function outputIsLocalized(): void
    {
        self::cli(['user:create', 'alice']);

        [$code, $out] = self::cli(['user:show', 'alice'], null, 'it');
        self::assertSame(0, $code);
        self::assertStringContainsString("Nome utente\talice", $out);
        self::assertStringContainsString("Ha una password\tno", $out);

        [, , $err] = self::cli(['user:show', 'ghost'], null, 'it');
        self::assertStringContainsString("identity.user.not_found: L'utente non esiste.", $err);
    }

    #[Test]
    public function noFailureOutputHoldsAPasswordOrAToken(): void
    {
        self::cli(['user:create', 'alice'], self::PASSWORD);
        $issued = self::useCases()->issueResetToken->execute('alice');
        $secrets = [self::PASSWORD, $issued->token, 'a-secret-new-passphrase'];

        $runs = [
            self::cli(['user:create', 'alice'], 'a-secret-new-passphrase'),
            self::cli(['user:create', 'carol'], 'a-secret-new-passphrase' . str_repeat('x', 1100)),
            self::cli(['user:password:reset', 'alice', '--set'], 'a-secret-new-passphrase' . "\xff"),
            self::cli(['user:password:reset', 'ghost', '--set'], 'a-secret-new-passphrase'),
        ];
        foreach ($runs as [$code, $out, $err]) {
            self::assertSame(1, $code);
            foreach ($secrets as $secret) {
                self::assertStringNotContainsString($secret, $out . $err);
            }
        }
        self::assertStringContainsString('identity.password.too_long', $runs[1][2]);
        self::assertStringContainsString('identity.password.invalid_encoding', $runs[2][2]);
    }

    // ------------------------------------------------- child process (stdin)

    #[Test]
    public function theRealEntrypointReadsThePasswordFromStandardInput(): void
    {
        [$code, $out, $err] = self::runProcess(['user:create', 'dave'], self::PASSWORD . "\n");

        self::assertSame(0, $code, $err);
        self::assertStringContainsString('Created user dave', $out);
        self::assertStringNotContainsString(self::PASSWORD, $out . $err);
        self::assertTrue(password_verify(self::PASSWORD, (string) self::useCases()->getUser->execute('dave')->passwordHash()));

        [$code, $out, $err] = self::runProcess(['user:password:reset', 'dave', '--set'], "another long passphrase 42\n");
        self::assertSame(0, $code, $err);
        self::assertTrue(password_verify('another long passphrase 42', (string) self::useCases()->getUser->execute('dave')->passwordHash()));
    }

    #[Test]
    public function theRealEntrypointWithEmptyInputIssuesAToken(): void
    {
        [$code, $out, $err] = self::runProcess(['user:create', 'erin'], '');

        self::assertSame(0, $code, $err);
        self::assertSame(1, preg_match('/^Reset token \(shown once\): (\S+)$/m', $out, $m), $out);
        self::assertFalse(self::useCases()->getUser->execute('erin')->hasPassword());
        self::useCases()->redeemResetToken->execute($m[1], self::PASSWORD);
    }
}
