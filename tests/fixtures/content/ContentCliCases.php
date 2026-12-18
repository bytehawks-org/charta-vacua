<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Content;

use ChartaVacua\Core\Application;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\TestSecretKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ContentDatabase.php';
require_once __DIR__ . '/ContentKit.php';
require_once __DIR__ . '/../core/Support.php';

/**
 * The `content:*` commands (ADR-024 section 7) through the composition root, on a
 * real engine: the real kernel boot, the `cli.commands` registry, the strict
 * decoder, exit codes of ADR-022 and the localized output. Concrete classes name the engine.
 */
abstract class ContentCliCases extends TestCase
{
    private static ?ContentDatabase $db = null;

    private ProjectRoot $project;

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
        self::db()->clear();
        $this->project = new ProjectRoot();
        $this->project->config('{"content": {"locales": ["en", "it"], "default_locale": "en"}}');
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
     * @param list<string> $argv
     * @param array<string, string> $extraEnv
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function cli(array $argv, array $extraEnv = [], bool $withDatabase = true): array
    {
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $env = [...TestSecretKey::env(), ...($withDatabase ? self::db()->env() : []), ...$extraEnv];
        $code = (new Application($this->project->dir, $env, static function (string $line): void {}))->runCli($argv, $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function file(array $body, string $name = 'body.json'): string
    {
        $path = $this->project->dir . '/' . $name;
        file_put_contents($path, json_encode($body, JSON_THROW_ON_ERROR));

        return $path;
    }

    /** Creates an item through the CLI and returns its ID. */
    private function created(string $slug = 'cli-item'): string
    {
        [$code, $out] = $this->cli(['content:create', $this->file(ContentKit::createBody(['slug' => $slug]))]);
        self::assertSame(0, $code);
        self::assertSame(1, preg_match('/item ([0-9a-f-]{36}) /', $out, $m), $out);

        return $m[1];
    }

    #[Test]
    public function theCommandsAreListedWithoutADatabase(): void
    {
        [$code, $out] = $this->cli(['list'], withDatabase: false);

        self::assertSame(0, $code);
        foreach (['content:type:list', 'content:list', 'content:show', 'content:create', 'content:revise', 'content:delete', 'content:publish', 'content:unpublish'] as $name) {
            self::assertStringContainsString($name, $out);
        }
    }

    #[Test]
    public function typeListNeedsNoDatabaseAndPrintsLocalizedLabels(): void
    {
        [$code, $out] = $this->cli(['content:type:list'], withDatabase: false);
        [$codeIt, $outIt] = $this->cli(['content:type:list'], ['CHARTA_LOCALE' => 'it'], withDatabase: false);

        self::assertSame(0, $code);
        self::assertStringContainsString("core/article\t1\tArticle", $out);
        self::assertStringContainsString("core/page\t1\tPage", $out);
        self::assertSame(0, $codeIt);
        self::assertStringContainsString("core/article\t1\tArticolo", $outIt);
        self::assertStringContainsString('Versione', $outIt);
    }

    #[Test]
    public function aContentCommandWithoutDatabaseConfigurationExitsWithTheConfigCode(): void
    {
        [$code, , $err] = $this->cli(['content:list'], withDatabase: false);

        self::assertSame(78, $code);
        self::assertNotSame('', $err);
    }

    #[Test]
    public function createShowListReviseAndDeleteFormOneWorkingFlow(): void
    {
        $id = $this->created();

        [$code, $out] = $this->cli(['content:show', $id]);
        self::assertSame(0, $code);
        self::assertStringContainsString("ID\t" . $id, $out);
        self::assertStringContainsString("Slug\tcli-item", $out);
        self::assertStringContainsString("Revision\t1", $out);
        self::assertStringContainsString("Title\tA title", $out);
        self::assertStringContainsString("Fields\t{\"summary\":\"Short\"}", $out);
        self::assertStringContainsString('"attrs":{}', $out, 'The canonical document prints an empty attrs as an object.');

        [$code, $out] = $this->cli(['content:list', '--type=core/article', '--locale=en']);
        self::assertSame(0, $code);
        self::assertStringContainsString($id . "\tcore/article\ten\tcli-item\t0\t", $out);

        [$code, $out] = $this->cli(['content:revise', $id, $this->file(['title' => 'Second', 'document' => ContentKit::document('two')], 'rev.json'), '--lock-version=0']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Saved revision 2 of item ' . $id . ' (lock version 1).', $out);

        [$code, , $err] = $this->cli(['content:revise', $id, $this->file(['title' => 'Again', 'document' => ContentKit::document()], 'rev2.json'), '--lock-version=0']);
        self::assertSame(1, $code);
        self::assertStringStartsWith('content.item.stale: ', $err);

        [$code, $out] = $this->cli(['content:delete', $id, '--lock-version=1']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Deleted item ' . $id, $out);

        [$code, , $err] = $this->cli(['content:show', $id]);
        self::assertSame(1, $code);
        self::assertStringStartsWith('content.item.not_found: ', $err);
    }

    #[Test]
    public function theOutputFollowsTheRequestedLocale(): void
    {
        $id = $this->created();

        [$code, , $err] = $this->cli(['content:delete', $id, '--lock-version=5'], ['CHARTA_LOCALE' => 'it']);

        self::assertSame(1, $code);
        self::assertStringContainsString('content.item.stale: ', $err);
        self::assertStringContainsString('modificato da un altro utente', $err);
    }

    #[Test]
    public function aValidationFailurePrintsOneLinePerViolationAndExitsWith1(): void
    {
        $body = ContentKit::createBody(['fields' => ['summary' => str_repeat('x', 501), 'secret' => 'do-not-print-this']]);

        [$code, $out, $err] = $this->cli(['content:create', $this->file($body)]);

        self::assertSame(1, $code);
        self::assertSame('', $out, 'Violation lines go to stderr, not to stdout.');
        self::assertStringContainsString('/fields/summary: field.max_length', $err);
        self::assertStringContainsString('/fields/secret: field.unknown', $err);
        self::assertStringContainsString('content.validation.failed: ', $err);
        self::assertStringNotContainsString('do-not-print-this', $out . $err);
    }

    #[Test]
    public function aBodyWithAWrongShapeIsReportedWithPointers(): void
    {
        [$code, , $err] = $this->cli(['content:create', $this->file(['type' => 'core/article', 'title' => 'x', 'bogus' => 1])]);

        self::assertSame(1, $code);
        self::assertStringContainsString('/locale: input.required', $err);
        self::assertStringContainsString('/document: input.required', $err);
        self::assertStringContainsString('/bogus: input.unknown_key', $err);
    }

    #[Test]
    public function aFileWithDuplicateKeysOrBadJsonIsRejectedByTheStrictDecoder(): void
    {
        $dup = $this->project->dir . '/dup.json';
        file_put_contents($dup, '{"type": "core/page", "type": "core/article"}');
        $bad = $this->project->dir . '/bad.json';
        file_put_contents($bad, '{not json');

        [$codeDup, , $errDup] = $this->cli(['content:create', $dup]);
        [$codeBad, , $errBad] = $this->cli(['content:create', $bad]);
        [$codeMissing, , $errMissing] = $this->cli(['content:create', $this->project->dir . '/missing.json']);

        self::assertSame([1, 1, 1], [$codeDup, $codeBad, $codeMissing]);
        self::assertNotSame('', $errDup);
        self::assertNotSame('', $errBad);
        self::assertNotSame('', $errMissing);
        self::assertStringNotContainsString('core/article', $errDup);
    }

    #[Test]
    public function aBadCommandLineExitsWith2(): void
    {
        $id = $this->created();
        $results = [
            $this->cli(['content:show', 'not-a-uuid'])[0],
            $this->cli(['content:delete', $id])[0],
            $this->cli(['content:delete', $id, '--lock-version=-1'])[0],
            $this->cli(['content:list', '--limit=abc'])[0],
            $this->cli(['content:list', '--group=nope'])[0],
            $this->cli(['content:create'])[0],
        ];

        self::assertSame([2, 2, 2, 2, 2, 2], $results);
    }

    #[Test]
    public function listPrintsTheNextCursorAndNoneFoundWhenEmpty(): void
    {
        [, $out] = $this->cli(['content:list']);
        self::assertStringContainsString('No content found.', $out);

        $this->created('one');
        $this->created('two');
        $this->created('three');
        [$code, $out] = $this->cli(['content:list', '--limit=2']);
        self::assertSame(0, $code);
        self::assertSame(1, preg_match('/Next cursor: (\S+)/', $out, $m), $out);

        [, $next] = $this->cli(['content:list', '--limit=2', '--cursor=' . $m[1]]);
        self::assertStringContainsString("three\t", $next);
        self::assertStringNotContainsString('Next cursor', $next);

        [$code, , $err] = $this->cli(['content:list', '--cursor=%%%']);
        self::assertSame(1, $code);
        self::assertStringStartsWith('content.pagination.invalid_cursor: ', $err);
    }

    #[Test]
    public function aTranslationIsCreatedFromAGroupIdInTheFile(): void
    {
        $id = $this->created('english');
        [, $shown] = $this->cli(['content:show', $id]);
        self::assertSame(1, preg_match("/Group\t([0-9a-f-]{36})/", $shown, $m), $shown);

        [$code, $out] = $this->cli(['content:create', $this->file(ContentKit::createBody(['locale' => 'it', 'slug' => 'italiano', 'translationGroupId' => $m[1]]))]);
        self::assertSame(0, $code, $out);

        [, $list] = $this->cli(['content:list', '--group=' . $m[1]]);
        self::assertStringContainsString("english\t", $list);
        self::assertStringContainsString("italiano\t", $list);

        [$code, , $err] = $this->cli(['content:create', $this->file(ContentKit::createBody(['locale' => 'it', 'slug' => 'altro', 'translationGroupId' => $m[1]]))]);
        self::assertSame(1, $code);
        self::assertStringStartsWith('content.translation.exists: ', $err);
    }

    #[Test]
    public function publishAndUnpublishWorkAsTheOperatorAndAreAudited(): void
    {
        $id = $this->created();

        [$code, $out] = $this->cli(['content:publish', $id]);
        self::assertSame(0, $code);
        self::assertStringContainsString('Published item ' . $id, $out);
        self::assertStringContainsString('state published', $out);

        [$code, $audit] = $this->cli(['audit:list']);
        self::assertSame(0, $code);
        self::assertStringContainsString('"content.item.publish"', $audit);
        self::assertStringContainsString('"actorKind":"cli"', $audit);

        [$code, $out] = $this->cli(['content:unpublish', $id]);
        self::assertSame(0, $code);
        self::assertStringContainsString('Unpublished item ' . $id, $out);

        [$code, , $err] = $this->cli(['content:unpublish', $id]);
        self::assertSame(1, $code);
        self::assertStringStartsWith('content.publish.not_published: ', $err);
    }

    #[Test]
    public function publishCanNameARevisionAndRefusesAMissingOne(): void
    {
        $id = $this->created();

        [$code, , $err] = $this->cli(['content:publish', $id, '--revision=4']);
        self::assertSame(1, $code);
        self::assertStringStartsWith('content.publish.invalid_revision: ', $err);

        [$code] = $this->cli(['content:publish', $id, '--revision=1']);
        self::assertSame(0, $code);
    }
}
