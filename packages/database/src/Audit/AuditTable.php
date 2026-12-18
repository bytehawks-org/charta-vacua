<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Audit;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\Dialect;

/**
 * Shared writer of the per-owner audit tables (ADR-026 section 4). Audit tables are append-only: there is no update
 * or delete path here.
 *
 * `append()` inserts through the connection it gets. A caller inside {@see \ChartaVacua\Database\TransactionManager::run()}
 * passes the connection of its transaction, so the audit row commits or rolls back together with the change. A
 * transaction never spans owners (ADR-012): an owner writes only its own table.
 *
 * Defence in depth for secrets: a `details` key that looks like a secret is refused with a {@see \LogicException}
 * (the code path is a programming error, not a runtime condition). The check is by key name only; callers never put a
 * secret value under another key.
 */
final class AuditTable
{
    /** Table names an owner may use: `cv_<module>_audit`. */
    public const string TABLE_FORMAT = '/\Acv_[a-z0-9_]+_audit\z/D';

    /** Case-insensitive substrings that mark a `details` key as secret-like. */
    private const array SECRET_FRAGMENTS = ['password', 'token', 'secret', 'code', 'csrf'];

    /** Keys that contain a secret fragment but hold an identifier, not a secret. */
    private const array ALLOWED_KEYS = ['tokenId'];

    private function __construct() {}

    /**
     * @throws \InvalidArgumentException when the name is not an audit table name
     */
    public static function assertTable(string $table): string
    {
        if (preg_match(self::TABLE_FORMAT, $table) !== 1 || strlen($table) > 63) {
            throw new \InvalidArgumentException('The audit table name must match cv_<module>_audit.');
        }

        return $table;
    }

    /**
     * @throws \InvalidArgumentException invalid table name
     * @throws \LogicException a `details` key looks like a secret, or a value is not a scalar or a list of scalars
     * @throws DatabaseException
     */
    public static function append(Connection $connection, string $table, AuditEntry $entry): void
    {
        $quoted = (new Dialect())->quoteIdentifier(self::assertTable($table));
        $details = self::encodeDetails($entry->details);

        $connection->execute(
            'INSERT INTO ' . $quoted . ' (id, occurred_at, actor_id, actor_kind, action, resource_type, resource_id, outcome, correlation_id, details)'
            . ' VALUES (:id, CAST(:at AS timestamptz), CAST(:actor AS uuid), :kind, :action, :rtype, :rid, :outcome, :correlation, CAST(:details AS jsonb))',
            [
                'id' => $entry->id,
                'at' => self::instant($entry->occurredAt),
                'actor' => $entry->actorId,
                'kind' => $entry->actorKind->value,
                'action' => $entry->action,
                'rtype' => $entry->resourceType,
                'rid' => $entry->resourceId,
                'outcome' => $entry->outcome->value,
                'correlation' => $entry->correlationId,
                'details' => $details,
            ],
        );
    }

    /** `timestamptz` text, UTC, microsecond precision. */
    public static function instant(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u') . '+00';
    }

    /**
     * @param array<string, mixed> $details
     */
    private static function encodeDetails(array $details): string
    {
        foreach ($details as $key => $value) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                foreach (self::SECRET_FRAGMENTS as $fragment) {
                    if (stripos($key, $fragment) !== false) {
                        throw new \LogicException('An audit details key looks like a secret.');
                    }
                }
            }
            if (is_array($value)) {
                if (!array_is_list($value)) {
                    throw new \LogicException('An audit details value must be a scalar or a list of scalars.');
                }
                foreach ($value as $item) {
                    if ($item !== null && !is_scalar($item)) {
                        throw new \LogicException('An audit details value must be a scalar or a list of scalars.');
                    }
                }
            } elseif ($value !== null && !is_scalar($value)) {
                throw new \LogicException('An audit details value must be a scalar or a list of scalars.');
            }
        }

        // An empty map must be a JSON object, not a list, so the column keeps its `{}` default shape.
        return $details === [] ? '{}' : json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
