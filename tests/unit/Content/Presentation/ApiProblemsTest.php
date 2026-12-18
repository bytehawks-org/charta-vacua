<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Presentation;

use ChartaVacua\Content\Application\ContentViolation;
use ChartaVacua\Content\Application\ValidationFailedException;
use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Presentation\Http\ApiProblems;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ApiProblems::class)]
final class ApiProblemsTest extends TestCase
{
    /**
     * @return iterable<string, array{ContentErrorCode, int|null}>
     */
    public static function codes(): iterable
    {
        yield 'item not found' => [ContentErrorCode::ItemNotFound, 404];
        yield 'revision not found' => [ContentErrorCode::RevisionNotFound, 404];
        yield 'translation missing' => [ContentErrorCode::TranslationMissing, 404];
        yield 'stale' => [ContentErrorCode::ItemStale, 412];
        yield 'slug conflict' => [ContentErrorCode::SlugConflict, 409];
        yield 'translation exists' => [ContentErrorCode::TranslationExists, 409];
        yield 'invalid limit' => [ContentErrorCode::PaginationInvalidLimit, 400];
        yield 'invalid cursor' => [ContentErrorCode::PaginationInvalidCursor, 400];
        yield 'type unknown' => [ContentErrorCode::TypeUnknown, 422];
        yield 'locale invalid' => [ContentErrorCode::LocaleInvalid, 422];
        yield 'slug empty' => [ContentErrorCode::SlugEmpty, 422];
        yield 'slug invalid' => [ContentErrorCode::SlugInvalid, 422];
        yield 'slug too long' => [ContentErrorCode::SlugTooLong, 422];
        yield 'locale not allowed' => [ContentErrorCode::LocaleNotAllowed, 422];
        yield 'group unknown' => [ContentErrorCode::TranslationGroupUnknown, 422];
        yield 'publish not published' => [ContentErrorCode::PublishNotPublished, 409];
        yield 'publish invalid revision' => [ContentErrorCode::PublishInvalidRevision, 422];
        yield 'validation failed' => [ContentErrorCode::ValidationFailed, 422];
        // A broken type file is a server fault, not a client error.
        yield 'type unreadable' => [ContentErrorCode::TypeUnreadable, null];
        yield 'type invalid definition' => [ContentErrorCode::TypeInvalidDefinition, null];
        yield 'type duplicate' => [ContentErrorCode::TypeDuplicate, null];
    }

    #[Test]
    #[DataProvider('codes')]
    public function everyContentCodeMapsToAStatusOrToAServerFault(ContentErrorCode $code, ?int $status): void
    {
        $problem = ApiProblems::from(new ContentException($code, 'x'));

        self::assertSame($status, $problem?->status);
        if ($problem !== null) {
            self::assertSame($code, $problem->errorCode());
        }
    }

    #[Test]
    public function everyCaseOfTheEnumIsCovered(): void
    {
        $covered = array_map(static fn(array $row): ContentErrorCode => $row[0], iterator_to_array(self::codes(), false));
        $missing = array_filter(ContentErrorCode::cases(), static fn(ContentErrorCode $c): bool => !in_array($c, $covered, true));

        self::assertSame([], array_values($missing), 'A new code needs a status decision in ApiProblems and a row here.');
    }

    #[Test]
    public function otherThrowablesAreNotMapped(): void
    {
        self::assertNull(ApiProblems::from(new \RuntimeException('boom')));
    }

    #[Test]
    public function violationsBecomeFieldErrorsWithSafePointers(): void
    {
        $problem = ApiProblems::from(new ValidationFailedException([
            new ContentViolation('input.required', '/title'),
            new ContentViolation('input.unknown_key', "/bad key\n\x00é"),
            new ContentViolation('input.type', ''),
        ]));

        self::assertNotNull($problem);
        self::assertSame(['/title', '/bad_key____', '/'], array_map(static fn($e): string => $e->field, $problem->errors));
    }
}
