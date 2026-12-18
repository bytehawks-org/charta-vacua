<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Presentation;

use ChartaVacua\Content\Presentation\Http\RequestSchemaValidator;
use ChartaVacua\OpenApi\DocumentGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequestSchemaValidator::class)]
final class RequestSchemaValidatorTest extends TestCase
{
    private static function validator(): RequestSchemaValidator
    {
        // The same assembly as the runtime: module fragments, no file under docs/.
        $generator = new DocumentGenerator(dirname(__DIR__, 4) . '/packages', \ChartaVacua\Core\Application::CORE_IDS);

        return new RequestSchemaValidator($generator->assemble(...));
    }

    /**
     * @return list<string> `<pointer> <code>` lines
     */
    private static function lines(string $json, string $schema): array
    {
        $lines = [];
        foreach (self::validator()->violations(json_decode($json, false, 512, JSON_THROW_ON_ERROR), $schema) as $violation) {
            $lines[] = $violation->pointer . ' ' . $violation->code;
        }
        sort($lines);

        return $lines;
    }

    private const string DOCUMENT = '{"format":"charta.content","version":1,"blocks":[]}';

    #[Test]
    public function aValidBodyHasNoViolation(): void
    {
        self::assertSame([], self::lines('{"type":"core/page","locale":"en","title":"T","document":' . self::DOCUMENT . '}', 'ContentCreateRequest'));
        self::assertSame([], self::lines('{"title":"T","fields":{},"document":' . self::DOCUMENT . '}', 'RevisionCreateRequest'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function badBodies(): iterable
    {
        yield 'not an object' => ['[]', 'RevisionCreateRequest', ' input.type'];
        yield 'missing members' => ['{}', 'RevisionCreateRequest', '/document input.required|/title input.required'];
        yield 'unknown member' => ['{"title":"T","document":' . self::DOCUMENT . ',"bogus":1}', 'RevisionCreateRequest', '/bogus input.unknown_key'];
        yield 'wrong type' => ['{"title":5,"document":' . self::DOCUMENT . '}', 'RevisionCreateRequest', '/title input.type'];
        yield 'empty title' => ['{"title":"","document":' . self::DOCUMENT . '}', 'RevisionCreateRequest', '/title input.empty'];
        yield 'long title' => ['{"title":"' . str_repeat('x', 501) . '","document":' . self::DOCUMENT . '}', 'RevisionCreateRequest', '/title input.too_long'];
        yield 'document is a list' => ['{"title":"T","document":[]}', 'RevisionCreateRequest', '/document input.type'];
        yield 'document envelope' => ['{"title":"T","document":{"format":"x","version":2,"blocks":{}}}', 'RevisionCreateRequest', '/document/blocks input.type|/document/format input.format|/document/version input.format'];
        yield 'fields is a list' => ['{"title":"T","fields":[],"document":' . self::DOCUMENT . '}', 'RevisionCreateRequest', '/fields input.type'];
        yield 'bad group id' => ['{"type":"t","locale":"en","title":"T","document":' . self::DOCUMENT . ',"translationGroupId":"nope"}', 'ContentCreateRequest', '/translationGroupId input.format'];
        yield 'pointer escapes' => ['{"title":"T","document":' . self::DOCUMENT . ',"a/b~c":1}', 'RevisionCreateRequest', '/a~1b~0c input.unknown_key'];
    }

    /**
     * @param string $expected violations joined with `|`
     */
    #[Test]
    #[DataProvider('badBodies')]
    public function aBadBodyGivesPointersAndStableCodes(string $json, string $schema, string $expected): void
    {
        self::assertSame(explode('|', $expected), self::lines($json, $schema));
    }

    #[Test]
    public function aViolationNeverHoldsTheSubmittedValue(): void
    {
        $violations = self::validator()->violations(json_decode('{"title":777,"document":' . self::DOCUMENT . ',"secret-key-value":"hunter2"}', false), 'RevisionCreateRequest');

        self::assertNotSame([], $violations);
        self::assertStringNotContainsString('hunter2', json_encode($violations, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('777', json_encode($violations, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aFailingDocumentProviderIsAServerFault(): void
    {
        $this->expectException(\RuntimeException::class);

        (new RequestSchemaValidator(static fn(): string => throw new \RuntimeException('no document')))->violations(new \stdClass(), 'RevisionCreateRequest');
    }

    #[Test]
    public function theDocumentIsBuiltOnceAndOnlyOnFirstUse(): void
    {
        $calls = new \ArrayObject();
        $generator = new DocumentGenerator(dirname(__DIR__, 4) . '/packages', \ChartaVacua\Core\Application::CORE_IDS);
        $validator = new RequestSchemaValidator(static function () use ($calls, $generator): string {
            $calls->append(1);

            return $generator->assemble();
        });
        self::assertCount(0, $calls);

        $validator->violations(new \stdClass(), 'RevisionCreateRequest');
        $validator->violations(new \stdClass(), 'RevisionCreateRequest');

        self::assertCount(1, $calls);
    }

    #[Test]
    public function anUnknownSchemaNameIsAServerFault(): void
    {
        $this->expectException(\Throwable::class);

        self::validator()->violations(new \stdClass(), 'NoSuchSchema');
    }
}
