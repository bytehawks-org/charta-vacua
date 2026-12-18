<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity;

use ChartaVacua\Content\ContentModule;
use ChartaVacua\Core\Application;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityModule;
use ChartaVacua\I18n\CatalogParser;
use ChartaVacua\I18n\MessageKey;
use ChartaVacua\Kernel\Module\ManifestParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(IdentityModule::class)]
#[CoversClass(IdentityErrorCode::class)]
final class IdentityModuleTest extends TestCase
{
    private static function packages(): string
    {
        return dirname(__DIR__, 3) . '/packages';
    }

    #[Test]
    public function theManifestIsValidAndTheModuleIsCore(): void
    {
        $manifest = (new ManifestParser(Application::CORE_IDS))->parseFile(self::packages() . '/identity/module.json', 'module.json');

        self::assertSame(IdentityModule::OWNER, $manifest->id->value);
        self::assertSame(IdentityModule::class, $manifest->entrypoint);
        self::assertArrayHasKey('charta/core', $manifest->requires);
        self::assertContains(IdentityModule::OWNER, Application::CORE_IDS);
    }

    #[Test]
    public function contentRequiresIdentity(): void
    {
        $manifest = (new ManifestParser(Application::CORE_IDS))->parseFile(self::packages() . '/content/module.json', 'module.json');

        self::assertSame(ContentModule::OWNER, $manifest->id->value);
        self::assertArrayHasKey(IdentityModule::OWNER, $manifest->requires);
    }

    #[Test]
    public function everyErrorCodeHasAnEnglishAndAnItalianMessage(): void
    {
        $parser = new CatalogParser();
        $messages = [];
        foreach (['en', 'it'] as $locale) {
            $catalog = $parser->parseFile(self::packages() . '/identity/locales/' . $locale . '.json', IdentityModule::OWNER, $locale . '.json', $locale);
            $messages[$locale] = $catalog->messages;
        }

        $missing = [];
        foreach (IdentityErrorCode::cases() as $code) {
            self::assertSame(IdentityModule::OWNER, $code->owner());
            self::assertStringStartsWith('identity.', $code->value);
            foreach (['en', 'it'] as $locale) {
                if (!isset($messages[$locale][MessageKey::forError($code)])) {
                    $missing[] = $locale . ' ' . MessageKey::forError($code);
                }
            }
        }
        self::assertSame([], $missing);
        self::assertSame(array_keys($messages['en']), array_keys($messages['it']));
    }
}
