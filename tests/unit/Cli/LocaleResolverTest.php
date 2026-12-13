<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Cli;

use ChartaVacua\Tests\Fixtures\Cli\CliTestCase;
use ChartaVacua\Cli\Application;
use ChartaVacua\Cli\LocaleResolver;
use ChartaVacua\I18n\LocaleTag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/../../fixtures/cli/CliTestCase.php';

#[CoversClass(LocaleResolver::class)]
final class LocaleResolverTest extends CliTestCase
{
    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('cases')]
    public function resolves(array $env, string $expected): void
    {
        self::assertSame($expected, LocaleResolver::resolve($env, LocaleTag::fromString('en'))->value);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function cases(): iterable
    {
        yield 'empty env' => [[], 'en'];
        yield 'charta wins' => [['CHARTA_LOCALE' => 'it', 'LC_ALL' => 'de_DE.UTF-8'], 'it'];
        yield 'posix form' => [['LANG' => 'pt_BR.UTF-8'], 'pt-BR'];
        yield 'modifier' => [['LC_MESSAGES' => 'sr_RS@latin'], 'sr-RS'];
        yield 'order LC_ALL first' => [['LANG' => 'fr', 'LC_MESSAGES' => 'es', 'LC_ALL' => 'it_IT'], 'it-IT'];
        yield 'C is skipped' => [['LC_ALL' => 'C', 'LANG' => 'it_IT.UTF-8'], 'it-IT'];
        yield 'invalid falls back' => [['CHARTA_LOCALE' => 'not a locale', 'LANG' => 'POSIX'], 'en'];
        yield 'empty value skipped' => [['CHARTA_LOCALE' => '', 'LANG' => 'it'], 'it'];
    }

    #[Test]
    public function outputFollowsTheLocale(): void
    {
        $app = new Application([]);
        $locale = LocaleResolver::resolve(['LANG' => 'it_IT.UTF-8'], LocaleTag::fromString('en'))->value;

        $app->run(['nope'], $this->makeOutput($locale));
        self::assertSame("cli.usage.unknown_command: Comando sconosciuto: nope\n", $this->stderr());

        $app->run(['nope'], $this->makeOutput('en'));
        self::assertStringContainsString('Unknown command: nope', $this->stderr());

        // A locale without a catalog falls back to English.
        $app->run(['nope'], $this->makeOutput('de'));
        self::assertStringContainsString('Unknown command: nope', $this->stderr());
    }
}
