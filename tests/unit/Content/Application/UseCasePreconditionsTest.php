<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Application;

use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\Application\ListContents;
use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Pagination\PageRequest;
use ChartaVacua\Database\DatabaseErrorCode;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\TransactionalConnection;
use ChartaVacua\Tests\Fixtures\Content\ContentKit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/content/ContentKit.php';

/**
 * Checks that run before a use case opens a transaction. The connection here
 * fails on any use, so a test proves that the check needs no database. The
 * behaviour with PostgreSQL is in tests/integration/Content.
 */
#[CoversClass(ContentUseCases::class)]
#[CoversClass(ListContents::class)]
final class UseCasePreconditionsTest extends TestCase
{
    private static function untouchable(): TransactionalConnection
    {
        return new class implements TransactionalConnection {
            public function execute(string $sql, array $params = []): int
            {
                throw new DatabaseException(DatabaseErrorCode::QueryFailed, 'unexpected');
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                throw new DatabaseException(DatabaseErrorCode::QueryFailed, 'unexpected');
            }

            public function fetchOne(string $sql, array $params = []): ?array
            {
                throw new DatabaseException(DatabaseErrorCode::QueryFailed, 'unexpected');
            }

            public function begin(): void
            {
                throw new DatabaseException(DatabaseErrorCode::QueryFailed, 'unexpected');
            }

            public function commit(): void {}

            public function rollBack(): void {}

            public function inTransaction(): bool
            {
                return false;
            }
        };
    }

    /**
     * @param array<string, mixed> $override
     */
    private static function codeOfCreate(array $override): ContentErrorCode
    {
        $u = ContentKit::useCases(self::untouchable());
        try {
            $u->create->execute(ContentKit::operator(), $u->parser->parseCreate(ContentKit::createBody($override)));
        } catch (ContentException $e) {
            return $e->contentCode;
        }
        self::fail('An error was expected.');
    }

    #[Test]
    public function createChecksTypeLocaleAndSlugBeforeItOpensATransaction(): void
    {
        self::assertSame(ContentErrorCode::TypeUnknown, self::codeOfCreate(['type' => 'core/other']));
        self::assertSame(ContentErrorCode::LocaleNotAllowed, self::codeOfCreate(['locale' => 'de']));
        self::assertSame(ContentErrorCode::LocaleInvalid, self::codeOfCreate(['locale' => 'e']));
        self::assertSame(ContentErrorCode::SlugInvalid, self::codeOfCreate(['slug' => 'UPPER']));
        self::assertSame(ContentErrorCode::SlugTooLong, self::codeOfCreate(['slug' => str_repeat('a', 201)]));
    }

    #[Test]
    public function aBadListCursorIsRejectedBeforeTheDatabaseIsUsed(): void
    {
        $u = ContentKit::useCases(self::untouchable());

        try {
            $u->list->execute(ContentKit::operator(), PageRequest::of(null, PageRequest::encode('not-a-uuid')));
            self::fail('An error was expected.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::PaginationInvalidCursor, $e->contentCode);
        }
        try {
            $u->listRevisions->execute(ContentKit::operator(), \ChartaVacua\Database\Uuid::generate(), PageRequest::of(null, PageRequest::encode('0')));
            self::fail('An error was expected.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::PaginationInvalidCursor, $e->contentCode);
        }
    }

    #[Test]
    public function listContentTypesNeedsNoConnection(): void
    {
        $u = ContentKit::useCases(self::untouchable());

        self::assertSame(['core/article', 'core/page'], array_map(static fn($t): string => $t->id, $u->listTypes->execute(ContentKit::operator())));
    }
}
