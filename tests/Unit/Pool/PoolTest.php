<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Pool;

use Closure;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use PDOException;
use Psr\Log\AbstractLogger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SwooleDoctrinePool\Config\PoolConfig;
use SwooleDoctrinePool\Event\AcquireTimedOut;
use SwooleDoctrinePool\Event\ConnectionClosed;
use SwooleDoctrinePool\Event\ConnectionOpened;
use SwooleDoctrinePool\Event\ConnectTimedOut;
use SwooleDoctrinePool\Event\EventEmitter;
use SwooleDoctrinePool\Event\LeaseAcquired;
use SwooleDoctrinePool\Event\PoolClosed;
use SwooleDoctrinePool\Event\PoolCreated;
use SwooleDoctrinePool\Event\RolledBackOnRelease;
use SwooleDoctrinePool\Exception\AcquireTimeoutException;
use SwooleDoctrinePool\Exception\ConnectTimeoutException;
use SwooleDoctrinePool\Exception\HostNotResolvedException;
use SwooleDoctrinePool\Exception\PoolClosedException;
use SwooleDoctrinePool\Pool\CloseReason;
use SwooleDoctrinePool\Pool\CountingSlots;
use SwooleDoctrinePool\Pool\Pool;
use SwooleDoctrinePool\Pool\PoolKey;
use SwooleDoctrinePool\Pool\Slots;
use SwooleDoctrinePool\Pool\SlotResult;
use SwooleDoctrinePool\Tests\Unit\Fake\CallbackSlots;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeClock;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeConnectionFactory;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeCoroutineApi;
use SwooleDoctrinePool\Tests\Unit\Fake\RecordingDispatcher;
use SwooleDoctrinePool\Tests\Unit\Fake\RecordingLogger;
use Stringable;

use function ini_set;

#[CoversClass(Pool::class)]
final class PoolTest extends TestCase
{
    private FakeClock $clock;
    private FakeConnectionFactory $factory;
    private FakeCoroutineApi $api;
    private CountingSlots $slots;
    private RecordingDispatcher $dispatcher;
    private RecordingLogger $logger;

