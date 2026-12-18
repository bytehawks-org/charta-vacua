<?php

declare(strict_types=1);

/**
 * Peer process of the TOTP replay test (tests/fixtures/identity/IdentityMfaCases.php).
 *
 * It calls `TotpRepository::advanceStep()` in its own transaction on its own connection, and prints "1"
 * (the step was accepted) or "0" (rejected). While the test process holds an uncommitted advance of the same
 * enrolment, this call blocks on the row lock; after the commit it must see the new step and print "0".
 *
 * Arguments: user ID, step. Connection data comes from the CHARTA_DATABASE__* environment variables.
 * Exit code 0 on success, 1 on any failure.
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use ChartaVacua\Database\DatabaseSettings;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\Infrastructure\Persistence\PgTotpRepository;

try {
    $userId = UserId::tryFromString(($argv[1] ?? ''));
    $step = (int) ($argv[2] ?? -1);
    if ($userId === null || $step < 0) {
        throw new InvalidArgumentException('bad arguments');
    }
    $connection = new PdoConnection(new DatabaseSettings(
        (string) getenv('CHARTA_DATABASE__HOST'),
        (int) getenv('CHARTA_DATABASE__PORT'),
        (string) getenv('CHARTA_DATABASE__NAME'),
        (string) getenv('CHARTA_DATABASE__USER'),
        (string) getenv('CHARTA_DATABASE__PASSWORD'),
        'prefer',
        '',
        '',
        30000,
    ));
    $accepted = (new TransactionManager($connection))->run(static fn($db): bool => (new PgTotpRepository($db))->advanceStep($userId, $step));
    fwrite(STDOUT, $accepted ? "1\n" : "0\n");
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . "\n");
    exit(1);
}
