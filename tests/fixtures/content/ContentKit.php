<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Content;

use ChartaVacua\Content\Application\ContentAccess;
use ChartaVacua\Content\Application\ContentAudit;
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
use ChartaVacua\Content\Application\PreviewContent;
use ChartaVacua\Content\Application\PublishContent;
use ChartaVacua\Content\Application\UnpublishContent;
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
use ChartaVacua\Identity\Application\StoredPermissionGrants;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\Authorizer;
use ChartaVacua\Identity\Authz\PermissionDefinition;
use ChartaVacua\Identity\Authz\PermissionRegistry;
use ChartaVacua\Identity\Authz\RbacAuthorizer;
use ChartaVacua\Identity\Infrastructure\Persistence\PgRepositoryFactory as IdentityRepositoryFactory;
use ChartaVacua\Kernel\Clock\SystemClock;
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

    /** The operator principal of the CLI: holds every active permission, stores NULL as actor. */
    public static function operator(): Principal
    {
        return Principal::operator();
    }

    /**
     * The nine permissions of ADR-027 section 3, as the content module registers them.
     */
    public static function permissions(): PermissionRegistry
    {
        $definitions = [];
        foreach (['content.item.read', 'content.draft.read', 'content.draft.read_own', 'content.item.create', 'content.item.update', 'content.item.update_own', 'content.item.delete', 'content.item.delete_own', 'content.item.publish'] as $permission) {
            $definitions[] = new PermissionDefinition($permission, ContentModule::OWNER, 'content.permission.label.item_read');
        }

        return PermissionRegistry::of($definitions);
    }

    /** The default-deny RBAC authorizer over the roles stored in the database of the connection. */
    public static function authorizer(TransactionalConnection $connection): Authorizer
    {
        return new RbacAuthorizer(self::permissions(), new StoredPermissionGrants(new TransactionManager($connection), new IdentityRepositoryFactory()));
    }

    public static function useCases(TransactionalConnection $connection, ?ContentTypeRegistry $types = null, ?Authorizer $authorizer = null): ContentUseCases
    {
        $types ??= self::types();
        $documents = TypeRegistry::core();
        $validator = new ContentPayloadValidator(new DocumentValidator($documents), new DocumentNormalizer($documents), $documents);
        $transactions = new TransactionManager($connection);
        $repositories = new PgRepositoryFactory();
        $audit = new ContentAudit($transactions, new SystemClock(), static fn(): ?string => null);
        $access = new ContentAccess($authorizer ?? self::authorizer($connection), $audit);

        return new ContentUseCases(
            new ContentRequestParser(),
            new ListContentTypes($types, $access),
            new CreateContent($transactions, $repositories, $types, self::policy(), $validator, $access, $audit),
            new ReviseContent($transactions, $repositories, $types, $validator, $access, $audit),
            new GetContent($transactions, $repositories, $access),
            new ListContents($transactions, $repositories, $access),
            new ListRevisions($transactions, $repositories, $access),
            new GetRevision($transactions, $repositories, $access),
            new DeleteContent($transactions, $repositories, $access, $audit),
            new PublishContent($transactions, $repositories, $access, $audit),
            new UnpublishContent($transactions, $repositories, $access, $audit),
            new PreviewContent($transactions, $repositories, $access),
            $access,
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
