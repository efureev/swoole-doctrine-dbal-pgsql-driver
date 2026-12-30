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
use SwooleDoctrinePool\Pool\DbalConnectionFactory;
use SwooleDoctrinePool\Pool\HostResolver;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeClock;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeCoroutineApi;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeInnerDriver;

use function putenv;

/** Случаи, когда имя остаётся libpq. Сам разбор требует корутин — HostResolutionTest в интеграционном наборе. */
#[CoversClass(HostResolver::class)]
#[CoversClass(DbalConnectionFactory::class)]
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
        $driver = new FakeInnerDriver();
        $clock = new FakeClock();

        (new DbalConnectionFactory($driver, ['host' => 'db'], $clock, self::resolver(new FakeCoroutineApi())))->open(1);

        self::assertSame([['host' => 'db']], $driver->paramsSeen);
    }

    public function testAnAddressGivenByTheApplicationIsNotReplaced(): void
    {
        $driver = new FakeInnerDriver();
        $params = ['host' => 'db', 'hostaddr' => '10.0.0.1'];
        $resolver = self::resolver(self::apiKnowingNoAddresses(cid: 1));

        (new DbalConnectionFactory($driver, $params, new FakeClock(), $resolver))->open(1);

        self::assertSame([$params], $driver->paramsSeen);
    }

    /** hostaddr в DSN перекрыл бы адрес, который libpq берёт из окружения. */
    public function testAnAddressFromTheEnvironmentIsLeftToLibpq(): void
    {
        $driver = new FakeInnerDriver();
        $resolver = self::resolver(self::apiKnowingNoAddresses(cid: 1));
        putenv('PGHOSTADDR=10.0.0.1');

        try {
            (new DbalConnectionFactory($driver, ['host' => 'db'], new FakeClock(), $resolver))->open(1);
        } finally {
            putenv('PGHOSTADDR');
        }

        self::assertSame([['host' => 'db']], $driver->paramsSeen);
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
