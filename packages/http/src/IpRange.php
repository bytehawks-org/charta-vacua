<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

/**
 * An IP address or a CIDR range, IPv4 or IPv6 (used for `http.trusted_proxies`).
 *
 * An IPv4-mapped IPv6 address (`::ffff:192.0.2.1`) counts as the IPv4 address,
 * so one rule matches both spellings. A plain address is a range of one.
 */
final readonly class IpRange
{
    /**
     * @param string $network packed network address (4 or 16 bytes), host bits already cleared
     */
    private function __construct(private string $network, private int $prefix) {}

    /**
     * @return string|null the canonical text of a valid IP address (IPv4-mapped IPv6 reduced to IPv4), or null
     */
    public static function normalize(string $text): ?string
    {
        $packed = self::pack($text);

        return $packed === null ? null : (string) inet_ntop($packed);
    }

    /**
     * @param string $text `192.0.2.1`, `192.0.2.0/24`, `2001:db8::1` or `2001:db8::/32`
     */
    public static function tryParse(string $text): ?self
    {
        $parts = explode('/', $text, 2);
        $packed = self::pack($parts[0]);
        if ($packed === null) {
            return null;
        }
        $max = strlen($packed) * 8;
        if (count($parts) === 1) {
            return new self($packed, $max);
        }
        // A prefix is plain decimal: no sign, no space, no leading zero ("08").
        if (preg_match('/\A(0|[1-9][0-9]{0,2})\z/D', $parts[1]) !== 1) {
            return null;
        }
        $prefix = (int) $parts[1];
        // The text of a mapped address with a prefix would be ambiguous: the prefix counts for the IPv4 form only.
        if ($prefix > $max || (str_contains($parts[0], ':') && $max === 4 * 8)) {
            return null;
        }

        return new self(self::mask($packed, $prefix), $prefix);
    }

    public function contains(string $address): bool
    {
        $packed = self::pack($address);
        if ($packed === null || strlen($packed) !== strlen($this->network)) {
            return false;
        }

        return hash_equals($this->network, self::mask($packed, $this->prefix));
    }

    /**
     * @return string|null packed bytes (4 or 16), with a mapped IPv4 address reduced to 4 bytes
     */
    private static function pack(string $text): ?string
    {
        if (filter_var($text, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($text);
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            return substr($packed, 12);
        }

        return $packed;
    }

    private static function mask(string $packed, int $prefix): string
    {
        $out = '';
        $length = strlen($packed);
        for ($i = 0; $i < $length; ++$i) {
            $bits = max(0, min(8, $prefix - $i * 8));
            $out .= chr(ord($packed[$i]) & ((0xFF << (8 - $bits)) & 0xFF));
        }

        return $out;
    }
}
