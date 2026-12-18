<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Http\ClientAddressResolver;
use ChartaVacua\Http\IpRange;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ClientAddressResolverTest extends TestCase
{
    /**
     * @param array<string, string> $server
     */
    private static function request(array $server, string $xff = ''): ServerRequest
    {
        $request = new ServerRequest('GET', '/x', [], null, '1.1', $server);

        return $xff === '' ? $request : $request->withHeader('X-Forwarded-For', $xff);
    }

    #[Test]
    public function anUntrustedPeerCannotSpoofTheForwardedHeader(): void
    {
        $resolver = new ClientAddressResolver(['10.0.0.0/8']);

        self::assertSame('203.0.113.9', $resolver->resolve(self::request(['REMOTE_ADDR' => '203.0.113.9'], '198.51.100.1')));
    }

    #[Test]
    public function aTrustedPeerGivesTheRightMostUntrustedAddress(): void
    {
        $resolver = new ClientAddressResolver(['10.0.0.0/8']);
        $request = self::request(['REMOTE_ADDR' => '10.0.0.2'], '198.51.100.7, 203.0.113.5, 10.0.0.9');

        self::assertSame('203.0.113.5', $resolver->resolve($request));
    }

    #[Test]
    public function aMalformedEntryStopsTheWalk(): void
    {
        $resolver = new ClientAddressResolver(['10.0.0.0/8']);

        self::assertSame('10.0.0.2', $resolver->resolve(self::request(['REMOTE_ADDR' => '10.0.0.2'], '203.0.113.5, bogus')));
    }

    #[Test]
    public function aMissingPeerIsUnknown(): void
    {
        self::assertSame(ClientAddressResolver::UNKNOWN, (new ClientAddressResolver([]))->resolve(self::request([])));
    }

    #[Test]
    public function ipv6AndMappedAddressesAreNormalized(): void
    {
        $resolver = new ClientAddressResolver(['2001:db8::/32']);

        self::assertSame('192.0.2.1', $resolver->resolve(self::request(['REMOTE_ADDR' => '::ffff:192.0.2.1'])));
        self::assertSame('2001:db8::5', $resolver->resolve(self::request(['REMOTE_ADDR' => '2001:db8::5'])));
    }

    #[Test]
    public function ipRangeMatchesCidrBoundaries(): void
    {
        $range = IpRange::tryParse('192.168.1.0/24');

        self::assertNotNull($range);
        self::assertTrue($range->contains('192.168.1.255'));
        self::assertFalse($range->contains('192.168.2.0'));
        self::assertNull(IpRange::tryParse('192.168.1.0/33'));
        self::assertNull(IpRange::tryParse('nope'));
    }
}
