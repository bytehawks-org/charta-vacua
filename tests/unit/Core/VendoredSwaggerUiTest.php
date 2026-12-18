<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The vendored swagger-ui-dist files are unmodified: their SHA-256 equals the table in their README (provenance record).
 * An accidental edit fails the build; an update changes the table in the same change.
 */
#[CoversNothing]
final class VendoredSwaggerUiTest extends TestCase
{
    private const string DIR = __DIR__ . '/../../../packages/core/assets/swagger-ui';

    /**
     * @return array<string, string> file name => SHA-256 from the README table
     */
    private static function recorded(): array
    {
        $readme = (string) file_get_contents(self::DIR . '/README.md');
        preg_match_all('/^\| `([^`]+)` \| `([0-9a-f]{64})` \|$/m', $readme, $matches, PREG_SET_ORDER);
        $hashes = [];
        foreach ($matches as $match) {
            $hashes[$match[1]] = $match[2];
        }

        return $hashes;
    }

    #[Test]
    public function theReadmeRecordsTheFiveFiles(): void
    {
        $names = array_keys(self::recorded());
        sort($names);

        self::assertSame(['LICENSE', 'NOTICE', 'swagger-ui-bundle.js', 'swagger-ui-bundle.js.LICENSE.txt', 'swagger-ui.css'], $names);
    }

    #[Test]
    public function everyVendoredFileMatchesItsRecordedHash(): void
    {
        foreach (self::recorded() as $name => $hash) {
            self::assertFileExists(self::DIR . '/' . $name);
            self::assertSame($hash, hash_file('sha256', self::DIR . '/' . $name), $name);
        }
    }

    #[Test]
    public function theFolderHoldsNoUnrecordedFile(): void
    {
        $listing = scandir(self::DIR);
        self::assertIsArray($listing);
        $files = array_values(array_diff($listing, ['.', '..', 'README.md']));
        sort($files);
        $recorded = array_keys(self::recorded());
        sort($recorded);

        self::assertSame($recorded, $files);
    }
}
