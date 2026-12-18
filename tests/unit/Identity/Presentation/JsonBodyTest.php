<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Presentation;

use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Identity\Presentation\Http\JsonBody;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(JsonBody::class)]
final class JsonBodyTest extends TestCase
{
    private static function request(string $body, string $type = 'application/json'): ServerRequest
    {
        return new ServerRequest('POST', '/x', ['Content-Type' => $type], $body);
    }

    private static function problem(string $body, string $type = 'application/json'): HttpProblem
    {
        try {
            JsonBody::strings(self::request($body, $type), ['a', 'b']);
        } catch (HttpProblem $e) {
            return $e;
        }
        self::fail('No problem thrown.');
    }

    #[Test]
    public function stringsAreReturnedByKey(): void
    {
        self::assertSame(['a' => 'x', 'b' => 'y'], JsonBody::strings(self::request('{"a":"x","b":"y"}', 'application/json; charset=utf-8'), ['a', 'b']));
    }

    #[Test]
    public function aWrongContentTypeIs415(): void
    {
        self::assertSame(415, self::problem('{}', 'text/plain')->status);
    }

    #[Test]
    public function invalidJsonAndDuplicateKeysAre400(): void
    {
        self::assertSame(400, self::problem('{"a":')->status);
        self::assertSame(400, self::problem('{"a":"x","a":"y","b":"z"}')->status);
    }

    #[Test]
    public function aNonObjectBodyIs422(): void
    {
        self::assertSame(422, self::problem('["a","b"]')->status);
        self::assertSame(422, self::problem('"text"')->status);
    }

    #[Test]
    public function missingWrongTypeAndUnknownKeysAreFieldErrors(): void
    {
        $problem = self::problem('{"a":1,"z":"q"}');

        self::assertSame(422, $problem->status);
        $pairs = array_map(static fn($e): string => $e->field . ' ' . (is_string($e->code) ? $e->code : $e->code->value), $problem->errors);
        sort($pairs);
        self::assertSame(['/a input.type', '/b input.required', '/z input.unknown'], $pairs);
    }

    #[Test]
    public function aHostileKeyNameIsSanitizedInTheErrorPointer(): void
    {
        $problem = self::problem('{"a":"x","b":"y","<script>":"z"}');

        self::assertSame('/_script_', $problem->errors[0]->field);
    }
}
