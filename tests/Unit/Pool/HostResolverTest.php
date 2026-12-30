<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Pool;

use ArrayAccess;
use Closure;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleDoctrinePool\Coroutine\CoroutineApi;
use SwooleDoctrinePool\Coroutine\ResolvingCoroutineApi;
use SwooleDoctrinePool\Event\EventEmitter;
use SwooleDoctrinePool\Pool\HostResolver;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeClock;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeCoroutineApi;

/** Случаи, когда имя остаётся libpq. Сам разбор требует корутин — HostResolutionTest в интеграционном наборе. */
#[CoversClass(HostResolver::class)]
final class HostResolverTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function hostsWithoutAName(): iterable
    {
        yield 'пустой' => [''];
        yield 'IPv4' => ['10.0.0.1'];
        yield 'IPv6' => ['fd00::1'];
        yield 'IPv6 с зоной' => ['fe80::1%eth0'];
        yield 'каталог сокета' => ['/var/run/postgresql'];
        yield 'абстрактный сокет' => ['@postgres'];
        yield 'список хостов' => ['db-1,db-2'];
        // Дальше — синтаксис строки подключения: libpq сама отбросит лишнее вокруг имени.
        yield 'перевод строки в конце' => ["postgres\n"];
        yield 'пробел в конце' => ['postgres '];
        yield 'кавычки' => ["'postgres'"];
        yield 'другой параметр после имени' => ['postgres target_session_attrs=read-write'];
    }

    #[DataProvider('hostsWithoutAName')]
    public function testDnsIsNotAskedWhenThereIsNoSingleNameToResolve(string $host): void
    {
        self::assertSame([], self::resolver(self::apiKnowingNoAddresses(cid: 1))->resolve($host, 1.0));
    }

    public function testDnsIsNotAskedOutsideACoroutine(): void
    {
        self::assertSame([], self::resolver(self::apiKnowingNoAddresses(cid: -1))->resolve('db', 1.0));
    }

    /** Свой CoroutineApi, написанный до ResolvingCoroutineApi, продолжает работать. */
    public function testARuntimeThatCannotResolveLeavesTheHostToLibpq(): void
    {
        self::assertSame([], self::resolver(new FakeCoroutineApi())->resolve('db', 1.0));
    }

    private static function resolver(CoroutineApi $api): HostResolver
    {
        return new HostResolver($api, new FakeClock(), new EventEmitter());
    }

    /** Спроси resolver DNS — и resolve() закончился бы HostNotResolvedException. */
    private static function apiKnowingNoAddresses(int $cid): ResolvingCoroutineApi
    {
        return new class (new FakeCoroutineApi($cid)) implements ResolvingCoroutineApi {
            public function __construct(private readonly FakeCoroutineApi $api)
            {
            }

            #[Override]
            public function resolveHost(string $host, int $family): array
            {
                return [];
            }

            #[Override]
            public function hasIpv6(): bool
            {
                return true;
            }

            #[Override]
            public function cid(): int
            {
                return $this->api->cid();
            }

            #[Override]
            public function inCoroutine(): bool
            {
                return $this->api->inCoroutine();
            }

            #[Override]
            public function context(): ArrayAccess
            {
                return $this->api->context();
            }

            #[Override]
            public function defer(Closure $callback): void
            {
                $this->api->defer($callback);
            }

            #[Override]
            public function sleep(float $seconds): void
            {
                $this->api->sleep($seconds);
            }

            #[Override]
            public function tick(float $seconds, Closure $callback): ?int
            {
                return $this->api->tick($seconds, $callback);
            }

            #[Override]
            public function clearTimer(int $timerId): void
            {
                $this->api->clearTimer($timerId);
            }

            #[Override]
            public function pdoHookEnabled(): bool
            {
                return $this->api->pdoHookEnabled();
            }
        };
    }
}
