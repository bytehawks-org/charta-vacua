<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Finds the address of the client of a request (ADR-025 section 8).
 *
 * The TCP peer (`REMOTE_ADDR` of the server parameters) is the base. Only when
 * the peer is a trusted proxy (`http.trusted_proxies`), the resolver reads
 * `X-Forwarded-For`, from the right: it skips every entry that is a trusted
 * proxy and returns the first one that is not. An untrusted peer can send any
 * header, so the header is then ignored. This makes a spoofed entry at the
 * left of the list useless.
 *
 * A malformed entry stops the walk: the result is the last address that was
 * trusted, never the malformed text. The walk reads at most {@see self::MAX_ENTRIES}
 * entries. When the peer is missing or not an IP address, the result is
 * {@see self::UNKNOWN}, a fixed label that callers use as one shared key.
 *
 * The class is generic (no identity code): throttling and logging use it.
 */
final readonly class ClientAddressResolver
{
    public const string UNKNOWN = 'unknown';

    /** Most `X-Forwarded-For` entries that are read. */
    public const int MAX_ENTRIES = 32;

    /** @var list<IpRange> */
    private array $trusted;

    /**
     * @param list<string> $trustedProxies IP addresses or CIDR ranges
     *
     * @throws \InvalidArgumentException for an entry that is not an address or a range
     */
    public function __construct(array $trustedProxies = [])
    {
        $ranges = [];
        foreach ($trustedProxies as $entry) {
            $ranges[] = IpRange::tryParse($entry) ?? throw new \InvalidArgumentException('Invalid trusted proxy entry.');
        }
        $this->trusted = $ranges;
    }

    public function resolve(ServerRequestInterface $request): string
    {
        $peer = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        $current = is_string($peer) ? IpRange::normalize($peer) : null;
        if ($current === null) {
            return self::UNKNOWN;
        }
        if (!$this->isTrusted($current)) {
            return $current;
        }

        $entries = [];
        foreach ($request->getHeader('X-Forwarded-For') as $line) {
            foreach (explode(',', $line) as $entry) {
                $entries[] = trim($entry);
            }
        }
        $entries = array_slice($entries, -self::MAX_ENTRIES);
        for ($i = count($entries) - 1; $i >= 0; --$i) {
            $address = IpRange::normalize($entries[$i]);
            if ($address === null) {
                return $current;
            }
            $current = $address;
            if (!$this->isTrusted($address)) {
                return $address;
            }
        }

        return $current;
    }

    private function isTrusted(string $address): bool
    {
        foreach ($this->trusted as $range) {
            if ($range->contains($address)) {
                return true;
            }
        }

        return false;
    }
}
