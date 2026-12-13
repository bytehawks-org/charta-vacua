<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\I18n;

use ChartaVacua\I18n\Catalog;
use ChartaVacua\I18n\CatalogParser;
use ChartaVacua\I18n\CatalogSetValidator;
use ChartaVacua\I18n\I18nErrorCode;
use ChartaVacua\I18n\MessageKey;
use ChartaVacua\Kernel\Error\ErrorCode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The catalog "CI check" (ADR-021 section 3): every catalog shipped in the
 * repository parses and passes the set validator. Fixtures under `tests/` are
 * excluded on purpose: some of them are invalid to test the parser.
 */
#[CoversNothing]
final class RepositoryCatalogsTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * @return array<string, list<Catalog>> owner => catalogs; the owner is the module ID read from `module.json`
     *                                      next to the `locales` directory, or `charta/core` for kernel and i18n packages
     */
    private static function loadAll(): array
    {
        $parser = new CatalogParser();
        $byOwner = [];
        foreach (['packages', 'modules'] as $base) {
            $dir = self::root() . '/' . $base;
            if (!is_dir($dir)) {
                continue;
            }
            foreach (self::files($dir . '/*/locales/*.json') as $file) {
                $moduleDir = dirname($file, 2);
                $owner = self::ownerOf($moduleDir, $base);
                $byOwner[$owner][] = $parser->parseFile($file, $owner, substr($file, strlen(self::root()) + 1), basename($file, '.json'));
            }
        }

        return $byOwner;
    }

    /**
     * @return list<string>
     */
    private static function files(string $pattern): array
    {
        $files = glob($pattern);

        return $files === false ? [] : $files;
    }

    private static function ownerOf(string $moduleDir, string $base): string
    {
        $manifest = $moduleDir . '/module.json';
        if (is_file($manifest)) {
            $data = json_decode((string) file_get_contents($manifest), true);
            if (is_array($data) && is_string($data['id'] ?? null)) {
                return $data['id'];
            }
        }
        if ($base === 'packages') {
            return 'charta/core';
        }
        self::fail('Module without a readable module.json: ' . basename($moduleDir));
    }

    #[Test]
    public function everyCatalogInTheRepositoryIsValid(): void
    {
        $all = self::loadAll();
        self::assertArrayHasKey('charta/core', $all, 'The kernel catalogs are missing.');

        $issues = array_map(
            static fn($i): string => implode(' ', [$i->code->value, $i->owner, $i->locale, $i->key ?? '-']),
            (new CatalogSetValidator())->validate($all),
        );

        self::assertSame([], $issues);
    }

    #[Test]
    public function everyKernelErrorCodeHasAnEnglishAndAnItalianMessage(): void
    {
        $messages = [];
        foreach (self::loadAll()['charta/core'] as $catalog) {
            $messages[$catalog->locale->value] = $catalog->messages;
        }

        $missing = [];
        foreach (self::kernelErrorCodes() as $code) {
            foreach (['en', 'it'] as $locale) {
                $key = MessageKey::forError($code);
                if (!isset($messages[$locale][$key])) {
                    $missing[] = $locale . ' ' . $key;
                }
            }
        }
        self::assertSame([], $missing);
    }

    #[Test]
    public function twoErrorCodesOfOneOwnerNeverDeriveTheSameKey(): void
    {
        $seen = [];
        foreach (self::kernelErrorCodes() as $code) {
            $key = MessageKey::forError($code);
            $seen[$key][] = $code->value;
        }

        $collisions = array_filter($seen, static fn(array $codes): bool => count($codes) > 1);
        self::assertSame([], $collisions);
    }

    #[Test]
    public function theKernelCatalogHasNoErrorMessageWithoutAnErrorCode(): void
    {
        $keys = array_map(static fn(ErrorCode $c): string => MessageKey::forError($c), self::kernelErrorCodes());
        $en = null;
        foreach (self::loadAll()['charta/core'] as $catalog) {
            if ($catalog->locale->value === 'en') {
                $en = $catalog;
            }
        }
        self::assertNotNull($en);

        // Every `error` kind key must derive from an error code. Label, info and
        // warning keys (help text, output) are not error codes and are not checked here.
        $extra = array_filter(
            array_map('strval', array_keys($en->messages)),
            static fn(string $key): bool => explode('.', $key)[2] === MessageKey::KIND_ERROR && !in_array($key, $keys, true),
        );

        self::assertSame([], array_values($extra));
    }

    /**
     * Every enum implementing ErrorCode whose owner is `charta/core` and that
     * lives in the kernel, i18n, http, cli or openapi package.
     *
     * @return list<ErrorCode>
     */
    private static function kernelErrorCodes(): array
    {
        $files = [
            ...self::files(self::root() . '/packages/kernel/src/*/*.php'),
            ...self::files(self::root() . '/packages/i18n/src/*.php'),
            ...self::files(self::root() . '/packages/http/src/*.php'),
            ...self::files(self::root() . '/packages/cli/src/*.php'),
            ...self::files(self::root() . '/packages/openapi/src/*.php'),
        ];
        $codes = [];
        foreach ($files as $file) {
            $relative = substr($file, strlen(self::root() . '/packages/'));
            $package = explode('/', $relative, 2)[0];
            $class = match ($package) {
                'kernel' => 'ChartaVacua\\Kernel\\' . str_replace(['/', '.php'], ['\\', ''], explode('/', $relative, 3)[2]),
                'i18n' => 'ChartaVacua\\I18n\\' . basename($file, '.php'),
                'cli' => 'ChartaVacua\\Cli\\' . basename($file, '.php'),
                'openapi' => 'ChartaVacua\\OpenApi\\' . basename($file, '.php'),
                default => 'ChartaVacua\\Http\\' . basename($file, '.php'),
            };
            if (!enum_exists($class) || !is_subclass_of($class, ErrorCode::class)) {
                continue;
            }
            foreach ($class::cases() as $case) {
                if ($case->owner() === 'charta/core') {
                    $codes[] = $case;
                }
            }
        }
        self::assertGreaterThan(60, count($codes), 'The enum scan found too few codes.');

        return $codes;
    }

    #[Test]
    public function theI18nCodesAreCovered(): void
    {
        $values = array_map(static fn(ErrorCode $c): string => (string) $c->value, self::kernelErrorCodes());

        self::assertContains(I18nErrorCode::OwnerMismatch->value, $values);
    }
}
