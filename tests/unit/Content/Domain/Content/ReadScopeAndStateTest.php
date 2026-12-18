<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Domain\Content;

use ChartaVacua\Content\Application\ContentAccess;
use ChartaVacua\Content\Domain\Content\ContentItem;
use ChartaVacua\Content\Domain\Content\ItemState;
use ChartaVacua\Content\Domain\Content\ReadScope;
use ChartaVacua\Content\Domain\Locale\ContentLocale;
use ChartaVacua\Content\Domain\Slug\Slug;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReadScope::class)]
#[CoversClass(ContentItem::class)]
#[CoversClass(ContentAccess::class)]
final class ReadScopeAndStateTest extends TestCase
{
    private static function item(?Uuid $current, ?Uuid $published, ?Uuid $owner = null, bool $everPublished = false): ContentItem
    {
        $now = new \DateTimeImmutable('2026-12-18T10:00:00Z');

        return new ContentItem(
            Uuid::generate(),
            Uuid::generate(),
            'core/article',
            ContentLocale::fromString('en'),
            Slug::fromString('a-slug'),
            $current,
            $published,
            0,
            $now,
            $now,
            $published === null ? null : $now,
            null,
            $everPublished || $published !== null ? $now : null,
            $owner,
        );
    }

    #[Test]
    public function theStateIsDerivedFromThePointers(): void
    {
        $r1 = Uuid::generate();
        $r2 = Uuid::generate();

        self::assertSame(ItemState::Draft, self::item($r1, null)->state());
        self::assertSame(ItemState::Published, self::item($r1, $r1)->state());
        self::assertSame(ItemState::PublishedWithChanges, self::item($r2, $r1)->state());
    }

    #[Test]
    public function wasPublishedSurvivesAnUnpublish(): void
    {
        self::assertFalse(self::item(Uuid::generate(), null)->wasPublished());
        self::assertTrue(self::item(Uuid::generate(), null, everPublished: true)->wasPublished());
    }

    #[Test]
    public function eachScopeSeesWhatTheAdrSays(): void
    {
        $me = Uuid::generate();
        $other = Uuid::generate();
        $r = Uuid::generate();
        $ownDraft = self::item($r, null, $me);
        $foreignDraft = self::item($r, null, $other);
        $foreignLive = self::item($r, $r, $other);
        $ownerless = self::item($r, null, null);

        $table = [
            'drafts' => [ReadScope::drafts(), [true, true, true, true]],
            'published' => [ReadScope::published(), [false, false, true, false]],
            'publishedAndOwn' => [ReadScope::publishedAndOwn($me), [true, false, true, false]],
            'ownOnly' => [ReadScope::ownOnly($me), [true, false, false, false]],
            'none' => [ReadScope::none(), [false, false, false, false]],
        ];
        foreach ($table as $name => [$scope, $expected]) {
            self::assertSame($expected, [$scope->sees($ownDraft), $scope->sees($foreignDraft), $scope->sees($foreignLive), $scope->sees($ownerless)], $name);
        }
        self::assertTrue(ReadScope::none()->isEmpty());
        self::assertFalse(ReadScope::ownOnly($me)->isEmpty());
        self::assertFalse(ReadScope::published()->seesDraft($foreignLive), 'A published reader sees no draft state.');
        self::assertTrue(ReadScope::publishedAndOwn($me)->seesDraft($ownDraft));
    }

    #[Test]
    public function theOperatorIsNeverStoredAsAUser(): void
    {
        self::assertNull(ContentAccess::userUuid(Principal::operator()));
    }
}
