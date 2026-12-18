<?php

declare(strict_types=1);

/**
 * Peer process of the concurrency test (tests/fixtures/content/ContentUseCaseCases.php).
 *
 * It revises one item with the given expected lock version through the real use
 * case and prints one line: "ok <revision number>" or the error code of the
 * failure. The call blocks while the test process holds the row lock.
 *
 * Input comes from the environment: CHARTA_PEER_ITEM (item ID), CHARTA_PEER_LOCK
 * (expected lock version) and the CHARTA_DATABASE__* connection variables. Exit code 0 when a line was printed.
 */

use ChartaVacua\Content\Application\NewRevision;
use ChartaVacua\Database\DatabaseSettings;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Kernel\Error\KernelException;
use ChartaVacua\Tests\Fixtures\Content\ContentKit;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require_once __DIR__ . '/ContentKit.php';

try {
    $settings = new DatabaseSettings(
        (string) getenv('CHARTA_DATABASE__HOST'),
        (int) getenv('CHARTA_DATABASE__PORT'),
        (string) getenv('CHARTA_DATABASE__NAME'),
        (string) getenv('CHARTA_DATABASE__USER'),
        (string) getenv('CHARTA_DATABASE__PASSWORD'),
        'prefer',
        '',
        '',
        30000,
    );
    $useCases = ContentKit::useCases(new PdoConnection($settings));
    try {
        $view = $useCases->revise->execute(ContentKit::operator(), Uuid::parse((string) getenv('CHARTA_PEER_ITEM')), (int) getenv('CHARTA_PEER_LOCK'), new NewRevision('From the peer', [], ContentKit::document('Peer')));
        fwrite(STDOUT, 'ok ' . $view->revision->number . "\n");
    } catch (KernelException $e) {
        fwrite(STDOUT, $e->errorCode()->value . "\n");
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . "\n");
    exit(1);
}
