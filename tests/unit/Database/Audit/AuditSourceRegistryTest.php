<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Database\Audit;

use ChartaVacua\Database\Audit\AuditQuery;
use ChartaVacua\Database\Audit\AuditSource;
use ChartaVacua\Database\Audit\AuditSourceRegistry;
use ChartaVacua\Database\Audit\TableAuditSource;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Kernel\Registry\RegistrySet;
use ChartaVacua\Tests\Fixtures\Database\RecordingConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/database/RecordingConnection.php';

#[CoversClass(AuditSourceRegistry::class)]
#[CoversClass(TableAuditSource::class)]
#[CoversClass(AuditQuery::class)]
final class AuditSourceRegistryTest extends TestCase
{
    private static function source(string $owner): AuditSource
    {
        return new TableAuditSource($owner, 'cv_identity_audit', static fn() => new RecordingConnection());
    }

    #[Test]
    public function aFrozenRegistryYieldsOneSourcePerOwnerAndReportsBadOnes(): void
    {
        $registries = new RegistrySet();
        AuditSourceRegistry::define($registries);
        $registries->addAll('charta/identity', [new \ChartaVacua\Kernel\Registry\Contribution(AuditSourceRegistry::REGISTRY, 'a', self::source('charta/identity'))]);
        $registries->addAll('charta/other', [
            new \ChartaVacua\Kernel\Registry\Contribution(AuditSourceRegistry::REGISTRY, 'b', 'not a source'),
            new \ChartaVacua\Kernel\Registry\Contribution(AuditSourceRegistry::REGISTRY, 'c', self::source('charta/identity')),
            new \ChartaVacua\Kernel\Registry\Contribution(AuditSourceRegistry::REGISTRY, 'd', self::source('charta/other')),
        ]);
        $rejected = [];

        $registry = AuditSourceRegistry::build($registries, static function (string $key, string $reason) use (&$rejected): void {
            $rejected[$key] = $reason;
        });

        self::assertSame(['charta/identity', 'charta/other'], array_keys($registry->sources()));
        self::assertSame(['charta/other:b' => 'invalid', 'charta/other:c' => 'duplicate'], $rejected);
    }

    #[Test]
    public function theTableSourceBuildsOneParameterizedSelectWithTheFilters(): void
    {
        $connection = new RecordingConnection();
        $source = new TableAuditSource('charta/identity', 'cv_identity_audit', static fn() => $connection);
        $actor = Uuid::generate();

        $source->page(new AuditQuery(
            11,
            \ChartaVacua\Database\Audit\AuditCursor::decode((new \ChartaVacua\Database\Audit\AuditCursor(new \DateTimeImmutable('2026-12-18T10:00:00+00:00'), Uuid::generate()))->encode()),
            $actor,
            'user',
            'u-1',
            "identity.auth.login'; --",
            new \DateTimeImmutable('2026-12-01T00:00:00+00:00'),
            new \DateTimeImmutable('2026-12-31T00:00:00+00:00'),
        ));

        $sql = $connection->statements[0]['sql'];
        self::assertStringContainsString('FROM "cv_identity_audit"', $sql);
        self::assertStringContainsString('ORDER BY occurred_at DESC, id DESC LIMIT :limit', $sql);
        self::assertStringContainsString('(occurred_at, id) < (', $sql);
        self::assertStringNotContainsString('DROP', $sql);
        self::assertStringNotContainsString('u-1', $sql);
        self::assertSame(11, $connection->statements[0]['params']['limit']);
        self::assertSame("identity.auth.login'; --", $connection->statements[0]['params']['action']);
    }

    #[Test]
    public function aSourceRefusesATableThatIsNotAnAuditTable(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new TableAuditSource('charta/identity', 'cv_identity_user', static fn() => new RecordingConnection());
    }

    #[Test]
    public function aQueryNeedsAPositiveLimitAndAResourceTypeForAResourceId(): void
    {
        try {
            new AuditQuery(0);
            self::fail('A zero limit must be refused.');
        } catch (\InvalidArgumentException) {
            $this->expectException(\InvalidArgumentException::class);
            new AuditQuery(5, resourceId: 'x');
        }
    }
}
