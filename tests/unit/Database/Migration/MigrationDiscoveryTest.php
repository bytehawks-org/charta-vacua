<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Database\Migration;

use ChartaVacua\Database\Migration\MigrationDiscovery;
use ChartaVacua\Database\Migration\MigrationFile;
use ChartaVacua\Database\Migration\MigrationModule;
use ChartaVacua\Database\MigrationErrorCode;
use ChartaVacua\Database\MigrationException;
use ChartaVacua\Tests\Fixtures\Database\MigrationRoot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/database/MigrationRoot.php';

#[CoversClass(MigrationDiscovery::class)]
final class MigrationDiscoveryTest extends TestCase
{
    private MigrationRoot $root;

    protected function setUp(): void
    {
        $this->root = new MigrationRoot();
    }

    protected function tearDown(): void
    {
        $this->root->remove();
    }

    /** @return list<\ChartaVacua\Database\Migration\MigrationFile> */
    private function discover(): array
    {
        return (new MigrationDiscovery())->discover(new MigrationModule('acme/x', $this->root->root));
    }

    private function codeOf(): MigrationErrorCode
    {
        try {
            $this->discover();
        } catch (MigrationException $e) {
            return $e->migrationCode;
        }
        self::fail('Expected MigrationException.');
    }

    #[Test]
    public function aMissingDirectoryGivesNoFiles(): void
    {
        self::assertSame([], (new MigrationDiscovery())->discover(new MigrationModule('acme/x', '/nonexistent-charta-root')));
    }

    #[Test]
    public function filesAreReadInVersionOrderWithChecksum(): void
    {
        $this->root->file('0002_second.sql', 'SELECT 2;');
        $this->root->file('0001_first.sql', 'SELECT 1;');
        $this->root->file('.gitkeep', '');

        $files = $this->discover();

        self::assertSame([1, 2], array_map(static fn(MigrationFile $f): int => $f->version, $files));
        self::assertSame('first', $files[0]->name);
        self::assertSame(hash('sha256', 'SELECT 1;'), $files[0]->checksum);
        self::assertFalse($files[0]->noTransaction);
        self::assertFalse($files[0]->destructive);
    }

    #[Test]
    public function directivesInTheLeadingCommentsAreRead(): void
    {
        $this->root->file('0001_a.sql', "-- charta:no-transaction\n\n-- plain comment\n-- charta:destructive\nSELECT 1;");
        $this->root->file('0002_b.sql', "SELECT 1;\n-- charta:destructive\n");

        $files = $this->discover();

        self::assertTrue($files[0]->noTransaction);
        self::assertTrue($files[0]->destructive);
        self::assertFalse($files[1]->destructive, 'A directive after the first statement is ignored.');
    }

    #[Test]
    public function aVersionGapIsRejected(): void
    {
        $this->root->file('0001_a.sql', 'SELECT 1;');
        $this->root->file('0003_c.sql', 'SELECT 1;');

        self::assertSame(MigrationErrorCode::VersionGap, $this->codeOf());
    }

    #[Test]
    public function versionsMustStartAtOne(): void
    {
        $this->root->file('0002_b.sql', 'SELECT 1;');

        self::assertSame(MigrationErrorCode::VersionGap, $this->codeOf());
    }

    #[Test]
    public function aDuplicateVersionIsRejected(): void
    {
        $this->root->file('0001_a.sql', 'SELECT 1;');
        $this->root->file('0001_b.sql', 'SELECT 1;');

        self::assertSame(MigrationErrorCode::VersionGap, $this->codeOf());
    }

    #[Test]
    public function badNamesAreRejected(): void
    {
        foreach (['001_a.sql', '0001_A.sql', '0001-a.sql', '0001_a.SQL', '0001_.sql', 'notes.txt'] as $name) {
            $root = new MigrationRoot();
            try {
                $root->file($name, 'SELECT 1;');
                try {
                    (new MigrationDiscovery())->discover(new MigrationModule('acme/x', $root->root));
                    self::fail('Expected MigrationException for ' . $name);
                } catch (MigrationException $e) {
                    self::assertSame(MigrationErrorCode::InvalidFileName, $e->migrationCode, $name);
                }
            } finally {
                $root->remove();
            }
        }
    }

    #[Test]
    public function anUnknownDirectiveIsRejected(): void
    {
        $this->root->file('0001_a.sql', "-- charta:no-transction\nSELECT 1;");

        self::assertSame(MigrationErrorCode::InvalidDirective, $this->codeOf());
    }
}
