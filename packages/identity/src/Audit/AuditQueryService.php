<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Audit;

use ChartaVacua\Database\Audit\AuditCursor;
use ChartaVacua\Database\Audit\AuditEntry;
use ChartaVacua\Database\Audit\AuditQuery;
use ChartaVacua\Database\Audit\AuditSourceRegistry;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Authz\Authorizer;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;

/**
 * Reads the audit log of every active owner as one stream (ADR-026 section 4). The identity module holds the
 * permission `identity.audit.read`, so it owns the reader.
 *
 * Every registered {@see \ChartaVacua\Database\Audit\AuditSource} gets the same filters and the same cursor and returns
 * at most `limit + 1` entries. The merge orders all of them by (occurredAt desc, id desc), the order each source
 * already uses, keeps the first `limit` and, when one more exists, returns a cursor at the last kept entry. UUIDv7 ids
 * are unique across owners, so the pair is a total order and entries with the same instant never repeat or vanish
 * between pages.
 *
 * The reader only reads. A denial is recorded as an audit row of outcome `denied`, like any other denial.
 */
final readonly class AuditQueryService
{
    public const string PERMISSION = 'identity.audit.read';
    public const int DEFAULT_LIMIT = 50;
    public const int MAX_LIMIT = 200;

    public function __construct(
        private AuditSourceRegistry $sources,
        private Authorizer $authorizer,
        private AuditRecorder $audit,
    ) {}

    /**
     * @throws AccessDenied
     * @throws IdentityException `identity.audit.invalid_cursor`, `identity.audit.invalid_limit`, `identity.audit.invalid_filter`
     */
    public function list(Principal $actor, AuditFilter $filter): AuditPage
    {
        try {
            $this->authorizer->authorize($actor, self::PERMISSION);
        } catch (AccessDenied $denied) {
            $this->audit->denied($actor, $denied);

            throw $denied;
        }

        $limit = $filter->limit ?? self::DEFAULT_LIMIT;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new IdentityException(IdentityErrorCode::AuditInvalidLimit, 'The page size is out of range.', ['field' => 'limit']);
        }
        $cursor = null;
        if ($filter->cursor !== null) {
            try {
                $cursor = AuditCursor::decode($filter->cursor);
            } catch (\InvalidArgumentException) {
                throw new IdentityException(IdentityErrorCode::AuditInvalidCursor, 'The page cursor is not valid.', ['field' => 'cursor']);
            }
        }
        if ($filter->resourceId !== null && $filter->resourceType === null) {
            throw new IdentityException(IdentityErrorCode::AuditInvalidFilter, 'A resource id needs a resource type.', ['field' => 'resourceType']);
        }
        if ($filter->from !== null && $filter->to !== null && $filter->from > $filter->to) {
            throw new IdentityException(IdentityErrorCode::AuditInvalidFilter, 'The start of the range is after its end.', ['field' => 'from']);
        }
        $sources = $this->sources->sources();
        if ($filter->owner !== null && !isset($sources[$filter->owner])) {
            throw new IdentityException(IdentityErrorCode::AuditInvalidFilter, 'No audit source has this owner.', ['field' => 'owner']);
        }

        $query = new AuditQuery($limit + 1, $cursor, $filter->actorId, $filter->resourceType, $filter->resourceId, $filter->action, $filter->from, $filter->to);
        $merged = [];
        foreach ($sources as $owner => $source) {
            if ($filter->owner !== null && $filter->owner !== $owner) {
                continue;
            }
            foreach ($source->page($query) as $entry) {
                $merged[] = ['owner' => $owner, 'entry' => $entry];
            }
        }
        usort($merged, static fn(array $a, array $b): int => self::compare($b['entry'], $a['entry']));

        $more = count($merged) > $limit;
        $items = array_slice($merged, 0, $limit);

        return new AuditPage($items, $more ? AuditCursor::after($items[$limit - 1]['entry'])->encode() : null);
    }

    /** Ascending order of (occurredAt, id); the caller swaps the arguments for the descending order. */
    private static function compare(AuditEntry $a, AuditEntry $b): int
    {
        return [$a->occurredAt, $a->id->toString()] <=> [$b->occurredAt, $b->id->toString()];
    }
}
