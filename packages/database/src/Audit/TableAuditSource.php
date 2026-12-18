<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Audit;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\Dialect;
use ChartaVacua\Database\Uuid;

/**
 * {@see AuditSource} for a table with the common audit schema (ADR-026 section 4).
 *
 * The connection is resolved lazily, so registering the source opens no connection. Reading never writes.
 */
final readonly class TableAuditSource implements AuditSource
{
    private const string COLUMNS = 'id, occurred_at, actor_id, actor_kind, action, resource_type, resource_id, outcome, correlation_id, details';

    /**
     * @param \Closure(): Connection $connection
     */
    public function __construct(private string $owner, private string $table, private \Closure $connection)
    {
        AuditTable::assertTable($table);
    }

    public function owner(): string
    {
        return $this->owner;
    }

    public function page(AuditQuery $q): array
    {
        $where = [];
        $params = [];
        if ($q->cursor !== null) {
            $where[] = '(occurred_at, id) < (CAST(:cursor_at AS timestamptz), CAST(:cursor_id AS uuid))';
            $params['cursor_at'] = AuditTable::instant($q->cursor->occurredAt);
            $params['cursor_id'] = $q->cursor->id->toString();
        }
        if ($q->actorId !== null) {
            $where[] = 'actor_id = CAST(:actor AS uuid)';
            $params['actor'] = $q->actorId->toString();
        }
        if ($q->resourceType !== null) {
            $where[] = 'resource_type = :rtype';
            $params['rtype'] = $q->resourceType;
        }
        if ($q->resourceId !== null) {
            $where[] = 'resource_id = :rid';
            $params['rid'] = $q->resourceId;
        }
        if ($q->action !== null) {
            $where[] = 'action = :action';
            $params['action'] = $q->action;
        }
        if ($q->from !== null) {
            $where[] = 'occurred_at >= CAST(:from AS timestamptz)';
            $params['from'] = AuditTable::instant($q->from);
        }
        if ($q->to !== null) {
            $where[] = 'occurred_at <= CAST(:to AS timestamptz)';
            $params['to'] = AuditTable::instant($q->to);
        }
        $params['limit'] = $q->limit;

        $sql = 'SELECT ' . self::COLUMNS . ' FROM ' . (new Dialect())->quoteIdentifier($this->table)
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY occurred_at DESC, id DESC LIMIT :limit';

        $entries = [];
        foreach (($this->connection)()->fetchAll($sql, $params) as $row) {
            $entries[] = self::hydrate($row);
        }

        return $entries;
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private static function hydrate(array $row): AuditEntry
    {
        $details = json_decode((string) $row['details'], true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($details)) {
            throw new \UnexpectedValueException('The audit details are not a JSON object.');
        }
        $flat = [];
        foreach ($details as $key => $value) {
            if (is_array($value)) {
                $items = [];
                foreach ($value as $item) {
                    if ($item === null || is_scalar($item)) {
                        $items[] = $item;
                    }
                }
                $flat[(string) $key] = $items;
            } elseif ($value === null || is_scalar($value)) {
                $flat[(string) $key] = $value;
            }
        }
        $actor = $row['actor_id'];

        return new AuditEntry(
            Uuid::parse((string) $row['id']),
            new \DateTimeImmutable((string) $row['occurred_at']),
            $actor === null ? null : Uuid::parse((string) $actor),
            AuditActorKind::from((string) $row['actor_kind']),
            (string) $row['action'],
            $row['resource_type'] === null ? null : (string) $row['resource_type'],
            $row['resource_id'] === null ? null : (string) $row['resource_id'],
            AuditOutcome::from((string) $row['outcome']),
            $row['correlation_id'] === null ? null : (string) $row['correlation_id'],
            $flat,
        );
    }
}
