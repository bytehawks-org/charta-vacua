<?php

declare(strict_types=1);

/**
 * Peer process of the concurrent migrator test (tests/fixtures/database/MigratorCases.php).
 *
 * It runs a real Migrator on the module root given in CHARTA_PEER_ROOT. The
 * migration of that root sleeps, so the peer holds the advisory lock for a
 * while. It prints "ready" just before it starts. Connection data comes from
 * CHARTA_PEER_* environment variables. Exit code 0 on success, 1 on failure.
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use ChartaVacua\Database\DatabaseSettings;
use ChartaVacua\Database\Migration\MigrationModule;
use ChartaVacua\Database\Migration\Migrator;
use ChartaVacua\Database\PdoConnection;

try {
    $settings = new DatabaseSettings(
        (string) getenv('CHARTA_PEER_HOST'),
        (int) getenv('CHARTA_PEER_PORT'),
        (string) getenv('CHARTA_PEER_DBNAME'),
        (string) getenv('CHARTA_PEER_USER'),
        (string) getenv('CHARTA_PEER_PASSWORD'),
        'prefer',
        '',
        '',
        0,
    );
    $migrator = new Migrator(new PdoConnection($settings), [new MigrationModule('acme/peer', (string) getenv('CHARTA_PEER_ROOT'))]);
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    $migrator->migrate();
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . "\n");
    exit(1);
}
