<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Configuration;

use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Configuration\ConfigLoader;
use ChartaVacua\Kernel\Configuration\ConfigOption;
use ChartaVacua\Kernel\Configuration\ConfigSchema;
use ChartaVacua\Kernel\Configuration\ConfigSource;
use ChartaVacua\Kernel\Configuration\ConfigType;
use ChartaVacua\Kernel\Configuration\ConfigViolation;
use ChartaVacua\Kernel\Configuration\Configuration;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Kernel\Json\InvalidJson;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfigLoader::class)]
#[CoversClass(Configuration::class)]
#[CoversClass(ConfigOption::class)]
#[CoversClass(ConfigSchema::class)]
#[CoversClass(InvalidConfiguration::class)]
#[CoversClass(ConfigViolation::class)]
final class ConfigLoaderTest extends TestCase
{
    private const MARKER = 'zq7-unique-marker-9431';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function file(string $json): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cvcfg');
        self::assertIsString($path);
        file_put_contents($path, $json);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function schema(): ConfigSchema
    {
        return new ConfigSchema([
            new ConfigOption('database.host', ConfigType::String, 'localhost'),
            new ConfigOption('database.port', ConfigType::Int, 5432, min: 1, max: 65535),
            new ConfigOption('database.password', ConfigType::String, null, secret: true),
            new ConfigOption('app.debug', ConfigType::Bool, false),
            new ConfigOption('app.default_locale', ConfigType::Enum, 'en', allowedValues: ['en', 'it']),
            new ConfigOption('app.hosts', ConfigType::StringList, []),
            new ConfigOption('app.chains', ConfigType::StringListMap, []),
        ]);
    }

    /**
     * @param array<string, string> $env
     */
    private function load(?string $json, array $env = [], bool $withPassword = true): Configuration
    {
        if ($withPassword) {
            $env += ['CHARTA_DATABASE__PASSWORD' => 'pw'];
        }

        return (new ConfigLoader())->load($this->schema(), $json === null ? null : $this->file($json), $env);
    }

    /**
     * @param array<string, string> $env
     *
     * @return list<string> "code|key|source" entries
     */
    private function violations(?string $json, array $env = [], bool $withPassword = true): array
    {
        try {
            $this->load($json, $env, $withPassword);
        } catch (InvalidConfiguration $e) {
            return array_map(
                static fn(ConfigViolation $v): string => $v->code->value . '|' . $v->key . '|' . ($v->source->value ?? 'none'),
                $e->violations,
            );
        }
        self::fail('InvalidConfiguration expected.');
    }

    #[Test]
    public function precedenceIsDefaultThenFileThenEnvironment(): void
    {
        $config = $this->load(
            '{"database": {"host": "filehost", "port": 6000}, "app": {"debug": true}}',
            ['CHARTA_DATABASE__PORT' => '7000'],
        );

        self::assertSame('filehost', $config->string('database.host'));
        self::assertSame(ConfigSource::File, $config->source('database.host'));
        self::assertSame(7000, $config->int('database.port'));
        self::assertSame(ConfigSource::Environment, $config->source('database.port'));
        self::assertTrue($config->bool('app.debug'));
        self::assertSame('en', $config->string('app.default_locale'));
        self::assertSame(ConfigSource::Default, $config->source('app.default_locale'));
    }

    #[Test]
    public function parsesEveryTypeFromFile(): void
    {
        $config = $this->load('{"database":{"host":"h","port":10},"app":{"debug":true,"default_locale":"it","hosts":["a","b"]}}');

        self::assertSame('h', $config->string('database.host'));
        self::assertSame(10, $config->int('database.port'));
        self::assertTrue($config->bool('app.debug'));
        self::assertSame('it', $config->string('app.default_locale'));
        self::assertSame(['a', 'b'], $config->stringList('app.hosts'));
    }

    #[Test]
    public function parsesEveryTypeFromEnvironment(): void
    {
        $config = $this->load(null, [
            'CHARTA_DATABASE__HOST' => 'envhost',
            'CHARTA_DATABASE__PORT' => '15',
            'CHARTA_APP__DEBUG' => '1',
            'CHARTA_APP__DEFAULT_LOCALE' => 'it',
            'CHARTA_APP__HOSTS' => '["x","y"]',
        ]);

        self::assertSame('envhost', $config->string('database.host'));
        self::assertSame(15, $config->int('database.port'));
        self::assertTrue($config->bool('app.debug'));
        self::assertSame('it', $config->string('app.default_locale'));
        self::assertSame(['x', 'y'], $config->stringList('app.hosts'));
        self::assertSame(ConfigSource::Environment, $config->source('app.hosts'));
    }

