<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\OpenApi;

use ChartaVacua\Cli\Application as CliApplication;
use ChartaVacua\Core\Application;
use ChartaVacua\OpenApi\DocumentGenerator;
use ChartaVacua\OpenApi\GenerateCommand;
use ChartaVacua\OpenApi\OpenApiErrorCode;
use ChartaVacua\Tests\Fixtures\Cli\CliTestCase;
use ChartaVacua\Tests\Fixtures\OpenApi\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/../../fixtures/cli/CliTestCase.php';

require_once __DIR__ . '/../../fixtures/openapi/Workspace.php';

#[CoversClass(GenerateCommand::class)]
#[CoversClass(DocumentGenerator::class)]
final class GenerateCommandTest extends CliTestCase
{
    private Workspace $workspace;

    protected function setUp(): void
    {
        $this->workspace = new Workspace();
        $this->workspace->module('charta/core', '4.5.6');
        $this->workspace->fragment('charta/core', 'core.json', Workspace::coreFragment());
        $this->workspace->fragment('acme/notes', 'n.json', Workspace::extensionFragment());
    }

    protected function tearDown(): void
    {
        $this->workspace->remove();
    }

    /**
     * @param list<string> $argv
     */
    private function run_(array $argv): int
    {
        $command = new GenerateCommand(new DocumentGenerator($this->workspace->packages()), $this->workspace->root);

        return (new CliApplication([$command]))->run($argv, $this->makeOutput());
    }

    #[Test]
    public function writesTheDocumentToTheDefaultPath(): void
    {
        self::assertSame(0, $this->run_(['openapi:generate']));

        $path = $this->workspace->root . '/docs/api/openapi.json';
        self::assertFileExists($path);
        $document = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertSame('4.5.6', Workspace::at(array_combine(array_map('strval', array_keys($document)), $document), ['info', 'version']));
        self::assertStringContainsString('docs/api/openapi.json', $this->stdout());
    }

    #[Test]
    public function writesToAnExplicitOutputPath(): void
    {
        self::assertSame(0, $this->run_(['openapi:generate', '--output=build/out.json']));

        self::assertFileExists($this->workspace->root . '/build/out.json');
        self::assertFileDoesNotExist($this->workspace->root . '/docs/api/openapi.json');
    }

    #[Test]
    public function checkPassesWhenTheFileIsCurrent(): void
    {
        $this->run_(['openapi:generate']);

        self::assertSame(0, $this->run_(['openapi:generate', '--check']));
        self::assertStringContainsString('up to date', $this->stdout());
    }

    #[Test]
    public function checkFailsWithExitOneWhenTheFileDiffersAndDoesNotWrite(): void
    {
        $this->run_(['openapi:generate']);
        $path = $this->workspace->root . '/docs/api/openapi.json';
        file_put_contents($path, "{}\n");

        self::assertSame(1, $this->run_(['openapi:generate', '--check']));

        self::assertStringContainsString(OpenApiErrorCode::OutputOutOfDate->value, $this->stderr());
        self::assertSame("{}\n", file_get_contents($path));
    }

    #[Test]
    public function checkFailsWhenTheFileIsMissing(): void
    {
        self::assertSame(1, $this->run_(['openapi:generate', '--check']));

        self::assertFileDoesNotExist($this->workspace->root . '/docs/api/openapi.json');
    }

    #[Test]
    public function aFailingPipelineExitsWithOneAndWritesNothing(): void
    {
        $bad = Workspace::extensionFragment('acme/notes', '/x', ['operationId' => 'x', 'responses' => new \stdClass()]);
        $this->workspace->fragment('acme/notes', 'bad.json', $bad);

        self::assertSame(1, $this->run_(['openapi:generate']));

        self::assertStringContainsString(OpenApiErrorCode::DefaultResponseMissing->value, $this->stderr());
        self::assertFileDoesNotExist($this->workspace->root . '/docs/api/openapi.json');
    }

    #[Test]
    public function aMissingCoreManifestIsReported(): void
    {
        $other = new Workspace();
        try {
            $other->module('acme/notes');
            $command = new GenerateCommand(new DocumentGenerator($other->packages()), $other->root);

            self::assertSame(1, (new CliApplication([$command]))->run(['openapi:generate'], $this->makeOutput()));
            self::assertStringContainsString(OpenApiErrorCode::CoreModuleMissing->value, $this->stderr());
        } finally {
            $other->remove();
        }
    }

    #[Test]
    public function theOutputIsByteIdenticalForIdenticalInput(): void
    {
        $generator = new DocumentGenerator($this->workspace->packages());

        self::assertSame($generator->generate(), $generator->generate());
    }

    #[Test]
    public function usageErrorsExitWithTwo(): void
    {
        self::assertSame(2, $this->run_(['openapi:generate', '--unknown']));
        self::assertSame(2, $this->run_(['openapi:generate', '--check=1']));
    }

    #[Test]
    public function applicationRunsTheCommandWithoutConfigurationOrBoot(): void
    {
        $app = new Application($this->workspace->root, ['CHARTA_LOCALE' => 'it']);
        $stdout = fopen('php://memory', 'w+b');
        $stderr = fopen('php://memory', 'w+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $code = $app->runCli(['openapi:generate'], $stdout, $stderr);

        rewind($stdout);
        rewind($stderr);
        self::assertSame(0, $code, (string) stream_get_contents($stderr));
        self::assertStringContainsString('Scritto', (string) stream_get_contents($stdout));
        self::assertFileExists($this->workspace->root . '/docs/api/openapi.json');
        self::assertSame(0, $app->runCli(['openapi:generate', '--check'], $stdout, $stderr));
    }
}
