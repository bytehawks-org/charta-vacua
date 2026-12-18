<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Audit;

use ChartaVacua\Database\Audit\AuditEntry;

/**
 * The public JSON shape of an audit entry, shared by the API (`GET /api/v1/audit`) and the CLI (`audit:list`).
 */
final class AuditView
{
    private function __construct() {}

    /**
     * @return array<string, mixed>
     */
    public static function entry(string $owner, AuditEntry $entry): array
    {
        return [
            'id' => $entry->id->toString(),
            'owner' => $owner,
            'occurredAt' => $entry->occurredAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'actorId' => $entry->actorId?->toString(),
            'actorKind' => $entry->actorKind->value,
            'action' => $entry->action,
            'resourceType' => $entry->resourceType,
            'resourceId' => $entry->resourceId,
            'outcome' => $entry->outcome->value,
            'correlationId' => $entry->correlationId,
            // An empty map must stay a JSON object.
            'details' => $entry->details === [] ? new \stdClass() : $entry->details,
        ];
    }
}
