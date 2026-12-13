<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content;

use ChartaVacua\Content\ContentModule;
use ChartaVacua\Kernel\Module\ManifestParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContentModule::class)]
final class ContentModuleTest extends TestCase
{
    #[Test]
    public function theManifestIsValidAndNamesTheEntrypointAndTheCoreDependency(): void
    {
        $manifest = (new ManifestParser(['charta/core', ContentModule::OWNER]))->parseFile(dirname(__DIR__, 3) . '/packages/content/module.json', 'module.json');

        self::assertSame(ContentModule::OWNER, $manifest->id->value);
        self::assertSame(ContentModule::class, $manifest->entrypoint);
        self::assertArrayHasKey('charta/core', $manifest->requires);
    }
}
