<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Http\OriginPolicy;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OriginPolicyTest extends TestCase
{
    #[Test]
    public function onlyListedOriginsPass(): void
    {
        $policy = new OriginPolicy(['https://cms.example.com']);
        $ok = new ServerRequest('POST', 'http://internal/x', ['Origin' => 'https://cms.example.com']);
        $bad = new ServerRequest('POST', 'http://internal/x', ['Origin' => 'https://evil.example.org']);

        self::assertTrue($policy->isAllowed($ok));
        self::assertFalse($policy->isAllowed($bad));
        self::assertFalse($policy->isAllowed(new ServerRequest('POST', 'http://internal/x')));
    }

    #[Test]
    public function anEmptyListFallsBackToTheRequestOrigin(): void
    {
        $policy = new OriginPolicy([]);

        self::assertTrue($policy->isAllowed(new ServerRequest('POST', 'https://cms.example.com/x', ['Origin' => 'https://cms.example.com'])));
        self::assertFalse($policy->isAllowed(new ServerRequest('POST', 'https://cms.example.com/x', ['Origin' => 'https://other.example.com'])));
    }

    #[Test]
    public function twoOriginHeadersAreRejected(): void
    {
        $policy = new OriginPolicy(['https://cms.example.com']);
        $request = (new ServerRequest('POST', '/x'))->withHeader('Origin', ['https://cms.example.com', 'https://cms.example.com']);

        self::assertFalse($policy->isAllowed($request));
    }

    #[Test]
    public function malformedOriginsAreInvalid(): void
    {
        self::assertTrue(OriginPolicy::isValidOrigin('https://cms.example.com:8443'));
        self::assertFalse(OriginPolicy::isValidOrigin('https://cms.example.com/path'));
        self::assertFalse(OriginPolicy::isValidOrigin('null'));
    }
}
