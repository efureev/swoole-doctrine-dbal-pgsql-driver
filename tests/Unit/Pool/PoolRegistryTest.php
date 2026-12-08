<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Pool;

use ArrayAccess;
use Closure;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use ReflectionProperty;
use RuntimeException;
use Stringable;
use SwooleDoctrinePool\Config\PoolConfig;
use SwooleDoctrinePool\Coroutine\CoroutineApi;
use SwooleDoctrinePool\Event\PoolClosed;
use SwooleDoctrinePool\Event\PoolCreated;
use SwooleDoctrinePool\Pool\CountingSlots;
use SwooleDoctrinePool\Pool\Pool;
use SwooleDoctrinePool\Pool\PoolKey;
use SwooleDoctrinePool\Pool\PoolRegistry;
use SwooleDoctrinePool\Pool\PoolStats;
use SwooleDoctrinePool\Pool\SlotResult;
use SwooleDoctrinePool\Pool\Slots;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeClock;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeConnectionFactory;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeCoroutineApi;
use SwooleDoctrinePool\Tests\Unit\Fake\RecordingDispatcher;
use SwooleDoctrinePool\Tests\Unit\Fake\RecordingLogger;

use function array_filter;
use function array_keys;
use function array_map;
use function array_sum;
use function array_values;
use function getmypid;
use function str_contains;

#[CoversClass(PoolRegistry::class)]
final class PoolRegistryTest extends TestCase
{
    private FakeCoroutineApi $api;
    private FakeClock $clock;
    private PoolRegistry $registry;

    #[Override]
    protected function setUp(): void
    {
        $this->api = new FakeCoroutineApi(cid: 1);
        $this->clock = new FakeClock();
        $this->registry = new PoolRegistry(
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
    }

    public function testTheSameKeySharesAPoolAndDifferentKeysDoNot(): void
    {
        $a = $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());
        $again = $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());
        $b = $this->registry->poolFor(new PoolKey('b', 'b'), new PoolConfig(), $this->factory());

