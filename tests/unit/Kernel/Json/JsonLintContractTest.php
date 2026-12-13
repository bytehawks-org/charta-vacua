<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Json;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Seld\JsonLint\DuplicateKeyException;
use Seld\JsonLint\JsonParser;
use Seld\JsonLint\ParsingException;

/**
 * Pins the seld/jsonlint behavior that StrictJsonDecoder depends on.
 * A library upgrade that changes it must fail here first.
 */
final class JsonLintContractTest extends TestCase
{
    #[Test]
    public function duplicateKeyThrowsWithKeyAndLine(): void
    {
        try {
            (new JsonParser())->parse("{\n\"a\": 1,\n\"a\": 2\n}", JsonParser::DETECT_KEY_CONFLICTS);
            self::fail('Expected DuplicateKeyException.');
        } catch (DuplicateKeyException $e) {
            $details = $e->getDetails();
            self::assertSame('a', $details['key']);
            self::assertSame(3, $details['line']);
        }
    }

    #[Test]
    public function syntaxErrorThrowsParsingExceptionWithLine(): void
    {
        try {
            (new JsonParser())->parse("{\n\"a\": 1,\n}", JsonParser::DETECT_KEY_CONFLICTS);
            self::fail('Expected ParsingException.');
        } catch (ParsingException $e) {
            self::assertNotInstanceOf(DuplicateKeyException::class, $e);
            self::assertArrayHasKey('line', $e->getDetails());
        }
    }

    #[Test]
    public function commentErrorHasNoDetailsButMessageCarriesLine(): void
    {
        try {
            (new JsonParser())->parse("{\n\"a\": 1 // c\n}", JsonParser::DETECT_KEY_CONFLICTS);
            self::fail('Expected ParsingException.');
        } catch (ParsingException $e) {
            self::assertMatchesRegularExpression('/ on line (\\d+)\\./', $e->getMessage());
        }
    }

    #[Test]
    public function singleQuoteErrorHasLineInDetails(): void
    {
        try {
            (new JsonParser())->parse("{\n'a': 1\n}", JsonParser::DETECT_KEY_CONFLICTS);
            self::fail('Expected ParsingException.');
        } catch (ParsingException $e) {
            self::assertIsInt($e->getDetails()['line'] ?? null);
        }
    }
}
