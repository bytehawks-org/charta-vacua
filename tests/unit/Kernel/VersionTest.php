<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel;

use ChartaVacua\Kernel\Version;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Version::class)]
final class VersionTest extends TestCase
{
    #[Test]
    public function versionIsSemanticVersion(): void
    {
        // Official SemVer 2.0.0 regular expression, adapted to allow a pre-release suffix.
        $semver = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$/';

        self::assertMatchesRegularExpression($semver, Version::VALUE);
    }
}
