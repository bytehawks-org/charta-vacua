<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Audit;

use ChartaVacua\Database\Uuid;

/**
 * Position in the merged audit order `(occurred_at DESC, id DESC)`: the last entry of a page.
 *
 * The opaque text form is the base64url encoding of a small JSON object with the instant (UTC, microseconds) and the
 * entry id. It holds no secret, and {@see self::decode()} validates every part, so a forged cursor can only move the
 * position of a reader that is already authorized.
 */
final readonly class AuditCursor
{
    private const string INSTANT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(public \DateTimeImmutable $occurredAt, public Uuid $id) {}

    public static function after(AuditEntry $entry): self
    {
        return new self($entry->occurredAt, $entry->id);
    }

    public function encode(): string
    {
        $json = json_encode(
            ['t' => $this->occurredAt->setTimezone(new \DateTimeZone('UTC'))->format(self::INSTANT), 'i' => $this->id->toString()],
            JSON_THROW_ON_ERROR,
        );

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * @throws \InvalidArgumentException when the text is not a cursor made by {@see self::encode()}
     */
    public static function decode(string $text): self
    {
        $invalid = new \InvalidArgumentException('The audit cursor is not valid.');
        if (strlen($text) > 200 || preg_match('/\A[A-Za-z0-9_-]+\z/D', $text) !== 1) {
            throw $invalid;
        }
        $json = base64_decode(strtr($text, '-_', '+/'), true);
        if ($json === false) {
            throw $invalid;
        }
        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw $invalid;
        }
        if (!is_array($data) || count($data) !== 2 || !is_string($data['t'] ?? null) || !is_string($data['i'] ?? null)) {
            throw $invalid;
        }
        $at = \DateTimeImmutable::createFromFormat('!' . self::INSTANT, $data['t'], new \DateTimeZone('UTC'));
        $id = Uuid::tryParse($data['i']);
        if ($at === false || $id === null || $at->format(self::INSTANT) !== $data['t']) {
            throw $invalid;
        }

        return new self($at, $id);
    }
}
