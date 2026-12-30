<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Coroutine;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleDoctrinePool\Coroutine\SwooleCoroutineApi;

use const INF;
use const NAN;

#[CoversClass(SwooleCoroutineApi::class)]
final class SwooleCoroutineApiTest extends TestCase
{
    /** @return iterable<string, array{float, int}> */
    public static function intervals(): iterable
    {
        yield 'обычный срок' => [0.5, 500];
        yield 'доли миллисекунды — не меньше 1' => [0.0001, 1];
        yield 'отрицательный — 1' => [-3.0, 1];
        yield 'отрицательный за пределами int' => [-1e300, 1];
        yield '-INF' => [-INF, 1];
        yield 'за пределами int' => [1e300, 10 ** 18];
        yield 'INF' => [INF, 10 ** 18];
        yield 'NAN' => [NAN, 10 ** 18];
        yield 'чуть выше предела' => [1.1e15, 10 ** 18];
        yield 'ровно под пределом' => [9.99e14, 999_000_000_000_000_000];
    }

    /** Срок за пределами int не должен превращаться через приведение к int в мусор с предупреждением. */
    #[DataProvider('intervals')]
    public function testMillisecondsNeverOverflowIntoATinyInterval(float $seconds, int $expected): void
    {
        self::assertSame($expected, SwooleCoroutineApi::milliseconds($seconds));
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function interfaceAddresses(): iterable
    {
        yield 'только IPv4' => [['127.0.0.1', '192.168.1.2'], false];
        yield 'loopback IPv6 есть всегда' => [['127.0.0.1', '::1', '192.168.1.2'], false];
        yield 'link-local до сервера не доведёт' => [['192.168.1.2', 'fe80::1ff:fe23:4567:890a'], false];
        yield 'глобальный' => [['192.168.1.2', '2001:db8::1'], true];
        yield 'частный' => [['fd00::1'], true];
    }

    /** @param list<string> $addresses */
    #[DataProvider('interfaceAddresses')]
    public function testOnlyARoutableAddressMeansThatTheWorkerHasIpv6(array $addresses, bool $expected): void
    {
        // Первая запись — как в настоящем ответе: AF_PACKET, без адреса.
        $unicast = [['flags' => 69699, 'family' => 17]];

        foreach ($addresses as $address) {
            $unicast[] = ['flags' => 69699, 'address' => $address];
        }

        self::assertSame($expected, SwooleCoroutineApi::hasIpv6Address([
            'none' => ['up' => false],
            'eth0' => ['unicast' => $unicast, 'up' => true],
        ]));
    }
}
