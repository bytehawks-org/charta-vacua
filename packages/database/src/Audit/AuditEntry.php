<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Audit;

use ChartaVacua\Database\Uuid;

/**
 * One row of an owner's audit table, with the common schema of ADR-026 section 4.
 *
 * Personal data policy: an entry holds actor and resource identifiers only. It never holds an IP address,
 * a user agent, a username or a secret. The `details` keys are checked by {@see AuditTable::append()}.
 *
 * `$details` is a flat map: a value is a scalar, null or a list of scalars.
 */
final readonly class AuditEntry
{
    private const string ACTION_FORMAT = '/\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+\z/D';

    /**
     * @param Uuid $id UUIDv7, so the id orders entries created in the same instant
     * @param Uuid|null $actorId null for the operator (`cli`) and for the system
     * @param string $action a permission or an event name, `<module>.<resource>.<verb>`
     * @param array<string, scalar|list<scalar|null>|null> $details
     */
    public function __construct(
        public Uuid $id,
        public \DateTimeImmutable $occurredAt,
        public ?Uuid $actorId,
        public AuditActorKind $actorKind,
        public string $action,
        public ?string $resourceType,
        public ?string $resourceId,
        public AuditOutcome $outcome,
        public ?string $correlationId,
        public array $details = [],
    ) {
        if (preg_match(self::ACTION_FORMAT, $action) !== 1 || strlen($action) > 200) {
            throw new \InvalidArgumentException('The audit action is not a dotted lowercase name.');
        }
        if (($actorKind === AuditActorKind::Cli || $actorKind === AuditActorKind::System) && $actorId !== null) {
            throw new \InvalidArgumentException('The operator and the system have no actor id.');
        }
        foreach ([$resourceType, $resourceId, $correlationId] as $text) {
            if ($text !== null && ($text === '' || strlen($text) > 200)) {
                throw new \InvalidArgumentException('An audit text field is empty or too long.');
            }
        }
    }
}