    #[Test]
    #[DataProvider('envBoolProvider')]
    public function parsesBoolFromEnvironmentStrictly(string $raw, ?bool $expected): void
    {
        if ($expected === null) {
            self::assertSame(['kernel.config.type_mismatch|app.debug|environment'], $this->violations(null, ['CHARTA_APP__DEBUG' => $raw]));

            return;
        }
        self::assertSame($expected, $this->load(null, ['CHARTA_APP__DEBUG' => $raw])->bool('app.debug'));
    }

    /**
     * @return array<string, array{string, bool|null}>
     */
    public static function envBoolProvider(): array
    {
        return [
            'true' => ['true', true], 'false' => ['false', false], 'one' => ['1', true], 'zero' => ['0', false],
            'yes' => ['yes', null], 'upper' => ['TRUE', null], 'empty' => ['', null], 'two' => ['2', null],
        ];
    }

    #[Test]
    #[DataProvider('badEnvIntProvider')]
    public function rejectsMalformedEnvironmentInt(string $raw): void
    {
        self::assertSame(['kernel.config.type_mismatch|database.port|environment'], $this->violations(null, ['CHARTA_DATABASE__PORT' => $raw]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badEnvIntProvider(): array
    {
        return [
            'leading zero' => ['07'], 'plus' => ['+5'], 'space' => [' 5'], 'float' => ['5.0'], 'text' => ['abc'],
            'empty' => [''], 'negative zero' => ['-0'], 'overflow' => ['99999999999999999999'],
        ];
    }

    #[Test]
    public function rejectsFileTypeCoercions(): void
    {
        self::assertSame(['kernel.config.type_mismatch|database.port|file'], $this->violations('{"database":{"port":"5"}}'));
        self::assertSame(['kernel.config.type_mismatch|database.port|file'], $this->violations('{"database":{"port":5.0}}'));
        self::assertSame(['kernel.config.type_mismatch|database.port|file'], $this->violations('{"database":{"port":99999999999999999999}}'));
        self::assertSame(['kernel.config.type_mismatch|app.debug|file'], $this->violations('{"app":{"debug":"true"}}'));
        self::assertSame(['kernel.config.type_mismatch|app.debug|file'], $this->violations('{"app":{"debug":1}}'));
        self::assertSame(['kernel.config.type_mismatch|app.hosts|file'], $this->violations('{"app":{"hosts":["a",1]}}'));
        self::assertSame(['kernel.config.type_mismatch|app.hosts|file'], $this->violations('{"app":{"hosts":{"a":"b"}}}'));
        self::assertSame(['kernel.config.type_mismatch|database.host|file'], $this->violations('{"database":{"host":5}}'));
    }

    #[Test]
    public function rejectsEnvironmentStringListThatIsNotAListOfStrings(): void
    {
        self::assertSame(['kernel.config.type_mismatch|app.hosts|environment'], $this->violations(null, ['CHARTA_APP__HOSTS' => '[1]']));
        self::assertSame(['kernel.config.type_mismatch|app.hosts|environment'], $this->violations(null, ['CHARTA_APP__HOSTS' => 'not json']));
        self::assertSame(['kernel.config.type_mismatch|app.hosts|environment'], $this->violations(null, ['CHARTA_APP__HOSTS' => '{"a":"b"}']));
    }

    #[Test]
    public function readsAStringListMapFromTheFileAndTheEnvironment(): void
    {
        self::assertSame([], $this->load(null)->stringListMap('app.chains'));
        self::assertSame(['a' => ['x', 'y']], $this->load('{"app":{"chains":{"a":["x","y"]}}}')->stringListMap('app.chains'));
        self::assertSame([], $this->load('{"app":{"chains":{}}}')->stringListMap('app.chains'));

        $config = $this->load('{"app":{"chains":{"a":["x"]}}}', ['CHARTA_APP__CHAINS' => '{"b":["z"]}']);

        self::assertSame(['b' => ['z']], $config->stringListMap('app.chains'));
        self::assertSame(ConfigSource::Environment, $config->source('app.chains'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badMapProvider(): array
    {
        return [
            'list' => ['["a"]'], 'string' => ['"a"'], 'chain is a string' => ['{"a":"x"}'], 'empty chain' => ['{"a":[]}'],
            'empty key' => ['{"":["x"]}'], 'numeric key' => ['{"1":["x"]}'], 'empty item' => ['{"a":[""]}'], 'item is an int' => ['{"a":[1]}'],
            'chain is an object' => ['{"a":{"b":"c"}}'], 'nested' => ['{"a":[["x"]]}'],
            'too many entries' => ['{' . implode(',', array_map(static fn(int $i): string => '"k' . $i . '":["x"]', range(1, 65))) . '}'],
            'too many items' => ['{"a":[' . implode(',', array_fill(0, 65, '"x"')) . ']}'],
        ];
    }

    #[Test]
    #[DataProvider('badMapProvider')]
    public function rejectsAMalformedStringListMap(string $json): void
    {
        self::assertSame(['kernel.config.type_mismatch|app.chains|environment'], $this->violations(null, ['CHARTA_APP__CHAINS' => $json]));
        self::assertSame(['kernel.config.type_mismatch|app.chains|file'], $this->violations('{"app":{"chains":' . $json . '}}'));
    }

    #[Test]
    public function rejectsANonJsonEnvironmentStringListMap(): void
    {
        self::assertSame(['kernel.config.type_mismatch|app.chains|environment'], $this->violations(null, ['CHARTA_APP__CHAINS' => 'a=x,y']));
    }

    #[Test]
    public function aMapOptionMustNotBeReadAsAList(): void
    {
        $this->expectException(\LogicException::class);

        $this->load('{"app":{"chains":{"a":["x"]}}}')->stringList('app.chains');
    }

    #[Test]
    public function reportsUnknownFileKeysAndIgnoresUnknownEnvironment(): void
    {
        self::assertSame(
            ['kernel.config.unknown_key|database.hots|file', 'kernel.config.unknown_key|other|file'],
            $this->violations('{"database":{"hots":"x"},"other":1}'),
        );
        $config = $this->load(null, ['CHARTA_TEST_PG18_DSN' => 'x', 'CHARTA_UNKNOWN__KEY' => 'y', 'PATH' => '/bin']);
        self::assertSame('localhost', $config->string('database.host'));
    }

    #[Test]
    public function rejectsDottedAndMalformedFileKeys(): void
    {
        self::assertSame(['kernel.config.invalid_key|database.host|file'], $this->violations('{"database.host":"x"}'));
        self::assertSame(['kernel.config.invalid_key|Database|file'], $this->violations('{"Database":{"host":"x"}}'));
    }

    #[Test]
    public function rejectsRootThatIsNotAnObject(): void
    {
        self::assertSame(['kernel.config.not_an_object||file'], $this->violations('[1]'));
        self::assertSame(['kernel.config.not_an_object||file'], $this->violations('"text"'));
    }

    #[Test]
    public function rejectsMissingFile(): void
    {
        $this->expectException(InvalidConfiguration::class);
        (new ConfigLoader())->load($this->schema(), '/nonexistent/charta.json', ['CHARTA_DATABASE__PASSWORD' => 'x']);
    }

    #[Test]
    public function reportsMissingFileCode(): void
    {
        try {
            (new ConfigLoader())->load($this->schema(), '/nonexistent/charta.json', ['CHARTA_DATABASE__PASSWORD' => 'x']);
            self::fail('Exception expected.');
        } catch (InvalidConfiguration $e) {
            self::assertSame(ConfigErrorCode::FileNotFound, $e->violations[0]->code);
        }
    }

    #[Test]
    public function propagatesInvalidJson(): void
    {
        $this->expectException(InvalidJson::class);
        $this->load('{"database": ');
    }

    #[Test]
    public function validatesRequiredEnumAndRange(): void
    {
        self::assertSame(['kernel.config.missing_required|database.password|none'], $this->violations(null, [], false));
        self::assertSame(['kernel.config.not_allowed_value|app.default_locale|file'], $this->violations('{"app":{"default_locale":"fr"}}'));
        self::assertSame(['kernel.config.not_allowed_value|app.default_locale|environment'], $this->violations(null, ['CHARTA_APP__DEFAULT_LOCALE' => 'fr']));
        self::assertSame(['kernel.config.out_of_range|database.port|file'], $this->violations('{"database":{"port":0}}'));
        self::assertSame(['kernel.config.out_of_range|database.port|environment'], $this->violations(null, ['CHARTA_DATABASE__PORT' => '70000']));
    }

    #[Test]
    public function reportsAllViolationsTogether(): void
    {
        $violations = $this->violations(
            '{"database":{"port":"x"},"nope":1}',
            ['CHARTA_APP__DEBUG' => 'maybe', 'CHARTA_APP__DEFAULT_LOCALE' => 'fr'],
            false,
        );

        self::assertEqualsCanonicalizing([
            'kernel.config.type_mismatch|database.port|file',
            'kernel.config.unknown_key|nope|file',
            'kernel.config.type_mismatch|app.debug|environment',
            'kernel.config.not_allowed_value|app.default_locale|environment',
            'kernel.config.missing_required|database.password|none',
        ], $violations);
    }

    #[Test]
    public function neverLeaksValuesInMessagesOrRedactedOutput(): void
    {
        $json = '{"database":{"host":"' . self::MARKER . '-host","port":"' . self::MARKER . '-port","password":"' . self::MARKER . '-pw"},"' . self::MARKER . '":1}';
        try {
            $this->load($json, ['CHARTA_APP__DEFAULT_LOCALE' => self::MARKER . '-locale', 'CHARTA_APP__DEBUG' => self::MARKER . '-bool']);
            self::fail('Exception expected.');
        } catch (InvalidConfiguration $e) {
            self::assertStringNotContainsString(self::MARKER . '-', $e->getMessage());
            self::assertStringContainsString('kernel.config.type_mismatch key=database.port source=file', $e->getMessage());
        }

        $config = $this->load('{"database":{"password":"' . self::MARKER . '-pw","host":"visible"}}', [], false);
        self::assertSame(self::MARKER . '-pw', $config->string('database.password'));
        $redacted = $config->redacted();
        self::assertSame('***', $redacted['database.password']);
        self::assertSame('visible', $redacted['database.host']);
        self::assertStringNotContainsString(self::MARKER, serialize($redacted));
    }

    #[Test]
    public function wrongGetterAndUnknownKeyAreLogicErrors(): void
    {
        $config = $this->load(null);
        foreach ([
            static fn() => $config->int('database.host'),
            static fn() => $config->string('database.port'),
            static fn() => $config->bool('database.host'),
            static fn() => $config->stringList('database.host'),
            static fn() => $config->string('no.such'),
            static fn() => $config->source('no.such'),
        ] as $call) {
            try {
                $call();
                self::fail('LogicException expected.');
            } catch (\LogicException $e) {
                self::assertStringNotContainsString('localhost', $e->getMessage());
            }
        }
    }

    #[Test]
    #[DataProvider('badDefinitionProvider')]
    public function rejectsBadSchemaDefinitions(\Closure $build): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $build();
    }

    /**
     * @return array<string, array{\Closure}>
     */
    public static function badDefinitionProvider(): array
    {
        return [
            'one segment' => [static fn() => new ConfigOption('database', ConfigType::String, 'x')],
            'uppercase' => [static fn() => new ConfigOption('a.B', ConfigType::String, 'x')],
            'digit start' => [static fn() => new ConfigOption('a.1b', ConfigType::String, 'x')],
            'empty segment' => [static fn() => new ConfigOption('a..b', ConfigType::String, 'x')],
            'default type' => [static fn() => new ConfigOption('a.b', ConfigType::Int, 'x')],
            'enum no values' => [static fn() => new ConfigOption('a.b', ConfigType::Enum, null)],
            'enum default not allowed' => [static fn() => new ConfigOption('a.b', ConfigType::Enum, 'z', allowedValues: ['x'])],
            'allowed on string' => [static fn() => new ConfigOption('a.b', ConfigType::String, null, allowedValues: ['x'])],
            'min max on string' => [static fn() => new ConfigOption('a.b', ConfigType::String, null, min: 1)],
            'min above max' => [static fn() => new ConfigOption('a.b', ConfigType::Int, null, min: 5, max: 1)],
            'default out of range' => [static fn() => new ConfigOption('a.b', ConfigType::Int, 9, max: 5)],
            'duplicate' => [static fn() => new ConfigSchema([new ConfigOption('a.b', ConfigType::String), new ConfigOption('a.b', ConfigType::Int)])],
            'prefix' => [static fn() => new ConfigSchema([new ConfigOption('a.b', ConfigType::String), new ConfigOption('a.b.c', ConfigType::String)])],
            'prefix reversed' => [static fn() => new ConfigSchema([new ConfigOption('a.b.c', ConfigType::String), new ConfigOption('a.b', ConfigType::String)])],
        ];
    }
}
