<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;

/**
 * Reads an item with its current revision (`GET /contents/{id}`). The two reads
 * run in one transaction. The API never falls back to another locale (ADR-024 section 4).
 */
final class GetContent
{
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly ContentRepositoryFactory $repositories,
    ) {}

    /**
     * @throws ContentException `content.item.not_found`
     * @throws DatabaseException
     */
    public function execute(Uuid $id): ContentView
    {
        return $this->transactions->run(function (Connection $connection) use ($id): ContentView {
            $repos = $this->repositories->create($connection);
            $item = $repos->items->find($id) ?? throw new ContentException(ContentErrorCode::ItemNotFound, 'The content item does not exist.');
            $revision = $item->currentRevisionId === null ? null : $repos->revisions->find($item->currentRevisionId);
            if ($revision === null) {
                // The application sets the pointer with the revision; a mismatch is a data fault, not a client error.
                throw new \LogicException('The current revision of the item is missing.');
            }

            return new ContentView($item, $revision);
        });
    }
}
