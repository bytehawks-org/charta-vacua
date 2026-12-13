<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\Domain\Type\ContentTypeDefinition;
use ChartaVacua\Content\Domain\Type\ContentTypeRegistry;

/**
 * Lists the content types of the installation (`GET /content-types`), sorted by
 * ID. The types are files, so this use case has no database access and no
 * transaction.
 */
final class ListContentTypes
{
    public function __construct(private readonly ContentTypeRegistry $types) {}

    /**
     * @return list<ContentTypeDefinition>
     */
    public function execute(): array
    {
        return $this->types->all();
    }
}
