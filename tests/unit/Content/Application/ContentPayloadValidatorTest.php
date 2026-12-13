<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Application;

use ChartaVacua\Content\Application\ContentPayloadValidator;
use ChartaVacua\Content\Application\ValidationFailedException;
use ChartaVacua\Content\Document\DocumentHasher;
use ChartaVacua\Content\Document\DocumentNormalizer;
use ChartaVacua\Content\Document\DocumentValidator;
use ChartaVacua\Content\Document\TypeRegistry;
use ChartaVacua\Content\Domain\Type\ContentTypeDefinition;
use ChartaVacua\Tests\Fixtures\Content\ContentKit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/content/ContentKit.php';

#[CoversClass(ContentPayloadValidator::class)]
final class ContentPayloadValidatorTest extends TestCase
{
    private const string ID1 = '0193b6d2-7c1e-7a4b-9f1e-2d3c4b5a6f70';
    private const string ID2 = '0193b6d2-7c1e-7a4b-9f1e-2d3c4b5a6f71';

    private static function validator(): ContentPayloadValidator
    {
        $registry = TypeRegistry::core();

        return new ContentPayloadValidator(new DocumentValidator($registry), new DocumentNormalizer($registry), $registry);
    }

    private static function type(): ContentTypeDefinition
    {
        $type = ContentKit::types()->get('core/article');
        self::assertNotNull($type);

        return $type;
    }

    /**
     * @param array<array-key, mixed> $fields
     * @param array<array-key, mixed> $document
     *
     * @return array<string, string> pointer => code
     */
    private static function violations(array $fields, array $document): array
    {
        try {
            self::validator()->validate(self::type(), $fields, $document);
        } catch (ValidationFailedException $e) {
            $map = [];
            foreach ($e->violations as $violation) {
                $map[$violation->pointer] = $violation->code;
            }

            return $map;
        }

        return [];
    }

    #[Test]
    public function aValidPayloadIsNormalizedAndHashed(): void
    {
        $document = ['format' => 'charta.content', 'version' => 1, 'blocks' => [
            ['id' => self::ID1, 'type' => 'core/paragraph', 'v' => 1, 'attrs' => [], 'text' => [['t' => "e\u{0301}"]]],
        ]];

        $payload = self::validator()->validate(self::type(), ['summary' => 's'], $document);

        self::assertSame("\u{00E9}", ContentKit::at($payload->document, 'blocks', 0, 'text', 0, 't'));
        self::assertSame(DocumentHasher::hash($payload->document), $payload->documentHash);
        self::assertSame(['summary' => 's'], $payload->fields);
    }

    #[Test]
    public function theHashDoesNotDependOnTheKeyOrderOfTheInput(): void
    {
        $a = ['format' => 'charta.content', 'version' => 1, 'blocks' => [['id' => self::ID1, 'type' => 'core/paragraph', 'v' => 1, 'attrs' => [], 'text' => []]]];
        $b = ['blocks' => [['text' => [], 'attrs' => [], 'v' => 1, 'type' => 'core/paragraph', 'id' => self::ID1]], 'version' => 1, 'format' => 'charta.content'];

        self::assertSame(
            self::validator()->validate(self::type(), [], $a)->documentHash,
            self::validator()->validate(self::type(), [], $b)->documentHash,
        );
    }

    #[Test]
    public function fieldAndDocumentViolationsAreCollectedTogetherWithPrefixedPointers(): void
    {
        $document = ['format' => 'charta.content', 'version' => 1, 'blocks' => [['id' => 'bad', 'type' => 'core/paragraph', 'v' => 1, 'attrs' => [], 'text' => []]]];

        $found = self::violations(['summary' => 5, 'missing-field' => 'x'], $document);

        self::assertSame('field.type', $found['/fields/summary'] ?? null);
        self::assertSame('field.unknown', $found['/fields/missing-field'] ?? null);
        self::assertSame('document.block.invalid_id', $found['/document/blocks/0/id'] ?? null);
    }

    #[Test]
    public function aKnownBlockThatTheTypeDoesNotListIsRejectedButAnUnknownBlockIsKept(): void
    {
        $document = ['format' => 'charta.content', 'version' => 1, 'blocks' => [
            ['id' => self::ID1, 'type' => 'core/list-item', 'v' => 1, 'attrs' => [], 'text' => []],
            ['id' => self::ID2, 'type' => 'acme/widget', 'v' => 1, 'attrs' => []],
        ]];

        $found = self::violations([], $document);

        self::assertSame(['/document/blocks/0/type' => 'document.block.not_allowed_in_type'], $found);
    }

    #[Test]
    public function aNulCharacterIsReportedInFieldsAndDocumentAndNeverStored(): void
    {
        $document = ['format' => 'charta.content', 'version' => 1, 'blocks' => [['id' => self::ID1, 'type' => 'core/paragraph', 'v' => 1, 'attrs' => [], 'text' => [['t' => "a\0b"]]]]];

        $found = self::violations(['summary' => "a\0"], $document);

        self::assertSame('input.format', $found['/fields/summary'] ?? null);
        self::assertSame('input.format', $found['/document/blocks/0/text/0/t'] ?? null);
    }

    #[Test]
    public function noViolationCarriesASubmittedValue(): void
    {
        try {
            self::validator()->validate(self::type(), ['summary' => 'secret-text-value', 'x' => 'secret-other'], ['format' => 'nope']);
            self::fail('A validation failure was expected.');
        } catch (ValidationFailedException $e) {
            self::assertStringNotContainsString('secret', serialize($e->violations));
        }
    }
}
