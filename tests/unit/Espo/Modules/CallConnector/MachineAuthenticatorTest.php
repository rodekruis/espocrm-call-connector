<?php

declare(strict_types=1);

namespace tests\unit\Espo\Modules\CallConnector;

use Espo\Modules\CallConnector\Tools\Auth\MachineAuthenticator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MachineAuthenticatorTest extends TestCase
{
    public function testKeySourcesAndDisabledIntegration(): void
    {
        $auth = new MachineAuthenticator(true, 'test-key');

        self::assertSame(200, $auth->authenticate('test-key', null, '127.0.0.1'));
        self::assertSame(200, $auth->authenticate(null, 'test-key', '127.0.0.1'));
        self::assertSame(401, $auth->authenticate('wrong', 'test-key', '127.0.0.1'));
        self::assertSame(401, $auth->authenticate(null, null, '127.0.0.1'));
        self::assertSame(401, (new MachineAuthenticator(true, ''))->authenticate('', null, '127.0.0.1'));
        self::assertSame(503, (new MachineAuthenticator(false, 'test-key'))->authenticate('test-key', null, '127.0.0.1'));
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function ipCases(): iterable
    {
        yield 'ipv4 exact' => ['192.0.2.1', '192.0.2.1', 200];
        yield 'ipv4 mismatch' => ['192.0.2.1', '192.0.2.2', 403];
        yield 'ipv4 subnet' => ['192.0.2.128/25', '192.0.2.254', 200];
        yield 'ipv4 outside subnet' => ['192.0.2.128/25', '192.0.2.127', 403];
        yield 'ipv4 all' => ['0.0.0.0/0', '203.0.113.8', 200];
        yield 'ipv6 subnet' => ['2001:db8:abcd::/48', '2001:db8:abcd::42', 200];
        yield 'ipv6 outside subnet' => ['2001:db8:abcd::/48', '2001:db8:abce::1', 403];
        yield 'ipv6 all' => ['::/0', '2001:db8::1', 200];
        yield 'different family' => ['0.0.0.0/0', '::1', 403];
        yield 'invalid remote' => ['192.0.2.0/24', 'not-an-ip', 403];
    }

    #[DataProvider('ipCases')]
    public function testIpAllowList(string $network, string $remote, int $expected): void
    {
        self::assertSame($expected, (new MachineAuthenticator(true, 'key', [$network]))
            ->authenticate('key', null, $remote));
    }

    public function testMalformedAllowListIsNotSilentlyIgnored(): void
    {
        $auth = new MachineAuthenticator(true, 'key', ['192.0.2.0/24', '192.0.2.1/99']);

        $this->expectException(InvalidArgumentException::class);
        $auth->authenticate('key', null, '192.0.2.1');
    }
}
