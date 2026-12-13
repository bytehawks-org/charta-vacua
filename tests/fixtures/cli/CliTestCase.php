<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Cli;

use ChartaVacua\Cli\Output;
use ChartaVacua\I18n\CatalogRepository;
use ChartaVacua\I18n\CatalogSource;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\MessageFormatTranslator;
use PHPUnit\Framework\TestCase;

/**
 * Builds an {@see Output} on memory streams with the real kernel catalogs.
 */
abstract class CliTestCase extends TestCase
{
    /** @var resource */
    private $stdout;
    /** @var resource */
    private $stderr;

    protected function makeOutput(string $locale = 'en'): Output
    {
        $this->stdout = self::memoryStream();
        $this->stderr = self::memoryStream();
        $source = new class implements CatalogSource {
            public function catalogDirectories(): array
            {
                return ['charta/core' => dirname(__DIR__, 3) . '/packages/kernel/locales'];
            }
        };
        $translator = new MessageFormatTranslator(new CatalogRepository($source), LocaleTag::fromString('en'));

        return new Output($this->stdout, $this->stderr, $translator, LocaleTag::fromString($locale));
    }

    /**
     * @return resource
     */
    private static function memoryStream()
    {
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('Cannot open a memory stream.');
        }

        return $stream;
    }

    protected function stdout(): string
    {
        rewind($this->stdout);

        return (string) stream_get_contents($this->stdout);
    }

    protected function stderr(): string
    {
        rewind($this->stderr);

        return (string) stream_get_contents($this->stderr);
    }
}