    #[Override]
    protected function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->factory = new FakeConnectionFactory($this->clock);
        $this->api = new FakeCoroutineApi();
        $this->dispatcher = new RecordingDispatcher();
        $this->logger = new RecordingLogger();
    }

    public function testASlotIsReservedBeforeConnectingSoAConcurrentColdAcquireCannotOverProvision(): void
    {
        $pool = $this->pool(['size' => 1]);
        $nested = null;

        $this->factory->onOpen = function () use ($pool, &$nested): void {
            $this->factory->onOpen = null;

            // Пока первый коннект «висит», вторая корутина приходит за соединением.
            try {
                $pool->acquire();
            } catch (AcquireTimeoutException $e) {
                $nested = $e;
            }
        };

        $pool->acquire();

        self::assertInstanceOf(AcquireTimeoutException::class, $nested, 'Второй acquire обязан ждать слот, а не открывать соединение');
        self::assertSame(1, $pool->stats()->createdTotal, 'Открыто больше соединений, чем size');
    }

    public function testAFailedConnectReturnsTheSlotAndPropagatesTheException(): void
    {
        $pool = $this->pool(['size' => 2]);
        $this->factory->failWith = new PDOException('could not connect to server');

        try {
            $pool->acquire();
            self::fail('Ожидалось исключение подключения');
        } catch (PdoDriverException) {
        }

        self::assertSame(2, $this->slots->available(), 'Слот не вернулся после неудачного коннекта');
        self::assertSame(0, $pool->stats()->connecting);
        self::assertSame(0, $pool->stats()->connectTimeoutsTotal);
        self::assertSame([], $this->api->timers, 'Таймер connect_timeout пережил коннект');
        $this->assertInvariant($pool);
    }

    /** Возврат слота будит ждущую корутину, и та может осушить пул: прогрев не открывает ему новых соединений. */
    public function testWarmUpStopsWhenThePoolIsDrainedBetweenConnections(): void
    {
        $slots = new CallbackSlots(new CountingSlots(3));
        $pool = new Pool(
            new PoolKey('hash', 'app@db:5432/app'),
            PoolConfig::fromArray(['size' => 3, 'min_idle' => 3]),
            $this->factory,
            $slots,
            $this->api,
            $this->clock,
            new EventEmitter($this->dispatcher, $this->logger),
        );
        $slots->onRelease = static function () use ($pool, $slots): void {
            $slots->onRelease = null;
            $pool->drain();
        };

        $pool->warmUp();

        self::assertCount(1, $this->factory->opened);
    }

    /** Возврат токена переключает на ждущую его корутину: её работа до следующей уступки — не ожидание коннекта. */
    public function testTheConnectWaitIsMeasuredBeforeTheSlotWakesTheNextWaiter(): void
    {
        $clock = $this->clock;
        $slots = new class (new CountingSlots(2), $clock) implements Slots {
            public function __construct(private readonly CountingSlots $inner, private readonly FakeClock $clock)
            {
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
                $this->clock->advance(0.3);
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
                $this->inner->close();
            }
        };
        $pool = new Pool(
            new PoolKey('hash', 'app@db:5432/app'),
            PoolConfig::fromArray(['size' => 2, 'connect_timeout' => 0.5]),
            $this->factory,
            $slots,
            $this->api,
            $this->clock,
            new EventEmitter($this->dispatcher, $this->logger),
        );
        $this->hangUntilTheDeadline();

        try {
            $pool->acquire();
            self::fail('Зависший коннект обязан закончиться по connect_timeout');
        } catch (ConnectTimeoutException) {
        }

        self::assertSame(0.5, $this->dispatcher->of(ConnectTimedOut::class)[0]->waitedSeconds);
    }

    public function testAHangingConnectIsCancelledAtConnectTimeoutAndTheSlotIsReturned(): void
    {
        $pool = $this->pool(['size' => 2, 'connect_timeout' => 0.5]);
        $this->hangUntilTheDeadline();
        $timersAtEvent = null;
        $this->dispatcher->onDispatch = function (object $event) use (&$timersAtEvent): void {
            if ($event instanceof ConnectTimedOut) {
                $timersAtEvent = $this->api->timers;
            }
        };

        try {
            $pool->acquire();
            self::fail('Зависший коннект обязан закончиться по connect_timeout');
        } catch (ConnectTimeoutException $e) {
            self::assertSame('08001', $e->getSQLState());
            self::assertInstanceOf(PdoDriverException::class, $e->getPrevious());
        }

        self::assertSame([1], $this->api->cancelled, 'Прерывается ожидание той корутины, что подключалась');
        self::assertSame(2, $this->slots->available(), 'Слот не вернулся после прерванного коннекта');
        self::assertSame(1, $pool->stats()->connectTimeoutsTotal);
        $this->assertInvariant($pool);

        $event = $this->dispatcher->of(ConnectTimedOut::class)[0];
        self::assertSame(1, $event->cid);
        self::assertSame(0.5, $event->waitedSeconds);
        self::assertSame(0, $event->stats->connecting, 'Снимок в событии — уже после возврата слота');
        self::assertSame([], $timersAtEvent, 'Периодический таймер прервал бы ввод-вывод слушателя события');

        $this->factory->onOpen = null;
        $this->factory->failWith = null;
        $pool->acquire();
        self::assertSame(1, $pool->stats()->createdTotal, 'После таймаута пул подключается как обычно');
    }

    public function testASuccessfulConnectDisarmsTheDeadlineBeforeTheCoroutineYieldsAgain(): void
    {
        $pool = $this->pool(['connect_timeout' => 0.25]);
        $armed = [];
        $this->factory->onOpen = function () use (&$armed): void {
            $armed = array_values($this->api->timers);
        };

        $pool->acquire();

        self::assertCount(1, $armed);
        self::assertSame(0.25, $armed[0][0]);
        self::assertSame([], $this->api->timers, 'Живой таймер прервал бы следующий запрос этой корутины');
        self::assertSame([], $this->api->cancelled);
    }

    public function testADeadlineThatCouldNotCancelKeepsTryingUntilItDoes(): void
    {
        $pool = $this->pool(['connect_timeout' => 0.5]);
        $this->factory->onOpen = function (): void {
            // Срок истёк, пока корутина стояла в неотменяемом ожидании: прервать нечего.
            $this->api->cancellable = false;
            $this->api->runTimers();
            self::assertCount(1, $this->api->timers, 'Срок не должен сниматься после неудачной попытки');

            $this->api->cancellable = true;
            $this->api->interruptWith = self::interruptedWait();
            $this->api->runTimers();
        };

        $this->expectException(ConnectTimeoutException::class);

        try {
            $pool->acquire();
        } finally {
            self::assertSame([1], $this->api->cancelled);
            self::assertSame([], $this->api->timers);
        }
    }

    /** Отмена дошла, а драйвер снова встал в ожидание (так делал Swoole 6.2.3): повторять отмену незачем. */
    public function testADeadlineThatCancelledStopsFiring(): void
    {
        $pool = $this->pool(['connect_timeout' => 0.5]);
        $this->factory->onOpen = function (): void {
            $this->api->runTimers();
            $this->api->runTimers();
            $this->api->runTimers();
        };

        $pool->acquire();

        self::assertSame([1], $this->api->cancelled, 'Таймер срока прерывал бы ожидание каждые connect_timeout');
        self::assertSame([], $this->api->timers);
    }

    public function testAFailureToArmTheDeadlineReturnsTheSlot(): void
    {
        $pool = $this->pool(['size' => 2]);
        $this->api->tickFails = new RuntimeException('add timer failed');

        try {
            $pool->acquire();
            self::fail('Ожидалось исключение постановки таймера');
        } catch (RuntimeException) {
        }

        self::assertSame(2, $this->slots->available(), 'Слот утёк вместе с исключением таймера');
        self::assertSame(0, $pool->stats()->connecting);
        $this->assertInvariant($pool);
    }

    public function testAFailureTheTimerDidNotCauseIsNotReportedAsATimeout(): void
    {
        $pool = $this->pool();
        $this->api->cancellable = false;
        $this->factory->onOpen = function (): void {
            $this->api->runTimers();
            $this->factory->failWith = new PDOException('password authentication failed');
        };

        try {
            $pool->acquire();
            self::fail('Ожидалась ошибка подключения');
        } catch (ConnectTimeoutException) {
            self::fail('Таймер ничего не прервал — это не таймаут');
        } catch (PdoDriverException) {
        }

        self::assertSame(0, $pool->stats()->connectTimeoutsTotal);
        self::assertSame([], $this->dispatcher->of(ConnectTimedOut::class));
        self::assertSame([], $this->api->timers);
    }

    /** Прерванная корутина могла уступить управление (сторонний драйвер логирует отказ) до catch пула. */
    public function testAnInterruptionThatSurfacesAfterTheTimerReturnedIsStillATimeout(): void
    {
        $pool = $this->pool();
        $this->factory->onOpen = function (): void {
            $this->api->runTimers();
            $this->factory->failWith = self::interruptedWaitPdo();
        };

        try {
            $pool->acquire();
            self::fail('Ожидался таймаут подключения');
        } catch (ConnectTimeoutException) {
        }

        self::assertSame(1, $pool->stats()->connectTimeoutsTotal);
    }

    /** Срок истёк, пока имя разбирал DNS: в тексте должен быть DNS, а не Postgres. */
    public function testADeadlineReachedWhileResolvingTheHostNamesTheDns(): void
    {
        $pool = $this->pool(['connect_timeout' => 0.5]);
        $this->factory->onOpen = function (): void {
            $this->api->interruptWith = HostNotResolvedException::interrupted('db');
            $this->api->runTimers();
        };

        try {
            $pool->acquire();
            self::fail('Ожидался таймаут подключения');
        } catch (ConnectTimeoutException $e) {
            self::assertStringContainsString('DNS не разобрал имя сервера', $e->getMessage());
            self::assertInstanceOf(HostNotResolvedException::class, $e->getPrevious());
        }

        self::assertSame(1, $pool->stats()->connectTimeoutsTotal);
        $this->assertInvariant($pool);
    }

    /** DNS отказал сам, раньше срока: это не таймаут, слот возвращается. */
    public function testAHostThatDoesNotResolveIsNotReportedAsATimeout(): void
    {
        $pool = $this->pool(['size' => 2]);
        $this->factory->onOpen = static fn(): never => throw HostNotResolvedException::noAddress('db');

        try {
            $pool->acquire();
            self::fail('Ожидался отказ разбора имени');
        } catch (HostNotResolvedException $e) {
            self::assertSame('08006', $e->getSQLState());
        }

        self::assertSame(0, $pool->stats()->connectTimeoutsTotal);
        self::assertSame(2, $this->slots->available());
    }

    /** С несколькими адресами хоста libpq кладёт в текст ошибки прошлые попытки — прерванная остаётся 08006. */
    public function testAnInterruptedConnectToTheLastOfSeveralHostsIsStillATimeout(): void
    {
        $pool = $this->pool();
        $this->factory->onOpen = function (): void {
            $error = new PDOException('SQLSTATE[08006] [7] Connection refused');
            $error->errorInfo = [
                '08006',
                7,
                "Connection refused\n\tIs the server running on that host and accepting TCP/IP connections?\n"
                    . 'connection to server at "127.0.0.1", port 5432 failed: ',
            ];
            $this->api->interruptWith = PdoDriverException::new($error);
            $this->api->runTimers();
        };

        $this->expectException(ConnectTimeoutException::class);

        $pool->acquire();
    }

    /** Сервер оборвал соединение посреди SET NAMES после впустую сработавшего cancel(): это не таймаут. */
    public function testAServerThatClosedTheSocketMidQueryAfterAFutileCancelIsNotATimeout(): void
    {
        $pool = $this->pool();
        $this->factory->onOpen = function (): void {
            $this->api->runTimers();
            $error = new PDOException('SQLSTATE[HY000]: General error: 7 server closed the connection unexpectedly');
            $error->errorInfo = ['HY000', 7, 'server closed the connection unexpectedly'];
            $this->factory->failWith = $error;
        };

        try {
            $pool->acquire();
            self::fail('Ожидалась ошибка сервера');
        } catch (ConnectTimeoutException) {
            self::fail('Обрыв посреди запроса — не таймаут подключения');
        } catch (PdoDriverException $e) {
            self::assertSame('HY000', $e->getSQLState());
        }
    }

    /** Ответ сервера пришёл в тот же момент, что и срок: драйвер прочёл его, ошибка — с текстом сервера. */
    public function testAServerErrorThrownFromWithinCancelIsNotATimeout(): void
    {
        $pool = $this->pool();
        $this->factory->onOpen = function (): void {
            $error = new PDOException('SQLSTATE[57P01] [7] FATAL:  terminating connection due to administrator command');
            $error->errorInfo = ['57P01', 7, 'FATAL:  terminating connection due to administrator command'];
            $this->api->interruptWith = PdoDriverException::new($error);
            $this->api->runTimers();
        };

        try {
            $pool->acquire();
            self::fail('Ожидалась ошибка сервера');
        } catch (ConnectTimeoutException) {
            self::fail('Ошибка сервера — не таймаут, даже если пришла на сроке');
        } catch (PdoDriverException $e) {
            self::assertSame('57P01', $e->getSQLState());
        }

        self::assertSame(0, $pool->stats()->connectTimeoutsTotal);
    }

    /** cancel() успешен впустую: сторонний драйвер снова встаёт в ожидание, и ошибка сервера приходит позже. */
    public function testACancelThatInterruptedNothingDoesNotTurnALaterFailureIntoATimeout(): void
    {
        $pool = $this->pool();
        $this->factory->onOpen = function (): void {
            $this->api->runTimers();
            $this->factory->failWith = new PDOException('ERROR: query_wait_timeout');
        };

        try {
            $pool->acquire();
            self::fail('Ожидалась ошибка подключения');
        } catch (ConnectTimeoutException) {
            self::fail('cancel() ничего не прервал — это не таймаут');
        } catch (PdoDriverException $e) {
            self::assertStringContainsString('query_wait_timeout', $e->getMessage());
        }

        self::assertCount(1, $this->api->cancelled, 'Таймер обязан был попытаться прервать ожидание');
        self::assertSame(0, $pool->stats()->connectTimeoutsTotal);
        self::assertSame([], $this->dispatcher->of(ConnectTimedOut::class));
    }

    public function testNoDeadlineIsArmedOutsideACoroutine(): void
    {
        $this->api->leaveCoroutines();
        $pool = $this->pool();
        $armed = null;
        $this->factory->onOpen = function () use (&$armed): void {
            $armed = $this->api->timers;
        };

        $pool->acquire();

        self::assertSame([], $armed, 'Вне корутины прерывать нечем: Coroutine::cancel() не к чему применить');
    }

    public function testAWarmUpConnectThatTimesOutIsLoggedCountedAndReturnsItsSlot(): void
    {
        $pool = $this->pool(['size' => 2, 'min_idle' => 1]);
        $this->hangUntilTheDeadline();

        $pool->warmUp();

        self::assertSame(1, $pool->stats()->connectTimeoutsTotal);
        self::assertSame(['swoole_pool: прогрев пула не удался'], $this->logger->messages('warning'));
        self::assertSame(2, $this->slots->available());
        $this->assertInvariant($pool);
    }

    public function testReleaseRollsBackAnOpenTransactionThenDiscardsAndReportsIt(): void
    {
        $pool = $this->pool();
        $connection = $pool->acquire();
        $pdo = $this->factory->lastPdo();
        $pdo->inTransaction = true;

        $pool->release($connection, broken: false, viaDefer: true);

        self::assertSame(['rollBack', 'exec:DISCARD ALL'], $pdo->log, 'Сначала ROLLBACK, потом DISCARD ALL');
        self::assertSame(1, $pool->stats()->rollbacksOnReleaseTotal);
        self::assertSame(1, $pool->stats()->idle, 'После отката соединение пригодно и возвращается в пул');
        self::assertCount(1, $this->dispatcher->of(RolledBackOnRelease::class));
        self::assertTrue($this->dispatcher->of(RolledBackOnRelease::class)[0]->viaDefer);
        self::assertCount(1, $this->logger->messages('warning'));
    }

    public function testRollbackOnlyPolicySkipsDiscardAll(): void
    {
        $pool = $this->pool(['reset_on_release' => 'rollback_only']);
        $connection = $pool->acquire();
        $pdo = $this->factory->lastPdo();

        $pool->release($connection, broken: false);

        self::assertSame([], $pdo->log, 'Без транзакции и с rollback_only на возврате нет ни одного запроса');
        self::assertSame(1, $pool->stats()->idle);
    }

    public function testABrokenConnectionIsDestroyedInsteadOfReturnedToIdle(): void
    {
        $pool = $this->pool(['size' => 2]);
        $connection = $pool->acquire();

        $pool->release($connection, broken: true);

        self::assertSame(0, $pool->stats()->idle);
        self::assertSame(1, $pool->stats()->closedTotal);
        self::assertTrue($connection->isClosed());
        self::assertSame(2, $this->slots->available(), 'Слот уничтоженного соединения вернулся в семафор');
        self::assertSame(CloseReason::Broken, $this->dispatcher->of(ConnectionClosed::class)[0]->reason);
        $this->assertInvariant($pool);
    }

    public function testAFailingRollbackDestroysTheConnection(): void
    {
        $pool = $this->pool();
        $connection = $pool->acquire();
        $pdo = $this->factory->lastPdo();
        $pdo->inTransaction = true;
        $pdo->failOn['rollBack'] = new PDOException('server closed the connection unexpectedly');

        $pool->release($connection, broken: false);

        self::assertSame(0, $pool->stats()->idle, 'Соединение с неудавшимся откатом нельзя отдавать другим');
        self::assertSame(CloseReason::RollbackFailed, $this->dispatcher->of(ConnectionClosed::class)[0]->reason);
        $this->assertInvariant($pool);
    }

    public function testAFailingDiscardDestroysTheConnection(): void
    {
        $pool = $this->pool();
        $connection = $pool->acquire();
        $this->factory->lastPdo()->failOn['exec'] = new PDOException('boom');

        $pool->release($connection, broken: false);

        self::assertSame(0, $pool->stats()->idle);
        self::assertSame(CloseReason::ResetFailed, $this->dispatcher->of(ConnectionClosed::class)[0]->reason);
        $this->assertInvariant($pool);
    }

    public function testAConnectionPastMaxUsesIsDestroyedOnRelease(): void
    {
        $pool = $this->pool(['max_uses' => 2]);

        $first = $pool->acquire();
        $pool->release($first, broken: false);
        $again = $pool->acquire();
        self::assertSame($first, $again, 'Первый use не исчерпывает лимит');
        $pool->release($again, broken: false);

        self::assertSame(0, $pool->stats()->idle);
        self::assertSame(CloseReason::MaxUses, $this->dispatcher->of(ConnectionClosed::class)[0]->reason);
    }

    public function testAConnectionPastMaxLifetimeIsDestroyedOnAcquireAndReplaced(): void
    {
        $pool = $this->pool(['max_lifetime' => 100]);
        $first = $pool->acquire();
        $pool->release($first, broken: false);

        $this->clock->advance(101);
        $second = $pool->acquire();

        self::assertNotSame($first, $second);
        self::assertTrue($first->isClosed());
        self::assertSame(2, $pool->stats()->createdTotal);
        self::assertSame(CloseReason::MaxLifetime, $this->dispatcher->of(ConnectionClosed::class)[0]->reason);
        $this->assertInvariant($pool);
    }

    public function testValidationRunsOnlyForConnectionsIdleLongerThanThreshold(): void
    {
        $pool = $this->pool(['validate_idle_after' => 5]);
        $connection = $pool->acquire();
        $pdo = $this->factory->lastPdo();
        $pool->release($connection, broken: false);
        $pdo->log = [];

        $this->clock->advance(1);
        $pool->release($pool->acquire(), broken: false);
        self::assertNotContains('query:SELECT 1', $pdo->log, 'Свежее соединение не проверяется');

        $pdo->log = [];
        $this->clock->advance(6);
        $pool->acquire();
        self::assertContains('query:SELECT 1', $pdo->log, 'Долго простоявшее соединение проверяется');
    }

    public function testValidateIdleAfterZeroMeansAlwaysAndNullMeansNever(): void
    {
        $always = $this->pool(['validate_idle_after' => 0]);
        $always->release($always->acquire(), broken: false);
        $pdo = $this->factory->lastPdo();
        $pdo->log = [];
        $always->acquire();
        self::assertContains('query:SELECT 1', $pdo->log);

        $this->setUp();
        $never = $this->pool(['validate_idle_after' => null]);
        $never->release($never->acquire(), broken: false);
        $pdo = $this->factory->lastPdo();
        $pdo->log = [];
        $this->clock->advance(3600);
        $never->acquire();
        self::assertNotContains('query:SELECT 1', $pdo->log);
    }

    public function testAValidationFailureDestroysTheIdleConnectionAndOpensAFreshOne(): void
    {
        $pool = $this->pool(['validate_idle_after' => 0]);
        $first = $pool->acquire();
        $pool->release($first, broken: false);
        $this->factory->lastPdo()->failOn['query'] = new PDOException('server closed the connection unexpectedly');

        $second = $pool->acquire();

        self::assertNotSame($first, $second);
        self::assertTrue($first->isClosed());
        self::assertSame(1, $pool->stats()->validationFailuresTotal);
        self::assertSame(CloseReason::ValidationFailed, $this->dispatcher->of(ConnectionClosed::class)[0]->reason);
        $this->assertInvariant($pool);
    }

    public function testTheIdleStackIsLifo(): void
    {
        $pool = $this->pool(['size' => 2]);
        $a = $pool->acquire();
        $b = $pool->acquire();
        $pool->release($a, broken: false);
        $pool->release($b, broken: false);

        self::assertSame($b, $pool->acquire(), 'Последнее возвращённое соединение выдаётся первым — оно самое тёплое');
    }

    public function testMaintainClosesIdleConnectionsBeyondMinIdleAndNeverBelowIt(): void
    {
        $pool = $this->pool(['size' => 5, 'min_idle' => 1, 'idle_timeout' => 10]);
        $connections = [$pool->acquire(), $pool->acquire(), $pool->acquire()];

        foreach ($connections as $connection) {
            $pool->release($connection, broken: false);
        }

        $this->clock->advance(11);
        $pool->maintain();

        self::assertSame(1, $pool->stats()->idle);
        self::assertSame(2, $pool->stats()->closedTotal);
        self::assertSame(CloseReason::IdleTimeout, $this->dispatcher->of(ConnectionClosed::class)[0]->reason);
        $this->assertInvariant($pool);
    }

    public function testMaintainTopsUpToMinIdleWithoutExceedingSize(): void
    {
        $pool = $this->pool(['size' => 2, 'min_idle' => 2]);
        $held = $pool->acquire();

        $pool->maintain();

        self::assertSame(1, $pool->stats()->idle, 'Один занят, один прогрет — итого size');
        self::assertSame(2, $pool->stats()->createdTotal);
        $pool->release($held, broken: false);
        $this->assertInvariant($pool);
    }

    public function testMaintainRemovesExpiredConnectionsFromTheStackBeforeClosingThem(): void
    {
        $pool = $this->pool(['size' => 3, 'max_lifetime' => 50]);
        $old = $pool->acquire();
        $pool->release($old, broken: false);
        $this->clock->advance(60);
        $fresh = $pool->acquire();
        $pool->release($fresh, broken: false);

        $pool->maintain();

        self::assertTrue($old->isClosed());
        self::assertFalse($fresh->isClosed());
        self::assertSame($fresh, $pool->acquire());
        $this->assertInvariant($pool);
    }

    public function testTheAccountingInvariantHoldsAcrossRandomizedOperations(): void
    {
        mt_srand(20260923);
        $pool = $this->pool(['size' => 4, 'min_idle' => 1, 'max_uses' => 5, 'idle_timeout' => 30, 'max_lifetime' => 200]);
        $held = [];

        for ($step = 0; $step < 400; $step++) {
            switch (mt_rand(0, 5)) {
                case 0:
                case 1:
                    try {
                        $held[] = $pool->acquire();
                    } catch (AcquireTimeoutException) {
                    }
                    break;
                case 2:
                case 3:
                    if ($held !== []) {
                        $index = array_rand($held);
                        $connection = $held[$index];
                        unset($held[$index]);
                        $this->factory->pdos[$connection->id - 1]->inTransaction = mt_rand(0, 3) === 0;
                        $pool->release($connection, broken: mt_rand(0, 4) === 0);
                    }
                    break;
                case 4:
                    $this->clock->advance(mt_rand(0, 40));
                    break;
                case 5:
                    $pool->maintain();
                    break;
            }

            $this->assertInvariant($pool, "шаг {$step}");
        }
    }

    public function testCloseDrainsIdleDestroysInUseOnReleaseAndRejectsNewAcquires(): void
    {
        $pool = $this->pool(['size' => 3, 'maintenance_interval' => 10]);
        $held = $pool->acquire();
        $pool->release($pool->acquire(), broken: false);
        self::assertCount(1, $this->api->timers);

        $pool->close(drainTimeout: 0.0);

        self::assertSame(0, $pool->stats()->idle, 'Простаивающие закрыты сразу');
        self::assertCount(0, $this->api->timers, 'Таймер обслуживания снят — иначе воркер ждёт max_wait_time');
        self::assertCount(1, $this->dispatcher->of(PoolClosed::class));

        $pool->release($held, broken: false);
        self::assertTrue($held->isClosed(), 'Занятое на момент close соединение уничтожается при возврате');

        $this->expectException(PoolClosedException::class);
        $pool->acquire();
    }

    public function testACloseDuringAConnectCountsItAsHeldAndTheConnectionIsNotHandedOut(): void
    {
        $pool = $this->pool(['size' => 2]);
        $this->factory->onOpen = function () use ($pool): void {
            $this->factory->onOpen = null;
            $this->closeFromAnotherCoroutine($pool);
        };

        try {
            $pool->acquire();
            self::fail('Закрытый пул не выдаёт соединений');
        } catch (PoolClosedException) {
        }

        $warning = array_values(array_filter(
            $this->logger->records,
            static fn(array $r): bool => $r['level'] === 'warning',
        ))[0] ?? self::fail('close() не заметил идущий коннект');
        self::assertSame(1, $warning['context']['connecting'] ?? null);
        self::assertSame(0, $warning['context']['held_by_closer'] ?? null);
        $this->assertClosedOnTheSpot($pool);
    }

    public function testACloseDuringValidationDestroysTheConnectionInsteadOfHandingItOut(): void
    {
        $pool = $this->pool(['validate_idle_after' => 0]);
        $pool->release($pool->acquire(), broken: false);
        $this->factory->lastPdo()->onCall = function (string $method) use ($pool): void {
            if ($method === 'query') {
                $this->closeFromAnotherCoroutine($pool);
            }
        };

        try {
            $pool->acquire();
            self::fail('Закрытый пул не выдаёт соединений');
        } catch (PoolClosedException) {
        }

        $this->assertClosedOnTheSpot($pool);
        self::assertSame(
            1,
            $this->logger->records[0]['context']['in_use'] ?? null,
            'Проверяемое соединение — на руках: close() его ждёт',
        );
    }

    public function testAValidationThatFailsAfterCloseBeganDoesNotOpenAReplacement(): void
    {
        $pool = $this->pool(['validate_idle_after' => 0]);
        $pool->release($pool->acquire(), broken: false);
        $pdo = $this->factory->lastPdo();
        $pdo->failOn['query'] = new PDOException('server closed the connection unexpectedly');
        $pdo->onCall = function (string $method) use ($pool): void {
            if ($method === 'query') {
                $this->closeFromAnotherCoroutine($pool);
            }
        };

        try {
            $pool->acquire();
            self::fail('Закрытый пул не выдаёт соединений');
        } catch (PoolClosedException) {
        }

        self::assertSame(1, $pool->stats()->createdTotal, 'После начала close() новое соединение не открывается');
    }

    /** Замени пул соединение молча, отменённый приложением запрос всё равно выполнился бы. */
    public function testACancelledValidationEndsTheAcquire(): void
    {
        $pool = $this->pool(['size' => 1, 'validate_idle_after' => 0]);
        $first = $pool->acquire();
        $pool->release($first, broken: false);
        $cancelled = new PDOException('SQLSTATE[08006] [7] Operation canceled');
        $cancelled->errorInfo = ['08006', 7, 'Operation canceled'];
        $this->factory->lastPdo()->failOn['query'] = $cancelled;

        try {
            $pool->acquire();
            self::fail('Отмена должна дойти до вызывающего');
        } catch (PdoDriverException $e) {
            self::assertStringContainsString('Operation canceled', $e->getMessage());
        }

        self::assertTrue($first->isClosed(), 'Соединение с прерванным запросом непригодно');
        self::assertSame(1, $pool->stats()->createdTotal);
        self::assertSame(1, $pool->stats()->validationFailuresTotal);
        $this->assertInvariant($pool);
        self::assertNotSame($first, $pool->acquire(), 'Слот вернулся: size 1 снова выдаёт соединение');
    }

    public function testAnUnexpectedErrorDuringValidationReturnsTheSlotAndClosesTheConnection(): void
    {
        $pool = $this->pool(['size' => 1, 'validate_idle_after' => 0]);
        $first = $pool->acquire();
        $pool->release($first, broken: false);
        $this->factory->lastPdo()->onCall = static function (string $method): void {
            if ($method === 'query') {
                throw new RuntimeException('не PDOException');
            }
        };

        try {
            $pool->acquire();
            self::fail('Исключение проверки должно дойти до вызывающего');
        } catch (RuntimeException) {
        }

        self::assertTrue($first->isClosed());
        self::assertSame(1, $pool->stats()->validationFailuresTotal);
        $this->assertInvariant($pool);
        self::assertNotSame($first, $pool->acquire(), 'Слот вернулся: size 1 снова выдаёт соединение');
    }

    public function testAConnectionOpenedListenerSeesTheConnectionStillCounted(): void
    {
        $pool = $this->pool();
        $during = null;
        $this->dispatcher->onDispatch = function (object $event) use ($pool, &$during): void {
            if ($event instanceof ConnectionOpened) {
                $during = $pool->stats();
                $this->assertInvariant($pool, 'в слушателе ConnectionOpened');
            }
        };

        $pool->acquire();

        self::assertSame(1, $during?->connecting);
    }

    public function testASecondConcurrentCloseWaitsForTheFirstAndPoolClosedIsEmittedOnce(): void
    {
        $pool = $this->pool();
        $held = $pool->acquire();
        $secondSlept = null;
        /** @var ?bool $released */
        $released = null;
        $this->api->onSleep = function (float $seconds) use ($pool, $held, &$secondSlept, &$released): void {
            $this->clock->advance($seconds);

            if ($this->api->cid() === 2) {
                if ($released === null) {
                    $released = true;
                    $pool->release($held, broken: false);
                }

                return;
            }

            if ($secondSlept !== null) {
                return;
            }

            $secondSlept = 0;
            $before = count($this->api->sleeps);
            $this->api->switchTo(2);
            $pool->close(drainTimeout: 0.2);
            $this->api->switchTo(1);
            $secondSlept = count($this->api->sleeps) - $before;
        };

        $pool->close(drainTimeout: 5.0);

        self::assertGreaterThan(0, $secondSlept, 'Второй close() не должен возвращаться, пока пул не закрыт');
        self::assertCount(1, $this->dispatcher->of(PoolClosed::class));
        self::assertSame([], $this->logger->messages('warning'), 'Занятое вернули, пока второй close() ждал');
    }

    /** Слушатель ConnectionClosed закрывает пулы заново: первый close() ниже по стеку той же корутины. */
    public function testACloseReenteredFromTheClosingCoroutineReturnsAtOnce(): void
    {
        $pool = $this->pool();
        $pool->release($pool->acquire(), broken: false);
        $nested = null;
        $this->api->onSleep = function (float $seconds): void {
            $this->clock->advance($seconds);
        };
        $this->dispatcher->onDispatch = function (object $event) use ($pool, &$nested): void {
            if ($event instanceof ConnectionClosed && $nested === null) {
                $before = count($this->api->sleeps);
                $pool->close(drainTimeout: 5.0);
                $nested = count($this->api->sleeps) - $before;
            }
        };

        $pool->close(drainTimeout: 5.0);

        self::assertSame(0, $nested, 'Вложенный close() ждал сам себя');
        self::assertTrue($pool->isClosed());
        self::assertCount(1, $this->dispatcher->of(PoolClosed::class));
    }

    public function testAConnectWhoseDeadlineCouldNotBeArmedIsReportedOnce(): void
    {
        $pool = $this->pool(['size' => 2]);
        $this->api->tickReturnsNull = true;

        $pool->acquire();
        $pool->acquire();

        self::assertCount(1, $this->logger->messages('warning'));
        self::assertStringContainsString('connect_timeout не взведён', $this->logger->messages('warning')[0]);
    }

    public function testAConnectWithoutADeadlineArmsNoTimer(): void
    {
        $pool = $this->pool(['connect_timeout' => INF]);
        $this->api->tickFails = new RuntimeException('Таймер срока поставлен при connect_timeout: .inf');

        $pool->acquire();

        self::assertSame([], $this->logger->messages('warning'), 'Предупреждение о невзведённом сроке — ложное');
    }

    /** @return iterable<string, array{class-string, Closure(Pool, FakeConnectionFactory, FakeClock): void}> */
    public static function listenersInsideThePool(): iterable
    {
        yield 'ConnectionClosed просроченного в acquire()' => [
            ConnectionClosed::class,
            static function (Pool $pool, FakeConnectionFactory $factory, FakeClock $clock): void {
                $pool->release($pool->acquire(), broken: false);
                $clock->advance(11.0);
                $pool->acquire();
            },
        ];
        yield 'ConnectionOpened в acquire()' => [
            ConnectionOpened::class,
            static function (Pool $pool): void {
                $pool->acquire();
            },
        ];
        yield 'LeaseAcquired в acquire()' => [
            LeaseAcquired::class,
            static function (Pool $pool): void {
                $pool->release($pool->acquire(), broken: false);
            },
        ];
        yield 'RolledBackOnRelease в release()' => [
            RolledBackOnRelease::class,
            static function (Pool $pool, FakeConnectionFactory $factory): void {
                $connection = $pool->acquire();
                $factory->lastPdo()->inTransaction = true;
                $pool->release($connection, broken: false);
            },
        ];
    }

    /**
     * Токен, который корутина держит, пока сама в коде пула, вернётся только после close(): ждать его — значит
     * простоять весь drain_timeout и закрыть пул с ложным warning.
     *
     * @param class-string $event
     * @param Closure(Pool, FakeConnectionFactory, FakeClock): void $scenario
     */
    #[DataProvider('listenersInsideThePool')]
    public function testACloseFromAListenerInsideThePoolDoesNotWaitForItsOwnCoroutine(
        string $event,
        Closure $scenario,
    ): void {
        $pool = $this->pool(['max_lifetime' => 10]);
        $this->api->onSleep = function (float $seconds): void {
            $this->clock->advance($seconds);
        };
        $closed = false;
        $this->dispatcher->onDispatch = static function (object $dispatched) use ($pool, $event, &$closed): void {
            if ($dispatched instanceof $event && !$closed) {
                $closed = true;
                $pool->close(drainTimeout: 5.0);
            }
        };

        try {
            $scenario($pool, $this->factory, $this->clock);
        } catch (PoolClosedException) {
        }

        self::assertTrue($closed, 'Событие не случилось');
        self::assertSame([], $this->api->sleeps, 'close() ждал собственную корутину');
        self::assertNotContains('swoole_pool: пул закрыт, пока соединения ещё на руках', $this->logger->messages('warning'));
        self::assertTrue($pool->isClosed());
        self::assertSame(0, $pool->stats()->inUse + $pool->stats()->connecting + $pool->stats()->idle);
    }

    /**
     * Корутина 2 закрывает пул и ждёт токен корутины 1, а та, ещё в ROLLBACK возврата, зовёт close() из слушателя:
     * ожидание было бы взаимным, и обе простояли бы весь drain_timeout.
     */
    public function testACloseFromACoroutineTheClosingOneWaitsForReturnsAtOnce(): void
    {
        $pool = $this->pool();
        $connection = $pool->acquire();
        $pdo = $this->factory->lastPdo();
        $pdo->inTransaction = true;
        $nestedSlept = null;
        $pdo->onCall = function (string $method) use ($pool, &$nestedSlept): void {
            if ($method !== 'rollBack') {
                return;
            }

            $this->api->onSleep = function (float $seconds) use ($pool, &$nestedSlept): void {
                $this->clock->advance($seconds);

                if ($nestedSlept !== null) {
                    return;
                }

                $nestedSlept = 0;
                $this->api->switchTo(1);
                $before = count($this->api->sleeps);
                $pool->close(drainTimeout: 5.0);
                $nestedSlept = count($this->api->sleeps) - $before;
                $this->api->switchTo(2);
            };
            $this->api->switchTo(2);
            $pool->close(drainTimeout: 1.0);
            $this->api->switchTo(1);
        };

        $pool->release($connection, broken: false);

        self::assertSame(0, $nestedSlept, 'Корутина 1 ждала закрытия, которое само ждёт её токен');
        self::assertTrue($connection->isClosed());
        self::assertCount(1, $this->dispatcher->of(PoolClosed::class));
    }

    /** Вне корутины первый закрывающий не продолжится, пока мы ждём: закрытие доводит второй вызов. */
    public function testASecondCloseOutsideACoroutineFinishesTheClose(): void
    {
        $pool = $this->pool();
        $held = $pool->acquire();
        $closedByTheSecond = null;
        $this->api->onSleep = function (float $seconds) use ($pool, &$closedByTheSecond): void {
            $this->clock->advance($seconds);

            if ($closedByTheSecond !== null) {
                return;
            }

            $this->api->leaveCoroutines();
            $pool->close(drainTimeout: 5.0);
            $closedByTheSecond = $pool->isClosed();
            $this->api->switchTo(1);
        };

        $pool->close(drainTimeout: 5.0);

        self::assertTrue($closedByTheSecond);
        self::assertCount(1, $this->api->sleeps, 'Первый закрывающий, продолжив, видит закрытый пул и не ждёт дальше');
        self::assertCount(1, $this->dispatcher->of(PoolClosed::class));
        $pool->release($held, broken: false);
        self::assertTrue($held->isClosed());
    }

    /** Первый закрывающий может застрять: второй close() доводит закрытие на своём сроке, а не уходит ни с чем. */
    public function testASecondCloseFinishesTheCloseAtItsOwnDeadline(): void
    {
        $pool = $this->pool();
        $this->api->switchTo(3);
        $pool->acquire();
        $this->api->switchTo(1);
        $closedWhenTheSecondReturned = null;
        $this->api->onSleep = function (float $seconds) use ($pool, &$closedWhenTheSecondReturned): void {
            $this->clock->advance($seconds);

            if ($closedWhenTheSecondReturned !== null || $this->api->cid() === 2) {
                return;
            }

            $this->api->switchTo(2);
            $pool->close(drainTimeout: 0.5);
            $closedWhenTheSecondReturned = $pool->isClosed();
            $this->api->switchTo(1);
        };

        $pool->close(drainTimeout: 30.0);

        self::assertTrue($closedWhenTheSecondReturned);
        self::assertLessThan(1.0, array_sum($this->api->sleeps), 'Первый, продолжив, видит закрытый пул и не ждёт свои 30 с');
    }

    /** @return iterable<string, array{Closure(FakeCoroutineApi): void}> */
    public static function secondClosers(): iterable
    {
        yield 'вне корутины' => [static fn(FakeCoroutineApi $api) => $api->leaveCoroutines()];
        yield 'из другой корутины, на своём сроке' => [static fn(FakeCoroutineApi $api) => $api->switchTo(3)];
    }

    public function testASecondCloseWhoseWaitIsInterruptedStillClosesThePool(): void
    {
        $pool = $this->pool();
        $this->api->switchTo(3);
        $pool->acquire();
        $this->api->switchTo(1);
        $closedAfterTheInterruptedSecond = null;
        $this->api->onSleep = function (float $seconds) use ($pool, &$closedAfterTheInterruptedSecond): void {
            $this->clock->advance($seconds);

            if ($this->api->cid() === 2) {
                throw new RuntimeException('отмена второй корутины');
            }

            if ($closedAfterTheInterruptedSecond !== null) {
                return;
            }

            $this->api->switchTo(2);

            try {
                $pool->close(drainTimeout: 5.0);
            } catch (RuntimeException) {
            }

            $closedAfterTheInterruptedSecond = $pool->isClosed();
            $this->api->switchTo(1);
        };

        $pool->close(drainTimeout: 30.0);

        self::assertTrue($closedAfterTheInterruptedSecond, 'Пул остался бы закрывающимся навсегда');
    }

    /** Второй close() доводит закрытие за первого: токены, что тот держит внутри пула, — его. */
    #[DataProvider('secondClosers')]
    public function testACloseFinishedByASecondCloserCountsTheFirstClosersTokensAsItsOwn(Closure $enterSecond): void
    {
        $pool = $this->pool(['size' => 2]);
        $this->api->switchTo(2);
        $pool->acquire();
        $this->api->switchTo(1);
        $this->dispatcher->onDispatch = static function (object $event) use ($pool): void {
            if ($event instanceof ConnectionOpened) {
                $pool->close(drainTimeout: 5.0);
            }
        };
        $finished = false;
        $this->api->onSleep = function (float $seconds) use ($pool, $enterSecond, &$finished): void {
            $this->clock->advance($seconds);

            if ($finished) {
                return;
            }

            $finished = true;
            $enterSecond($this->api);
            $pool->close(drainTimeout: 5.0);
            $this->api->switchTo(1);
        };

        try {
            $pool->acquire();
        } catch (PoolClosedException) {
        }

        $warning = array_values(array_filter(
            $this->logger->records,
            static fn(array $r): bool => $r['message'] === 'swoole_pool: пул закрыт, пока соединения ещё на руках',
        ))[0] ?? self::fail('Чужой lease на руках — предупреждение обязательно');
        self::assertSame(1, $warning['context']['held_by_closer'] ?? null);
    }

    /** В предупреждении видно, какие из учтённых токенов — самого закрывающего: их он и не ждал. */
    public function testTheCloseWarningTellsTheClosersOwnTokensApart(): void
    {
        $pool = $this->pool(['size' => 2]);
        $this->api->switchTo(2);
        $pool->acquire();
        $this->api->switchTo(1);
        $this->dispatcher->onDispatch = static function (object $event) use ($pool): void {
            if ($event instanceof ConnectionOpened) {
                $pool->close(drainTimeout: 0.0);
            }
        };

        try {
            $pool->acquire();
        } catch (PoolClosedException) {
        }

        $warning = array_values(array_filter(
            $this->logger->records,
            static fn(array $r): bool => $r['message'] === 'swoole_pool: пул закрыт, пока соединения ещё на руках',
        ))[0] ?? self::fail('Чужой lease на руках — предупреждение обязательно');
        self::assertSame(
            ['in_use' => 1, 'connecting' => 1, 'held_by_closer' => 1],
            [
                'in_use' => $warning['context']['in_use'] ?? null,
                'connecting' => $warning['context']['connecting'] ?? null,
                'held_by_closer' => $warning['context']['held_by_closer'] ?? null,
            ],
        );
    }

    public function testALeaseAcquiredListenerThatClosesThePoolGetsNoConnection(): void
    {
        $pool = $this->pool();
        $this->dispatcher->onDispatch = static function (object $event) use ($pool): void {
            if ($event instanceof LeaseAcquired) {
                $pool->close(drainTimeout: 5.0);
            }
        };

        try {
            $pool->acquire();
            self::fail('Закрытый пул соединение не выдаёт');
        } catch (PoolClosedException) {
        }

        self::assertTrue($this->factory->opened[0]->isClosed());
        self::assertSame(0, $pool->stats()->inUse);
        self::assertSame(0, $pool->stats()->acquiredTotal, 'Соединение никому не досталось');
        self::assertSame(0, $this->dispatcher->of(ConnectionClosed::class)[0]->uses);
    }

    /** Coroutine::cancel($cid, true) бросает из sleep ожидания: закрытие всё равно доводится до конца. */
    public function testACloseWhoseWaitIsInterruptedStillClosesThePool(): void
    {
        $pool = $this->pool();
        $held = $pool->acquire();
        $this->api->onSleep = static function (): void {
            throw new RuntimeException('отмена корутины');
        };

        try {
            $pool->close(drainTimeout: 5.0);
            self::fail('Исключение отмены доходит до вызывающего');
        } catch (RuntimeException) {
        }

        $this->api->onSleep = null;
        self::assertTrue($pool->isClosed());
        self::assertCount(1, $this->dispatcher->of(PoolClosed::class));
        self::assertSame(['swoole_pool: пул закрыт, пока соединения ещё на руках'], $this->logger->messages('warning'));

        $slept = count($this->api->sleeps);
        $pool->close(drainTimeout: 5.0);
        self::assertCount($slept, $this->api->sleeps, 'Закрытый пул второй close() не ждёт');
        $pool->release($held, broken: false);
        self::assertTrue($held->isClosed());
    }

    /** @return iterable<string, array{string, CloseReason}> */
    public static function shutdownsDuringReset(): iterable
    {
        yield 'close()' => ['close', CloseReason::PoolClosed];
        yield 'drain()' => ['drain', CloseReason::Drained];
    }

    /** DISCARD ALL уступает управление: соединение остаётся на руках, и в idle остановленного пула не попадает. */
    #[DataProvider('shutdownsDuringReset')]
    public function testAShutdownDuringTheResetOnReleaseClosesTheConnectionInsteadOfParkingIt(
        string $shutdown,
        CloseReason $reason,
    ): void {
        $pool = $this->pool(['maintenance_interval' => 0]);
        $connection = $pool->acquire();
        $inUseDuringReset = null;
        $this->factory->lastPdo()->onCall = function (string $method) use ($pool, $shutdown, &$inUseDuringReset): void {
            if ($method === 'exec') {
                $inUseDuringReset = $pool->stats()->inUse;
                $shutdown === 'close' ? $pool->close(drainTimeout: 0.0) : $pool->drain();
            }
        };

        $pool->release($connection, broken: false);

        self::assertSame(1, $inUseDuringReset);
        self::assertTrue($connection->isClosed());
        self::assertSame(0, $pool->stats()->idle);
        self::assertSame($reason, $this->dispatcher->of(ConnectionClosed::class)[0]->reason);
    }

    /** release() идёт в defer: исключение оттуда уронило бы воркер, а сломанный учёт — пул. */
    public function testALoggerThatThrowsOnAFailedResetNeitherEscapesReleaseNorBreaksTheAccounting(): void
    {
        $logger = new class extends AbstractLogger {
            #[Override]
            public function log($level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('лог недоступен');
            }
        };
        $this->slots = new CountingSlots(1);
        $pool = new Pool(
            new PoolKey('hash', 'app@db:5432/app'),
            PoolConfig::fromArray(['size' => 1]),
            $this->factory,
            $this->slots,
            $this->api,
            $this->clock,
            new EventEmitter($this->dispatcher, $logger),
        );
        $connection = $pool->acquire();
        $this->factory->lastPdo()->failOn['exec'] = new PDOException('DISCARD ALL failed');
        $errorLog = ini_set('error_log', '/dev/null');

        try {
            $pool->release($connection, broken: false);
        } finally {
            ini_set('error_log', (string)$errorLog);
        }

        self::assertTrue($connection->isClosed());
        self::assertSame(CloseReason::ResetFailed, $this->dispatcher->of(ConnectionClosed::class)[0]->reason);
        self::assertSame(0, $pool->stats()->inUse);
        $this->assertInvariant($pool);
    }

    /** Слушатель ConnectionClosed уступил управление посреди обслуживания, и другая корутина взяла соединение. */
    public function testAnAcquireWhileMaintenanceClosesIdleConnectionsNeverGetsOneBeingClosed(): void
    {
        $pool = $this->pool(['size' => 3, 'idle_timeout' => 10, 'maintenance_interval' => 10]);
        $taken = [$pool->acquire(), $pool->acquire(), $pool->acquire()];

        foreach ($taken as $connection) {
            $pool->release($connection, broken: false);
        }

        $this->clock->advance(11.0);
        $acquired = null;
        $openWhileAnnouncing = null;
        $this->dispatcher->onDispatch = function (object $event) use ($pool, $taken, &$acquired, &$openWhileAnnouncing): void {
            if ($event instanceof ConnectionClosed && $acquired === null) {
                $openWhileAnnouncing = count(array_filter($taken, static fn($c): bool => !$c->isClosed()));
                $acquired = $pool->acquire();
            }
        };

        $pool->maintain();

        self::assertSame(0, $openWhileAnnouncing, 'Закрываемые сокеты вне учёта, пока слушатель уступает управление');

        self::assertNotNull($acquired);
        self::assertFalse($acquired->isClosed(), 'Выдано соединение, которое обслуживание закрывает');
        self::assertNotContains($acquired, $taken);
        self::assertSame(0, $pool->stats()->idle);
        $this->assertInvariant($pool);
    }

    public function testAnExpiredIdleConnectionBeingClosedInAcquireKeepsItsTokenCounted(): void
    {
        $pool = $this->pool(['max_lifetime' => 10]);
        $pool->release($pool->acquire(), broken: false);
        $this->clock->advance(11.0);
        $during = null;
        $this->dispatcher->onDispatch = function (object $event) use ($pool, &$during): void {
            if ($event instanceof ConnectionClosed) {
                $during = $pool->stats();
                $this->assertInvariant($pool, 'в слушателе ConnectionClosed');
            }
        };

        $pool->acquire();

        self::assertSame(1, $during?->inUse, 'Пока закрывается просроченное, токен за acquire() — close() его ждёт');
    }

    public function testStartingAStartedPoolNeitherAnnouncesItAgainNorAddsATimer(): void
    {
        $pool = $this->pool(['maintenance_interval' => 10]);

        $pool->start();

        self::assertCount(1, $this->dispatcher->of(PoolCreated::class));
        self::assertCount(1, $this->api->timers);
    }

    public function testAConnectionUnderValidationIsCountedAsInUse(): void
    {
        $pool = $this->pool(['validate_idle_after' => 0]);
        $pool->release($pool->acquire(), broken: false);
        $during = null;
        $this->factory->lastPdo()->onCall = function (string $method) use ($pool, &$during): void {
            if ($method === 'query') {
                $during = $pool->stats();
                $this->assertInvariant($pool, 'во время SELECT 1');
            }
        };

        $pool->acquire();

        self::assertSame(1, $during?->inUse);
        self::assertSame(1, $during?->open());
        self::assertSame(1, $pool->stats()->inUse, 'После проверки соединение выдано один раз');
    }

    public function testCloseOutsideACoroutineDoesNotWaitForConnectionsNobodyCanReturn(): void
    {
        $pool = $this->pool();
        $pool->acquire();
        $this->api->leaveCoroutines();
        $this->api->onSleep = function (float $seconds): void {
            $this->clock->advance($seconds);
        };

        $pool->close(drainTimeout: 5.0);

        self::assertSame([], $this->api->sleeps, 'Пока процесс спит, корутины стоят — ждать бессмысленно');
        self::assertTrue($pool->isClosed());
        self::assertSame(1, $this->logger->records[0]['context']['in_use'] ?? null);
    }

    public function testAWarmUpConnectThatOutlivesADrainIsNotParkedInIdle(): void
    {
        $pool = $this->pool(['min_idle' => 1]);
        $this->factory->onOpen = function () use ($pool): void {
            $this->factory->onOpen = null;
            $pool->drain();
        };

        $pool->warmUp();

        self::assertSame(0, $pool->stats()->idle);
        self::assertSame(1, $pool->stats()->closedTotal);
        self::assertSame(CloseReason::Drained, $this->dispatcher->of(ConnectionClosed::class)[0]->reason);
        $this->assertInvariant($pool);
    }

    public function testCloseIsIdempotent(): void
    {
        $pool = $this->pool();
        $pool->close(0.0);
        $pool->close(0.0);

        self::assertCount(1, $this->dispatcher->of(PoolClosed::class));
    }

    public function testAcquireTimeoutEmitsAnEventWithTheCurrentStats(): void
    {
        $pool = $this->pool(['size' => 1]);
        $pool->acquire();

        try {
            $pool->acquire();
            self::fail('Ожидался таймаут');
        } catch (AcquireTimeoutException $e) {
            self::assertSame('08001', $e->getSQLState());
        }

        $event = $this->dispatcher->of(AcquireTimedOut::class)[0];
        self::assertSame(1, $event->stats->inUse);
        self::assertSame(1, $pool->stats()->acquireTimeoutsTotal);
        self::assertSame(0, $this->slots->available());
    }

    public function testTheMaintenanceTimerUsesTheConfiguredInterval(): void
    {
        $this->pool(['maintenance_interval' => 7]);

        self::assertSame(7.0, $this->api->timers[1][0]);
    }

    public function testNoTimerIsRegisteredByDefault(): void
    {
        $this->pool();

        self::assertCount(0, $this->api->timers, 'Живой таймер не даёт завершиться команде, демону и воркеру');
    }

    public function testReleaseLazilyClosesIdleConnectionsThatOutlivedIdleTimeoutAboveMinIdle(): void
    {
        $pool = $this->pool(['size' => 4, 'min_idle' => 1, 'idle_timeout' => 10]);
        $held = [$pool->acquire(), $pool->acquire(), $pool->acquire()];
        $pool->release($held[0], broken: false);
        $pool->release($held[1], broken: false);

        $this->clock->advance(11);
        $pool->release($held[2], broken: false);

        self::assertSame(1, $pool->stats()->idle, 'Два старых закрыты при возврате третьего, min_idle сохранён');
        self::assertTrue($held[0]->isClosed());
        self::assertTrue($held[1]->isClosed());
        self::assertFalse($held[2]->isClosed(), 'Только что возвращённое — самое тёплое, остаётся');
        $this->assertInvariant($pool);
    }

    public function testLazySweepClosesLifetimeExpiredConnectionsEvenBelowMinIdle(): void
    {
        $pool = $this->pool(['size' => 2, 'min_idle' => 2, 'max_lifetime' => 50]);
        $old = $pool->acquire();
        $pool->release($old, broken: false);
        $this->clock->advance(60);
        $fresh = $pool->acquire();
        $pool->release($fresh, broken: false);

        self::assertTrue($old->isClosed());
        self::assertSame(1, $pool->stats()->idle);
        $this->assertInvariant($pool);
    }

    public function testDrainClosesIdleStopsTheTimerAndKeepsServingInFlightRequests(): void
    {
        $pool = $this->pool(['size' => 3, 'maintenance_interval' => 10]);
        $held = $pool->acquire();
        $pool->release($pool->acquire(), broken: false);

        $pool->drain();

        self::assertSame(0, $pool->stats()->idle, 'Простаивающие закрыты');
        self::assertCount(0, $this->api->timers, 'Таймер снят — иначе воркер ждёт max_wait_time');
        self::assertTrue($pool->isDraining());

        $late = $pool->acquire();
        self::assertNotSame($held, $late, 'Запрос в полёте после drain всё ещё получает соединение');

        $pool->release($held, broken: false);
        self::assertTrue($held->isClosed(), 'Возвращённое при drain закрывается, а не копится');
        self::assertSame(CloseReason::Drained, $this->dispatcher->of(ConnectionClosed::class)[1]->reason);

        $pool->release($late, broken: false);
        $this->assertInvariant($pool);
        $pool->close(0.0);
        self::assertTrue($pool->isClosed());
    }

    public function testDrainIsIdempotentAndCloseAfterDrainRejectsAcquires(): void
    {
        $pool = $this->pool();
        $pool->drain();
        $pool->drain();
        $pool->close(0.0);

        $this->expectException(PoolClosedException::class);
        $pool->acquire();
    }

    public function testTheServerVersionIsCachedFromTheFirstConnection(): void
    {
        $pool = $this->pool();
        self::assertNull($pool->serverVersion());
        $pool->acquire();
        self::assertSame('17.2', $pool->serverVersion());
    }

    /** @param array<string, mixed> $config */
    private function pool(array $config = []): Pool
    {
        $poolConfig = PoolConfig::fromArray($config);
        $this->slots = new CountingSlots($poolConfig->size);

        return new Pool(
            new PoolKey('hash', 'app@db:5432/app'),
            $poolConfig,
            $this->factory,
            $this->slots,
            $this->api,
            $this->clock,
            new EventEmitter($this->dispatcher, $this->logger),
        );
    }

    /** Коннект висит до срока: таймер прерывает ожидание, pdo_pgsql отвечает ошибкой без текста. */
    private function hangUntilTheDeadline(): void
    {
        $this->factory->onOpen = function (): void {
            $this->clock->advance(array_values($this->api->timers)[0][0] ?? self::fail('Срок не взведён'));
            $this->api->interruptWith = self::interruptedWait();
            $this->api->runTimers();
        };
    }

    /** Так хук pdo_pgsql отдаёт прерванное cancel() ожидание. */
    private static function interruptedWait(): PdoDriverException
    {
        return PdoDriverException::new(self::interruptedWaitPdo());
    }

    private static function interruptedWaitPdo(): PDOException
    {
        $e = new PDOException('SQLSTATE[08006] [7] Operation canceled');
        $e->errorInfo = ['08006', 7, 'Operation canceled'];

        return $e;
    }

    /** Подключение и SELECT 1 уступают управление: close() приходит из другой корутины. */
    private function closeFromAnotherCoroutine(Pool $pool): void
    {
        $this->api->switchTo(2);

        try {
            $pool->close(drainTimeout: 0.0);
        } finally {
            $this->api->switchTo(1);
        }
    }

    private function assertClosedOnTheSpot(Pool $pool): void
    {
        $stats = $pool->stats();
        self::assertSame(0, $stats->inUse);
        self::assertSame(0, $stats->connecting);
        self::assertSame(1, $stats->closedTotal, 'Соединение закрыто сразу, а не оставлено до release()');
        self::assertSame(CloseReason::PoolClosed, $this->dispatcher->of(ConnectionClosed::class)[0]->reason);
    }

    private function assertInvariant(Pool $pool, string $context = ''): void
    {
        $stats = $pool->stats();
        self::assertSame(
            $stats->size,
            $stats->inUse + $stats->connecting + $this->slots->available(),
            'Нарушен инвариант токенов: inUse + connecting + свободные слоты != size ' . $context,
        );
        self::assertLessThanOrEqual(
            $stats->size,
            $stats->open(),
            'Открыто больше соединений, чем size ' . $context,
        );
    }
}
