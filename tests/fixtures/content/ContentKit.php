<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Content;

use ChartaVacua\Content\Application\ContentPayloadValidator;
use ChartaVacua\Content\Application\ContentRequestParser;
use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\Application\CreateContent;
use ChartaVacua\Content\Application\DeleteContent;
use ChartaVacua\Content\Application\GetContent;
use ChartaVacua\Content\Application\GetRevision;
use ChartaVacua\Content\Application\ListContents;
use ChartaVacua\Content\Application\ListContentTypes;
use ChartaVacua\Content\Application\ListRevisions;
use ChartaVacua\Content\Application\ReviseContent;
use ChartaVacua\Content\ContentModule;
use ChartaVacua\Content\Document\DocumentNormalizer;
use ChartaVacua\Content\Document\DocumentValidator;
use ChartaVacua\Content\Document\TypeRegistry;
use ChartaVacua\Content\Domain\Locale\ContentLocale;
use ChartaVacua\Content\Domain\Locale\LocalePolicy;
use ChartaVacua\Content\Domain\Type\ContentTypeRegistry;
use ChartaVacua\Content\Infrastructure\Persistence\PgRepositoryFactory;
use ChartaVacua\Content\Infrastructure\Type\ContentTypeLoader;
use ChartaVacua\Database\TransactionalConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;

/**
 * Builds the content use cases for tests, with the real PostgreSQL repositories,
 * the shipped content types and the locales `en` (default) and `it`.
 */
final class ContentKit
{
    public static function types(): ContentTypeRegistry
    {
        $loader = new ContentTypeLoader(TypeRegistry::core(), ContentModule::OWNER, ContentModule::CORE_TYPE_PREFIX);

        return $loader->loadDirectory(dirname(__DIR__, 3) . '/packages/content/content-types');
    }

    public static function policy(): LocalePolicy
    {
        $en = ContentLocale::fromString('en');

        return new LocalePolicy([$en, ContentLocale::fromString('it')], $en);
    }

    public static function useCases(TransactionalConnection $connection, ?ContentTypeRegistry $types = null): ContentUseCases
    {
        $types ??= self::types();
        $documents = TypeRegistry::core();
        $validator = new ContentPayloadValidator(new DocumentValidator($documents), new DocumentNormalizer($documents), $documents);
        $transactions = new TransactionManager($connection);
        $repositories = new PgRepositoryFactory();

        return new ContentUseCases(
            new ContentRequestParser(),
            new ListContentTypes($types),
            new CreateContent($transactions, $repositories, $types, self::policy(), $validator),
            new ReviseContent($transactions, $repositories, $types, $validator),
            new GetContent($transactions, $repositories),
            new ListContents($transactions, $repositories),
            new ListRevisions($transactions, $repositories),
            new GetRevision($transactions, $repositories),
            new DeleteContent($transactions, $repositories),
        );
    }

    /**
     * A valid document with one paragraph.
     *
     * @return array{format: string, version: int, blocks: list<array<string, mixed>>}
     */
    public static function document(string $text = 'Hello'): array
    {
        return [
            'format' => 'charta.content',
            'version' => 1,
            'blocks' => [['id' => Uuid::generate()->toString(), 'type' => 'core/paragraph', 'v' => 1, 'attrs' => [], 'text' => [['t' => $text]]]],
        ];
    }

    /**
     * A valid create body; the slug is unique per call unless given.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function createBody(array $overrides = []): array
    {
        return [...[
            'type' => 'core/article',
            'locale' => 'en',
            'slug' => 's-' . bin2hex(random_bytes(6)),
            'title' => 'A title',
            'fields' => ['summary' => 'Short'],
            'document' => self::document(),
        ], ...$overrides];
    }

    /**
     * Reads a nested value by path; null when a step is missing.
     */
    public static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $step) {
            if (!is_array($value) || !array_key_exists($step, $value)) {
                return null;
            }
            $value = $value[$step];
        }

        return $value;
    }
}
