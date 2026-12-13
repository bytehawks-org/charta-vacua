<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Json;

use ChartaVacua\Kernel\Json\InvalidJson;
use ChartaVacua\Kernel\Json\JsonErrorCode;
use ChartaVacua\Kernel\Json\StrictJsonDecoder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(StrictJsonDecoder::class)]
#[CoversClass(InvalidJson::class)]
final class StrictJsonDecoderTest extends TestCase
{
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

    private function expectRejection(string $json, JsonErrorCode $code, ?StrictJsonDecoder $decoder = null): InvalidJson
    {
        try {
            ($decoder ?? new StrictJsonDecoder())->decode($json, 'config/charta.json');
        } catch (InvalidJson $e) {
            self::assertSame($code, $e->errorCode);
            self::assertSame('config/charta.json', $e->sourceName);

            return $e;
        }
        self::fail('Expected InvalidJson.');
    }

    #[Test]
    public function decodesValidDocuments(): void
    {
        $d = new StrictJsonDecoder();
        self::assertSame(['a' => 1], $d->decode('{"a":1}', 's'));
        self::assertSame([1, 2], $d->decode('[1,2]', 's'));
        self::assertSame('x', $d->decode('"x"', 's'));
        self::assertSame(['a' => ['b' => [true, null]]], $d->decode('{"a":{"b":[true,null]}}', 's'));
    }

    #[Test]
    public function keepsBigIntegerAsString(): void
    {
        self::assertSame(['n' => '12345678901234567890'], (new StrictJsonDecoder())->decode('{"n":12345678901234567890}', 's'));
    }

    #[Test]
    public function rejectsRootDuplicateKeyWithLine(): void
    {
        $e = $this->expectRejection("{\n\"name\": 1,\n\"name\": 2\n}", JsonErrorCode::DuplicateKey);
        self::assertSame(3, $e->sourceLine);
        self::assertStringContainsString('"name"', $e->getMessage());
        self::assertStringContainsString('config/charta.json', $e->getMessage());
    }

    #[Test]
    public function rejectsNestedDuplicateKey(): void
    {
        $this->expectRejection('{"a":{"b":{"c":1,"c":2}}}', JsonErrorCode::DuplicateKey);
    }

    #[Test]
    public function allowsSameKeyInDifferentObjects(): void
    {
        self::assertSame(
            [['id' => 1], ['id' => 2], 'x' => ['id' => 3]],
            (new StrictJsonDecoder())->decode('{"0":{"id":1},"1":{"id":2},"x":{"id":3}}', 's'),
        );
    }

    #[Test]
    public function rejectsInvalidUtf8(): void
    {
        $this->expectRejection("{\"a\":\"\xB1\"}", JsonErrorCode::InvalidUtf8);
    }

    #[Test]
    public function rejectsBom(): void
    {
        $this->expectRejection("\xEF\xBB\xBF{\"a\":1}", JsonErrorCode::ByteOrderMark);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function syntaxErrors(): array
    {
        return [
            'trailing comma' => ["{\n\"a\": 1,\n}"],
            'comment' => ["{\n\"a\": 1 // c\n}"],
            'single quotes' => ["{\n'a': 1\n}"],
        ];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('syntaxErrors')]
    public function rejectsSyntaxErrorsWithLine(string $json): void
    {
        $e = $this->expectRejection($json, JsonErrorCode::Syntax);
        self::assertIsInt($e->sourceLine);
        self::assertGreaterThanOrEqual(1, $e->sourceLine);
    }

    #[Test]
    public function rejectsOversizedInput(): void
    {
        $this->expectRejection('{"a":"1234567890"}', JsonErrorCode::TooLarge, new StrictJsonDecoder(maxBytes: 10));
    }

    #[Test]
    public function rejectsTooDeepInput(): void
    {
        $this->expectRejection('[[[1]]]', JsonErrorCode::TooDeep, new StrictJsonDecoder(maxDepth: 3));
        self::assertSame([[[1]]], (new StrictJsonDecoder(maxDepth: 4))->decode('[[[1]]]', 's'));
    }

    #[Test]
    public function rejectsHugeNestingWithoutExhaustingMemory(): void
    {
        $this->expectRejection(str_repeat('[', 200000) . str_repeat(']', 200000), JsonErrorCode::TooDeep);
    }

    #[Test]
    public function decodeFileReadsFile(): void
    {
        $path = $this->tempFile('{"a":1}');
        self::assertSame(['a' => 1], (new StrictJsonDecoder())->decodeFile($path));
    }

    #[Test]
    public function decodeFileReportsMissingFile(): void
    {
        $path = sys_get_temp_dir() . '/charta-missing-' . bin2hex(random_bytes(4)) . '.json';
        try {
            (new StrictJsonDecoder())->decodeFile($path);
            self::fail('Expected InvalidJson.');
        } catch (InvalidJson $e) {
            self::assertSame(JsonErrorCode::Unreadable, $e->errorCode);
            self::assertSame($path, $e->sourceName);
        }
    }

    #[Test]
    public function decodeFileChecksSizeBeforeReading(): void
    {
        $path = $this->tempFile(str_repeat('x', 100));
        try {
            (new StrictJsonDecoder(maxBytes: 10))->decodeFile($path);
            self::fail('Expected InvalidJson.');
        } catch (InvalidJson $e) {
            // 100 bytes of "x" is not valid JSON: TooLarge proves the size check ran first.
            self::assertSame(JsonErrorCode::TooLarge, $e->errorCode);
        }
    }

    #[Test]
    public function messagesNeverContainValues(): void
    {
        $marker = 'SECRET_MARKER_7f3a';
        $inputs = [
            "{\"a\":\"$marker\",\"a\":1}",
            "{\"a\":\"$marker\",}",
            "{\"a\":\"$marker\" \xB1}",
            "\xEF\xBB\xBF{\"a\":\"$marker\"}",
            "[[[\"$marker\"]]]",
        ];
        foreach ($inputs as $json) {
            try {
                (new StrictJsonDecoder(maxDepth: 2))->decode($json, 's');
                self::fail('Expected InvalidJson.');
            } catch (InvalidJson $e) {
                self::assertStringNotContainsString($marker, $e->getMessage());
            }
        }
        try {
            (new StrictJsonDecoder(maxBytes: 5))->decode("\"$marker\"", 's');
            self::fail('Expected InvalidJson.');
        } catch (InvalidJson $e) {
            self::assertStringNotContainsString($marker, $e->getMessage());
        }
    }

    #[Test]
    public function rejectsNonPositiveLimits(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new StrictJsonDecoder(maxBytes: 0);
    }

    #[Test]
    public function rejectsNonPositiveDepth(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new StrictJsonDecoder(maxDepth: 0);
    }

    private function tempFile(string $content): string
    {
        $path = sys_get_temp_dir() . '/charta-json-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }
}
