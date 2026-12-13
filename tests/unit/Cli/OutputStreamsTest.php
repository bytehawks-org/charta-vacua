<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Cli;

use ChartaVacua\Cli\Output;
use ChartaVacua\Tests\Fixtures\Cli\CliTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/../../fixtures/cli/CliTestCase.php';

#[CoversClass(Output::class)]
final class OutputStreamsTest extends CliTestCase
{
    #[Test]
    public function errorMessageWritesToStderrOnly(): void
    {
        $output = $this->makeOutput();

        $output->errorMessage('charta/core', 'core.cli.info.component_changed', ['id' => "a\x1b[31mb", 'state' => 'enabled']);

        self::assertSame('', $this->stdout());
        self::assertSame("Component a[31mb is now enabled.\n", $this->stderr());
    }

    #[Test]
    public function messageWritesToStdoutOnly(): void
    {
        $output = $this->makeOutput();

        $output->message('charta/core', 'core.cli.info.component_list_empty');

        self::assertSame("No components found.\n", $this->stdout());
        self::assertSame('', $this->stderr());
    }
}
