<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\OpenApi;

use ChartaVacua\Core\Application;
use ChartaVacua\OpenApi\DocumentGenerator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ADR-010 rev. 2, check 5: the committed document equals a fresh generation.
 */
#[CoversNothing]
final class DocumentFreshnessTest extends TestCase
{
    #[Test]
    public function committedDocumentIsByteIdenticalToAFreshGeneration(): void
    {
        $root = dirname(__DIR__, 3);

        $committed = file_get_contents($root . '/docs/api/openapi.json');

        self::assertSame(
            (new DocumentGenerator($root . '/packages', Application::CORE_IDS))->generate(),
            $committed,
            'docs/api/openapi.json is out of date: run `bin/charta openapi:generate`.',
        );
    }
}
