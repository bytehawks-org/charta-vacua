<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\I18n;

use ChartaVacua\I18n\ErrorLogMessageReporter;
use ChartaVacua\I18n\I18nErrorCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ErrorLogMessageReporter::class)]
final class ErrorLogMessageReporterTest extends TestCase
{
    #[Test]
    public function writesOneLineWithCodesAndNamesOnly(): void
    {
        $lines = [];
        $reporter = new ErrorLogMessageReporter(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $reporter->report(I18nErrorCode::MessageMissing, 'charta/core', 'core.cli.label.help_usage', 'it');

        self::assertSame(['charta.i18n i18n.message.missing owner=charta/core key=core.cli.label.help_usage locale=it'], $lines);
    }

    #[Test]
    public function replacesControlCharactersSoLinesCannotBeForged(): void
    {
        $lines = [];
        $reporter = new ErrorLogMessageReporter(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $reporter->report(I18nErrorCode::MessageMissing, "acme/x\nFORGED", "k ey\x1b[0m");

        self::assertCount(1, $lines);
        self::assertStringNotContainsString("\n", $lines[0]);
        self::assertStringNotContainsString("\x1b", $lines[0]);
        self::assertStringContainsString('owner=acme/x?FORGED key=k?ey??0m', $lines[0]);
    }
}
