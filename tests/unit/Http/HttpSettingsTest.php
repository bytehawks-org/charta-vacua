<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Core\SettingsLoader;
use ChartaVacua\Http\HttpSettings;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\TestSecretKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/core/Support.php';

#[CoversClass(HttpSettings::class)]
final class HttpSettingsTest extends TestCase
{
    private ProjectRoot $root;

    protected function setUp(): void
    {
        $this->root = new ProjectRoot();
    }

    protected function tearDown(): void
    {
        $this->root->remove();
    }

    private function load(string $json): HttpSettings
    {
        $this->root->config($json);

        return SettingsLoader::load($this->root->dir, TestSecretKey::env())->http;
    }

    #[Test]
    public function everythingIsOffByDefault(): void
    {
        $http = SettingsLoader::load($this->root->dir, TestSecretKey::env())->http;

        self::assertSame([], $http->allowedOrigins);
        self::assertSame([], $http->corsAllowedOrigins);
        self::assertSame([], $http->trustedProxies);
        self::assertFalse($http->apiDocsPublic);
    }

    #[Test]
    public function theApiDocsFlagIsReadFromTheFile(): void
    {
        self::assertTrue($this->load('{"http":{"api_docs":{"public":true}}}')->apiDocsPublic);
    }

    #[Test]
    public function theApiDocsFlagIsReadFromTheEnvironment(): void
    {
        $http = SettingsLoader::load($this->root->dir, [...TestSecretKey::env(), 'CHARTA_HTTP__API_DOCS__PUBLIC' => 'true'])->http;

        self::assertTrue($http->apiDocsPublic);
    }

    #[Test]
    public function aNonBooleanApiDocsFlagIsRejected(): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->load('{"http":{"api_docs":{"public":"yes"}}}');
    }

    #[Test]
    public function validValuesAreRead(): void
    {
        $http = $this->load('{"http":{"allowed_origins":["https://cms.example.com"],"cors":{"allowed_origins":["https://app.example.com:8443"]},"trusted_proxies":["10.0.0.0/8","2001:db8::1","192.168.1.5"]}}');

        self::assertSame(['https://cms.example.com'], $http->allowedOrigins);
        self::assertSame(['https://app.example.com:8443'], $http->corsAllowedOrigins);
        self::assertSame(['10.0.0.0/8', '2001:db8::1', '192.168.1.5'], $http->trustedProxies);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalid(): iterable
    {
        yield 'wildcard allowed origin' => ['{"http":{"allowed_origins":["*"]}}', 'http.allowed_origins'];
        yield 'wildcard cors origin' => ['{"http":{"cors":{"allowed_origins":["*"]}}}', 'http.cors.allowed_origins'];
        yield 'origin with path' => ['{"http":{"allowed_origins":["https://cms.example.com/x"]}}', 'http.allowed_origins'];
        yield 'origin without scheme' => ['{"http":{"cors":{"allowed_origins":["cms.example.com"]}}}', 'http.cors.allowed_origins'];
        yield 'bad proxy' => ['{"http":{"trusted_proxies":["not-an-ip"]}}', 'http.trusted_proxies'];
        yield 'bad prefix' => ['{"http":{"trusted_proxies":["10.0.0.0/33"]}}', 'http.trusted_proxies'];
    }

    #[Test]
    #[DataProvider('invalid')]
    public function invalidValuesAreConfigurationErrors(string $json, string $key): void
    {
        try {
            $this->load($json);
            self::fail('Accepted ' . $json);
        } catch (InvalidConfiguration $e) {
            self::assertSame($key, $e->violations[0]->key);
        }
    }
}