        self::assertSame($a, $again);
        self::assertNotSame($a, $b);
        self::assertSame(2, $this->registry->count());
    }

    public function testCloseAllClosesEveryPoolClearsTimersAndIsIdempotent(): void
    {
        $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(maintenanceInterval: 5), $this->factory());
        $this->registry->poolFor(new PoolKey('b', 'b'), new PoolConfig(maintenanceInterval: 5), $this->factory());
        self::assertCount(2, $this->api->timers);

        $this->registry->closeAll(0.0);
        $this->registry->closeAll(0.0);

        self::assertCount(0, $this->api->timers);
        self::assertSame(0, $this->registry->count());
    }

    public function testAClosedPoolIsReplacedOnNextRequest(): void
    {
        $pool = $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());
        $pool->close(0.0);

        $fresh = $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());

        self::assertNotSame($pool, $fresh);
        self::assertFalse($fresh->isClosed());
    }

    public function testStatsAreKeyedByPoolLabel(): void
    {
        $this->registry->poolFor(new PoolKey('a', 'app@db/app'), new PoolConfig(size: 2), $this->factory());

        $stats = $this->registry->stats();

        self::assertArrayHasKey('app@db/app', $stats);
        self::assertSame(2, $stats['app@db/app']->size);
    }

    public function testReleaseCurrentCoroutineReleasesLeasesInEveryPool(): void
    {
        $a = $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());
        $b = $this->registry->poolFor(new PoolKey('b', 'b'), new PoolConfig(), $this->factory());
        $this->registry->binder()->acquire($a);
        $this->registry->binder()->acquire($b);

        self::assertSame(2, $this->registry->releaseCurrentCoroutine());
        self::assertSame(0, $a->stats()->inUse);
        self::assertSame(0, $b->stats()->inUse);
    }

    public function testDrainAllDrainsEveryPoolWithoutClosingIt(): void
    {
        $a = $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());
        $lease = $this->registry->binder()->acquire($a);

        $this->registry->drainAll();

        self::assertTrue($a->isDraining());
        self::assertFalse($a->isClosed());
        self::assertSame(1, $this->registry->count());
        $lease->release();
        self::assertSame(0, $a->stats()->idle, 'При drain возвращённое соединение закрывается');
    }

    public function testADisabledPdoHookIsLoggedOnceAndThePoolStillWorks(): void
    {
        $logger = new RecordingLogger();
        $this->api->hookEnabled = false;
        $registry = new PoolRegistry(
            logger: $logger,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );

        $pool = $registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());
        $registry->poolFor(new PoolKey('b', 'b'), new PoolConfig(), $this->factory());
        $pool->acquire();

        self::assertCount(1, $logger->messages('warning'), 'Один warning на реестр, не на каждый пул');
        self::assertStringContainsString('SWOOLE_HOOK_PDO_PGSQL', $logger->messages('warning')[0]);
    }

    public function testACoroutineApiThatCannotCancelIsLoggedOnceBecauseConnectTimeoutIsIgnored(): void
    {
        $logger = new RecordingLogger();
        $inner = $this->api;
        $tracing = new class ($inner) implements CoroutineApi {
            public function __construct(private readonly FakeCoroutineApi $inner)
            {
            }

            #[Override]
            public function cid(): int
            {
                return $this->inner->cid();
            }

            #[Override]
            public function inCoroutine(): bool
            {
                return $this->inner->inCoroutine();
            }

            #[Override]
            public function context(): ArrayAccess
            {
                return $this->inner->context();
            }

            #[Override]
            public function defer(Closure $callback): void
            {
                $this->inner->defer($callback);
            }

            #[Override]
            public function sleep(float $seconds): void
            {
                $this->inner->sleep($seconds);
            }

            #[Override]
            public function tick(float $seconds, Closure $callback): ?int
            {
                return $this->inner->tick($seconds, $callback);
            }

            #[Override]
            public function clearTimer(int $timerId): void
            {
                $this->inner->clearTimer($timerId);
            }

            #[Override]
            public function pdoHookEnabled(): bool
            {
                return $this->inner->pdoHookEnabled();
            }
        };
        $registry = new PoolRegistry(
            logger: $logger,
            api: $tracing,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );

        $registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());
        $registry->poolFor(new PoolKey('b', 'b'), new PoolConfig(), $this->factory());

        self::assertCount(1, $logger->messages('warning'));
        self::assertStringContainsString('connect_timeout не действует', $logger->messages('warning')[0]);
    }

    public function testNoCancellationWarningForTheStockApi(): void
    {
        $logger = new RecordingLogger();
        $registry = new PoolRegistry(
            logger: $logger,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );

        $registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());

        self::assertSame([], $logger->messages('warning'));
    }

    /** Вне корутины (или по своему сроку) второй close() возвращается раньше первого — пул ещё не закрыт. */
    public function testCloseAllKeepsAPoolThatIsStillClosingSoNoSecondPoolExceedsSize(): void
    {
        $key = new PoolKey('a', 'a');
        $pool = $this->registry->poolFor($key, new PoolConfig(), $this->factory());
        $held = $pool->acquire();
        $seen = null;
        $this->api->onSleep = function () use ($key, $pool, $held, &$seen): void {
            $this->api->onSleep = null;
            $this->registry->closeAll(0.0);
            $seen = [$this->registry->count(), $this->registry->poolFor($key, new PoolConfig(), $this->factory())];
            $pool->release($held, broken: false);
        };

        $pool->close(5.0);

        self::assertSame(1, $seen[0] ?? null, 'Закрывающийся пул остаётся в реестре');
        self::assertSame($pool, $seen[1] ?? null, 'poolFor() не создаёт второй пул на тот же DSN');
        $this->registry->closeAll(0.0);
        self::assertSame(0, $this->registry->count(), 'Закрытый пул реестр забывает');
    }

    public function testTwoConnectionsOnOneDsnWithDifferentPoolSettingsAreReportedOnce(): void
    {
        $logger = new RecordingLogger();
        $registry = new PoolRegistry(
            logger: $logger,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
        $key = new PoolKey('a', 'app@db/app');
        $pool = $registry->poolFor($key, new PoolConfig(connectTimeout: 5.0), $this->factory());

        self::assertSame($pool, $registry->poolFor($key, new PoolConfig(connectTimeout: 0.5), $this->factory()));
        $registry->poolFor($key, new PoolConfig(connectTimeout: 0.5), $this->factory());
        $registry->poolFor($key, new PoolConfig(connectTimeout: 5.0), $this->factory());

        $warnings = array_values(array_filter(
            $logger->records,
            static fn(array $record): bool => str_contains($record['message'], 'разными настройками'),
        ));
        self::assertCount(1, $warnings);
        self::assertSame(5.0, $warnings[0]['context']['used']['connect_timeout'] ?? null);
        self::assertSame(0.5, $warnings[0]['context']['ignored']['connect_timeout'] ?? null);
    }

    /** Coroutine::cancel($cid, true) прервал ожидание первого пула: остальные всё равно закрываются, без ожидания. */
    public function testCloseAllClosesEveryPoolEvenAfterOneCloseWasInterrupted(): void
    {
        $first = $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(maintenanceInterval: 5), $this->factory());
        $second = $this->registry->poolFor(new PoolKey('b', 'b'), new PoolConfig(maintenanceInterval: 5), $this->factory());
        $first->acquire();
        $second->acquire();
        $this->api->onSleep = static function (): void {
            throw new RuntimeException('отмена корутины');
        };

        try {
            $this->registry->closeAll(5.0);
            self::fail('Исключение отмены доходит до вызывающего');
        } catch (RuntimeException) {
        }

        self::assertTrue($first->isClosed());
        self::assertTrue($second->isClosed());
        self::assertCount(1, $this->api->sleeps, 'После прерывания остальные пулы не ждут');
        self::assertSame([], $this->api->timers);
        self::assertSame(0, $this->registry->count());
    }

    /**
     * Слушатель PoolCreated (или логгер предупреждений) уступил управление, и первый запрос другой корутины создал
     * пул на тот же DSN: второй стал бы сиротой — вне closeAll(), со своим таймером.
     */
    public function testAPoolCreatedWhileTheFirstWasBeingCreatedIsTheOnlyOne(): void
    {
        $dispatcher = new RecordingDispatcher();
        $registry = new PoolRegistry(
            dispatcher: $dispatcher,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
        $key = new PoolKey('a', 'a');
        $config = new PoolConfig(maintenanceInterval: 5);
        $other = null;
        $dispatcher->onDispatch = function (object $event) use ($registry, $key, $config, $dispatcher, &$other): void {
            if ($event instanceof PoolCreated) {
                $dispatcher->onDispatch = null;
                $other = $registry->poolFor($key, $config, $this->factory());
            }
        };

        $pool = $registry->poolFor($key, $config, $this->factory());

        self::assertSame($other, $pool);
        self::assertSame($pool, $registry->poolFor($key, $config, $this->factory()));
        self::assertCount(1, $this->api->timers, 'Таймер лишнего пула снят');
        self::assertCount(1, $dispatcher->of(PoolCreated::class), 'Лишний пул даже не создаётся');
        self::assertCount(0, $dispatcher->of(PoolClosed::class), 'PoolClosed с той же меткой «закрыл» бы живой пул');
        $registry->closeAll(0.0);
        self::assertSame([], $this->api->timers);
    }

    /** Логгер предупреждения о выключенном хуке уступил управление, и другая корутина создала пул на тот же DSN. */
    public function testAPoolCreatedWhileAWarningWasBeingLoggedIsTheOnlyOne(): void
    {
        $this->api->hookEnabled = false;
        $key = new PoolKey('a', 'a');
        $other = null;
        $logger = new class extends AbstractLogger {
            public ?Closure $onLog = null;

            #[Override]
            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ($this->onLog !== null) {
                    ($this->onLog)();
                }
            }
        };
        $dispatcher = new RecordingDispatcher();
        $registry = new PoolRegistry(
            dispatcher: $dispatcher,
            logger: $logger,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
        $logger->onLog = function () use ($registry, $key, &$other): void {
            $other ??= $registry->poolFor($key, new PoolConfig(), $this->factory());
        };

        $pool = $registry->poolFor($key, new PoolConfig(), $this->factory());

        self::assertSame($other, $pool);
        self::assertCount(1, $dispatcher->of(PoolCreated::class));
    }

    public function testAPoolClosedByAPoolCreatedListenerStartsNoMaintenanceTimer(): void
    {
        $dispatcher = new RecordingDispatcher();
        $registry = new PoolRegistry(
            dispatcher: $dispatcher,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
        $dispatcher->onDispatch = static function (object $event) use ($registry): void {
            if ($event instanceof PoolCreated) {
                $registry->closeAll(0.0);
            }
        };

        $pool = $registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(maintenanceInterval: 5), $this->factory());

        self::assertTrue($pool->isClosed());
        self::assertSame([], $this->api->timers, 'Таймер закрытого пула держал бы event loop');
    }

    /** Свой lease вызывающей корутины, пока она ждёт в close(), вернуть некому. */
    public function testCloseAllDoesNotWaitForTheCallersOwnLease(): void
    {
        $pool = $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());
        $lease = $this->registry->binder()->acquire($pool);
        $this->api->onSleep = function (float $seconds): void {
            $this->clock->advance($seconds);
        };

        $this->registry->closeAll(5.0);

        self::assertSame([], $this->api->sleeps);
        self::assertTrue($lease->isReleased());
        self::assertTrue($pool->isClosed());
    }

    /** close() уступает управление: пул, созданный другой корутиной за это время, тоже закрывается. */
    public function testCloseAllAlsoClosesAPoolCreatedWhileItWaited(): void
    {
        $first = $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());
        $this->api->switchTo(2);
        $held = $first->acquire();
        $this->api->switchTo(1);
        $late = null;
        $this->api->onSleep = function (float $seconds) use ($first, $held, &$late): void {
            $this->clock->advance($seconds);

            if ($late === null) {
                $late = $this->registry->poolFor(new PoolKey('b', 'b'), new PoolConfig(maintenanceInterval: 5), $this->factory());
                $first->release($held, broken: false);
            }
        };

        $this->registry->closeAll(5.0);

        self::assertNotNull($late);
        self::assertTrue($late->isClosed(), 'Пул, созданный во время ожидания, остался бы открытым');
        self::assertSame([], $this->api->timers, 'Его таймер держал бы event loop');
        self::assertSame(0, $this->registry->count());
    }

    /** Пулы, отличающиеся только параметрами вне метки (sslmode, driverOptions), видны в stats() оба, и ключ не зависит от порядка создания. */
    public function testStatsKeepsEveryPoolWhenTwoShareALabel(): void
    {
        $this->registry->poolFor(new PoolKey('h1', 'app@db:5432/app'), new PoolConfig(), $this->factory());
        $this->registry->poolFor(new PoolKey('h2-0123456789', 'app@db:5432/app'), new PoolConfig(), $this->factory());

        $stats = $this->registry->stats();

        self::assertSame(['app@db:5432/app#h1', 'app@db:5432/app#h2-01234'], array_keys($stats));
        self::assertSame(array_keys($stats), array_values(array_map(static fn(PoolStats $s): string => $s->label, $stats)));
    }

    /** На месте закрытого пула poolFor() создаёт новый под тем же DSN: closeAll() закрывает и его. */
    public function testCloseAllAlsoClosesAReplacementPoolOnTheSameDsn(): void
    {
        $keyA = new PoolKey('a', 'a');
        $first = $this->registry->poolFor($keyA, new PoolConfig(), $this->factory());
        $second = $this->registry->poolFor(new PoolKey('b', 'b'), new PoolConfig(), $this->factory());
        $this->api->switchTo(2);
        $held = $second->acquire();
        $this->api->switchTo(1);
        $replacement = null;
        $this->api->onSleep = function (float $seconds) use ($keyA, $second, $held, &$replacement): void {
            $this->clock->advance($seconds);

            if ($replacement === null) {
                $replacement = $this->registry->poolFor($keyA, new PoolConfig(maintenanceInterval: 5), $this->factory());
                $second->release($held, broken: false);
            }
        };

        $this->registry->closeAll(5.0);

        self::assertTrue($first->isClosed());
        self::assertNotNull($replacement);
        self::assertNotSame($first, $replacement);
        self::assertTrue($replacement->isClosed(), 'Новый пул на том же DSN остался бы открытым');
        self::assertSame([], $this->api->timers);
    }

    public function testAPoolDrainedByAPoolCreatedListenerStartsNoMaintenanceTimer(): void
    {
        $dispatcher = new RecordingDispatcher();
        $registry = new PoolRegistry(
            dispatcher: $dispatcher,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
        $dispatcher->onDispatch = static function (object $event) use ($registry): void {
            if ($event instanceof PoolCreated) {
                $registry->drainAll();
            }
        };

        $registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(maintenanceInterval: 5), $this->factory());

        self::assertSame([], $this->api->timers, 'Таймер осушенного пула держал бы event loop на reload');
    }

    /** Логгер предупреждения о разных настройках уступил управление, и пул за это время закрыли. */
    public function testAPoolClosedWhileTheSettingsWarningWasLoggedIsNotHandedOut(): void
    {
        $logger = new class extends AbstractLogger {
            public ?Closure $onLog = null;

            #[Override]
            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ($this->onLog !== null) {
                    ($this->onLog)();
                }
            }
        };
        $registry = new PoolRegistry(
            logger: $logger,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
        $key = new PoolKey('a', 'a');
        $first = $registry->poolFor($key, new PoolConfig(connectTimeout: 5.0), $this->factory());
        $logger->onLog = static function () use ($logger, $first): void {
            $logger->onLog = null;
            $first->close(0.0);
        };

        $pool = $registry->poolFor($key, new PoolConfig(connectTimeout: 0.5), $this->factory());

        self::assertTrue($first->isClosed());
        self::assertFalse($pool->isClosed(), 'Закрытый пул отказал бы каждому acquire()');
    }

    /** drainTimeout — общий срок: на остановке воркера его ограничивает max_wait_time, а не число пулов. */
    public function testCloseAllSharesOneDeadlineAcrossPools(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            $pool = $this->registry->poolFor(new PoolKey($name, $name), new PoolConfig(), $this->factory());
            $this->api->switchTo(2);
            $pool->acquire();
            $this->api->switchTo(1);
        }

        $this->api->onSleep = function (float $seconds): void {
            $this->clock->advance($seconds);
        };

        $this->registry->closeAll(1.0);

        self::assertEqualsWithDelta(1.0, array_sum($this->api->sleeps), 0.051);
    }

    /**
     * Корутины, которые всё ещё ходят в БД, пересоздают закрытые пулы: closeAll() всё равно выходит по сроку, а пул,
     * созданный до его истечения, закрывает последним проходом без ожидания.
     */
    public function testCloseAllEndsAtItsDeadlineEvenIfPoolsKeepBeingRecreated(): void
    {
        $dispatcher = new RecordingDispatcher();
        $registry = new PoolRegistry(
            dispatcher: $dispatcher,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
        $key = new PoolKey('a', 'a');
        $config = new PoolConfig();
        $factory = $this->factory();
        $this->api->switchTo(2);
        $registry->poolFor($key, $config, $factory)->acquire();
        $this->api->switchTo(1);
        /** @var list<Pool> $recreated */
        $recreated = [];
        $dispatcher->onDispatch = function (object $event) use ($registry, $key, $config, $factory, &$recreated): void {
            if ($event instanceof PoolClosed && count($recreated) < 100) {
                $pool = $registry->poolFor($key, $config, $factory);
                $recreated[] = $pool;
                $this->api->switchTo(2);
                $pool->acquire();
                $this->api->switchTo(1);
            }
        };
        $this->api->onSleep = function (float $seconds): void {
            $this->clock->advance($seconds);
        };

        $registry->closeAll(1.0);

        self::assertLessThan(1.1, array_sum($this->api->sleeps), 'Срок плюс не больше одной ступени ожидания');
        self::assertLessThan(100, count($recreated), 'closeAll() не вышел по сроку');
        $createdWhileWaiting = $recreated[0] ?? null;
        self::assertNotNull($createdWhileWaiting);
        self::assertTrue($createdWhileWaiting->isClosed(), 'Пул, созданный во время ожидания, остался бы открытым');
    }

    /**
     * Старый пул освобождается, и созданный позже может получить его id: по id без ссылки на сам объект новый пул
     * сошёл бы за уже закрытый и остался бы открытым со своим таймером. Ключи, конфиги и фабрика созданы заранее,
     * чтобы освободившийся id достался именно пулу.
     */
    public function testCloseAllDoesNotMistakeANewPoolForAFreedOne(): void
    {
        $keyA = new PoolKey('a', 'a');
        $keyC = new PoolKey('c', 'c');
        $config = new PoolConfig();
        $withTimer = new PoolConfig(maintenanceInterval: 5);
        $factory = $this->factory();
        $this->registry->poolFor($keyA, $config, $factory);
        $b = $this->registry->poolFor(new PoolKey('b', 'b'), $config, $factory);
        $this->api->switchTo(2);
        $heldB = $b->acquire();
        $this->api->switchTo(1);
        $heldA2 = null;
        $late = null;
        $step = 0;
        $this->api->onSleep = function (float $seconds) use (
            $keyA,
            $keyC,
            $config,
            $withTimer,
            $factory,
            $b,
            $heldB,
            &$heldA2,
            &$late,
            &$step,
        ): void {
            $this->clock->advance($seconds);
            $step++;

            if ($step === 1) {
                $this->api->switchTo(2);
                $heldA2 = $this->registry->poolFor($keyA, $config, $factory)->acquire();
                $this->api->switchTo(1);
                $b->release($heldB, broken: false);
            } elseif ($step === 2 && $heldA2 !== null) {
                $late = $this->registry->poolFor($keyC, $withTimer, $factory);
                $this->registry->get('a')?->release($heldA2, broken: false);
            }
        };

        $this->registry->closeAll(5.0);

        self::assertNotNull($late);
        self::assertTrue($late->isClosed(), 'Новый пул сошёл за уже закрытый');
        self::assertSame([], $this->api->timers);
    }

    /** Пул, закрытый мимо closeAll(), лежит в реестре до следующего poolFor(): ни в count(), ни в stats() его нет. */
    public function testAClosedPoolLeftInTheRegistryIsNotReported(): void
    {
        $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory())->close(0.0);

        self::assertSame(0, $this->registry->count());
        self::assertSame([], $this->registry->all());
        self::assertSame([], $this->registry->stats());
        self::assertNull($this->registry->get('a'));
    }

    /** Свой lease в пуле, до которого очередь ещё не дошла, держал бы то, чего ждут в уже закрываемом. */
    public function testCloseAllReturnsAllTheCallersLeasesBeforeItWaits(): void
    {
        $first = $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());
        $own = $this->registry->binder()->acquire(
            $this->registry->poolFor(new PoolKey('b', 'b'), new PoolConfig(), $this->factory()),
        );
        $this->api->switchTo(2);
        $held = $first->acquire();
        $this->api->switchTo(1);
        $releasedBeforeTheWait = null;
        $this->api->onSleep = function (float $seconds) use ($first, $held, $own, &$releasedBeforeTheWait): void {
            $this->clock->advance($seconds);

            if ($releasedBeforeTheWait === null) {
                $releasedBeforeTheWait = $own->isReleased();
                $first->release($held, broken: false);
            }
        };

        $this->registry->closeAll(5.0);

        self::assertTrue($releasedBeforeTheWait);
    }

    /**
     * Пока писалось предупреждение о настройках найденного пула, тот закрыли, а другая корутина положила на его место
     * новый: его и нужно отдать — затёртый своим, он остался бы сиротой вне closeAll().
     */
    public function testAPoolPutInPlaceOfOneClosedDuringTheSettingsWarningIsNotOverwritten(): void
    {
        $logger = new class extends AbstractLogger {
            public ?Closure $onLog = null;

            #[Override]
            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ($this->onLog !== null) {
                    ($this->onLog)();
                }
            }
        };
        $registry = new PoolRegistry(
            logger: $logger,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
        $key = new PoolKey('a', 'a');
        $mine = new PoolConfig(connectTimeout: 0.5);
        $theirs = new PoolConfig(connectTimeout: 5.0);
        $factory = $this->factory();
        $this->api->hookEnabled = false;
        $replacement = null;
        $step = 0;
        $logger->onLog = static function () use ($registry, $key, $mine, $theirs, $factory, &$replacement, &$step): void {
            $step++;

            if ($step === 1) {
                // Предупреждение о выключенном хуке: другая корутина успевает создать пул со своими настройками.
                $registry->poolFor($key, $theirs, $factory);
            } elseif ($step === 2) {
                // Предупреждение о разных настройках: пул закрывают, и третья корутина кладёт на его место новый.
                $registry->get('a')?->close(0.0);
                $replacement = $registry->poolFor($key, $mine, $factory);
            }
        };

        $pool = $registry->poolFor($key, $mine, $factory);

        self::assertNotNull($replacement);
        self::assertSame($replacement, $pool);
        self::assertSame($replacement, $registry->get('a'));
    }

    /** Логгер предупреждения о fork уступил управление: пул, созданный за это время другой корутиной, не выбрасывается. */
    public function testAPoolCreatedWhileTheForkWarningWasLoggedStaysRegistered(): void
    {
        $logger = new class extends AbstractLogger {
            public ?Closure $onLog = null;

            #[Override]
            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ($this->onLog !== null) {
                    ($this->onLog)();
                }
            }
        };
        $registry = new PoolRegistry(
            logger: $logger,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
        $factory = $this->factory();
        $registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $factory);
        $this->forkWorker($registry);
        $other = null;
        $logger->onLog = static function () use ($logger, $registry, $factory, &$other): void {
            $logger->onLog = null;
            $other = $registry->poolFor(new PoolKey('b', 'b'), new PoolConfig(), $factory);
        };

        $registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $factory);

        self::assertNotNull($other);
        self::assertSame($other, $registry->get('b'), 'Пул второй корутины выпал бы из реестра');
        self::assertSame(2, $registry->count());
    }

    /** LeaseBinder хранит lease корутины в одном контексте на все реестры: чужие closeAll() не трогает. */
    public function testCloseAllLeavesTheCallersLeasesInOtherRegistriesAlone(): void
    {
        $other = new PoolRegistry(
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
        $foreign = $other->binder()->acquire($other->poolFor(new PoolKey('b', 'b'), new PoolConfig(), $this->factory()));
        $own = $this->registry->binder()->acquire(
            $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory()),
        );

        $this->registry->closeAll(0.0);

        self::assertTrue($own->isReleased());
        self::assertFalse($foreign->isReleased(), 'Транзакция в пуле другого реестра откатилась бы');
    }

    /** @return iterable<string, array{Closure(PoolRegistry): void}> */
    public static function operationsOnEveryPool(): iterable
    {
        yield 'drainAll' => [static fn(PoolRegistry $registry) => $registry->drainAll()];
        yield 'closeAll' => [static fn(PoolRegistry $registry) => $registry->closeAll(0.0)];
        yield 'warmUpAll' => [static fn(PoolRegistry $registry) => $registry->warmUpAll()];
    }

    /** Сокеты пулов, унаследованных от родителя, общие с ним: закрытие отправило бы Terminate в его сессию. */
    #[DataProvider('operationsOnEveryPool')]
    public function testAForkedWorkerLeavesTheParentsPoolsAlone(Closure $operation): void
    {
        $factory = $this->factory();
        $pool = $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(minIdle: 2), $factory);
        $pool->release($pool->acquire(), broken: false);
        $this->forkWorker($this->registry);

        $operation($this->registry);

        self::assertFalse($pool->isClosed());
        self::assertSame(1, $pool->stats()->idle);
        self::assertCount(1, $factory->opened);
        self::assertSame(0, $this->registry->count());
    }

    /** @return iterable<string, array{Closure(PoolRegistry): mixed, mixed}> */
    public static function readsOfThePools(): iterable
    {
        yield 'count' => [static fn(PoolRegistry $registry) => $registry->count(), 0];
        yield 'all' => [static fn(PoolRegistry $registry) => $registry->all(), []];
        yield 'get' => [static fn(PoolRegistry $registry) => $registry->get('a'), null];
        yield 'stats' => [static fn(PoolRegistry $registry) => $registry->stats(), []];
    }

    #[DataProvider('readsOfThePools')]
    public function testAForkedWorkerDoesNotSeeTheParentsPools(Closure $read, mixed $expected): void
    {
        $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());
        $this->forkWorker($this->registry);

        self::assertSame($expected, $read($this->registry));
    }

    /** У пула, пересозданного на месте закрытого, действуют уже другие настройки: о расхождении — заново. */
    public function testAPoolRecreatedOnTheSameDsnWarnsAboutDifferingSettingsAgain(): void
    {
        $logger = new RecordingLogger();
        $registry = new PoolRegistry(
            logger: $logger,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
        $key = new PoolKey('a', 'app@db/app');
        $fast = new PoolConfig(connectTimeout: 0.5);
        $slow = new PoolConfig(connectTimeout: 5.0);
        $first = $registry->poolFor($key, $fast, $this->factory());
        $registry->poolFor($key, $slow, $this->factory());
        $first->close(0.0);
        $registry->poolFor($key, $slow, $this->factory());

        $registry->poolFor($key, $fast, $this->factory());

        $warnings = array_values(array_filter(
            $logger->records,
            static fn(array $r): bool => str_contains($r['message'], 'разными настройками'),
        ));
        self::assertCount(2, $warnings);
        self::assertSame($slow->toArray(), $warnings[1]['context']['used'] ?? null);
    }

    /** Предупреждения родителя ушли в его лог: воркер после fork предупреждает заново. */
    public function testAForkedWorkerWarnsAboutDifferingPoolSettingsAgain(): void
    {
        $logger = new RecordingLogger();
        $registry = new PoolRegistry(
            logger: $logger,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
        $key = new PoolKey('a', 'app@db/app');
        $registry->poolFor($key, new PoolConfig(connectTimeout: 5.0), $this->factory());
        $registry->poolFor($key, new PoolConfig(connectTimeout: 0.5), $this->factory());
        $this->forkWorker($registry);

        $registry->poolFor($key, new PoolConfig(connectTimeout: 5.0), $this->factory());
        $registry->poolFor($key, new PoolConfig(connectTimeout: 0.5), $this->factory());

        $warnings = array_filter(
            $logger->messages('warning'),
            static fn(string $message): bool => str_contains($message, 'разными настройками'),
        );
        self::assertCount(2, $warnings);
    }

    public function testCloseAllLogsTheFailuresAfterTheFirstOneItRethrows(): void
    {
        $logger = new RecordingLogger();
        $registry = new PoolRegistry(
            logger: $logger,
            api: $this->api,
            clock: $this->clock,
            slotsFactory: static fn(int $size): Slots => new class ($size) implements Slots {
                private CountingSlots $inner;

                public function __construct(int $size)
                {
                    $this->inner = new CountingSlots($size);
                }

                #[Override]
                public function acquire(float $timeout): SlotResult
                {
                    return $this->inner->acquire($timeout);
                }

                #[Override]
                public function tryAcquire(): bool
                {
                    return $this->inner->tryAcquire();
                }

                #[Override]
                public function release(): void
                {
                    $this->inner->release();
                }

                #[Override]
                public function available(): int
                {
                    return $this->inner->available();
                }

                #[Override]
                public function waiting(): int
                {
                    return $this->inner->waiting();
                }

                #[Override]
                public function close(): void
                {
                    throw new RuntimeException('канал не закрылся');
                }
            },
        );
        $registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(), $this->factory());
        $registry->poolFor(new PoolKey('b', 'b'), new PoolConfig(), $this->factory());

        try {
            $registry->closeAll(0.0);
            self::fail('Первое исключение доходит до вызывающего');
        } catch (RuntimeException) {
        }

        self::assertSame(['swoole_pool: закрытие пула не удалось'], $logger->messages('error'));
        self::assertSame(0, $registry->count());
    }

    public function testWarmUpAllFillsEveryPoolToMinIdle(): void
    {
        $this->registry->poolFor(new PoolKey('a', 'a'), new PoolConfig(size: 3, minIdle: 2), $this->factory());

        $this->registry->warmUpAll();

        self::assertSame(2, $this->registry->stats()['a']->idle);
    }

    /** Реестр видит себя в другом процессе — как воркер, унаследовавший его от master. */
    private function forkWorker(PoolRegistry $registry): void
    {
        (new ReflectionProperty(PoolRegistry::class, 'pid'))->setValue($registry, (int)getmypid() + 1);
    }

    private function factory(): FakeConnectionFactory
    {
        return new FakeConnectionFactory($this->clock);
    }
}
