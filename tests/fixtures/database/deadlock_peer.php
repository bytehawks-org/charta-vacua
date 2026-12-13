<?php

declare(strict_types=1);

/**
 * Peer process of the deadlock test (tests/fixtures/database/TransactionCases.php).
 *
 * It locks row 2, prints "ready", waits 100 ms, then asks for row 1 (held by the
 * test process) and blocks. The test process asks for row 2: a deadlock. The peer
 * sets a long deadlock_timeout, so the test process detects the deadlock first
 * and becomes the victim. The peer commits after the victim rolled back.
 *
 * Connection data comes from CHARTA_PEER_* environment variables.
 * Exit code 0 on success, 1 on any failure.
 */

$dsn = sprintf(
    'pgsql:host=%s;port=%s;dbname=%s',
    getenv('CHARTA_PEER_HOST'),
    getenv('CHARTA_PEER_PORT'),
    getenv('CHARTA_PEER_DBNAME'),
);

try {
    $pdo = new PDO($dsn, (string) getenv('CHARTA_PEER_USER'), (string) getenv('CHARTA_PEER_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->beginTransaction();
    $pdo->exec("SET LOCAL deadlock_timeout = '30s'");
    $pdo->exec('UPDATE dl SET v = v + 1 WHERE id = 2');
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    usleep(100000);
    $pdo->exec('UPDATE dl SET v = v + 1 WHERE id = 1');
    $pdo->commit();
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . "\n");
    exit(1);
}
