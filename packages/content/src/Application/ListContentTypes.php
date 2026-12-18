<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\Domain\Type\ContentTypeDefinition;
use ChartaVacua\Content\Domain\Type\ContentTypeRegistry;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\AccessDenied;

/**
 * Lists the content types of the installation (`GET /content-types`), sorted by
 * ID. The types are files, so this use case reads no content table. The principal needs
 * a read permission on content (`content.item.read` or a draft read permission): the types are
 * structure, not secret, but default deny applies.
 */
final class ListContentTypes
{
    public function __construct(
        private readonly ContentTypeRegistry $types,
        private readonly ContentAccess $access,
    ) {}

    /**
     * @return list<ContentTypeDefinition>
     *
     * @throws AccessDenied
     */
    public function execute(Principal $actor): array
    {
        $this->access->guard($actor, null, function () use ($actor): void {
            if ($this->access->scopeFor($actor)->isEmpty()) {
                $this->access->authorize($actor, ContentAccess::ITEM_READ);
            }
        });

        return $this->types->all();
    }
}
