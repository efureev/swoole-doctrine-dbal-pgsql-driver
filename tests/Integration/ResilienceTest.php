<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Integration;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use SwooleDoctrinePool\DBAL\CoroutineSafeConnection;
use SwooleDoctrinePool\Driver\Driver;
use SwooleDoctrinePool\Event\ConnectionClosed;
use SwooleDoctrinePool\Event\ConnectTimedOut;
use SwooleDoctrinePool\Exception\CancelledException;
use SwooleDoctrinePool\Exception\ConnectTimeoutException;
use SwooleDoctrinePool\Exception\PoolExhaustedException;
use SwooleDoctrinePool\Pool\ChannelSlots;
use SwooleDoctrinePool\Pool\CloseReason;
use SwooleDoctrinePool\Pool\PoolRegistry;
use SwooleDoctrinePool\Pool\SlotResult;
use SwooleDoctrinePool\Tests\Integration\Support\CoroutineTestCase;
use SwooleDoctrinePool\Tests\Integration\Support\ScriptedDnsApi;
use SwooleDoctrinePool\Tests\Unit\Fake\RecordingDispatcher;

use function fclose;
use function fread;
use function fwrite;
use function hrtime;
use function is_array;
use function is_int;
use function microtime;
use function pack;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use function strrchr;
use function substr;
use function unpack;

/**
 * Поведение под отказами: убитые бэкенды, исчерпание, закрытие пула, обслуживание.
 */
#[CoversNothing]
final class ResilienceTest extends CoroutineTestCase
{
    public function testAKilledBackendMidTransactionRaisesConnectionLostAndIsNeverReused(): void
    {
        $dispatcher = new RecordingDispatcher();

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $connection = self::connection($registry, ['size' => 2]);

            $connection->beginTransaction();
            $pid = self::backendPid($connection);
            self::db()->terminateBackend($pid);

            try {
                $connection->fetchOne('SELECT 1');
                self::fail('Запрос по убитому соединению должен упасть');
            } catch (ConnectionLost) {
            }

            self::assertFalse($connection->isTransactionActive(), 'Состояние транзакции ушло вместе с lease');
            self::assertNotSame($pid, self::backendPid($connection), 'Следующий запрос — на новом бэкенде');
            self::assertSame(1, self::pool($registry)->stats()->closedTotal);
        }, $dispatcher);

        $closed = $dispatcher->of(ConnectionClosed::class);
        self::assertSame(CloseReason::Broken, $closed[0]->reason);
    }

    public function testPoolExhaustionTimesOutWithoutBlockingTheReactor(): void
    {
        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $connection = self::connection($registry, ['size' => 1, 'acquire_timeout' => 0.3]);
            $ticks = 0;
            $group = new WaitGroup();

            $group->add();
            Coroutine::create(static function () use ($connection, $group): void {
                $connection->executeQuery('SELECT pg_sleep(0.6)');
                $connection->close();
                $group->done();
            });

            $group->add();
            Coroutine::create(static function () use ($group, &$ticks): void {
                for ($i = 0; $i < 10; $i++) {
                    Coroutine::sleep(0.05);
                    $ticks++;
                }

                $group->done();
            });

            Coroutine::sleep(0.05);
            $exhausted = null;
            $startedAt = hrtime(true);

            try {
                $connection->fetchOne('SELECT 1');
            } catch (PoolExhaustedException $e) {
                $exhausted = $e;
            }

            $waited = ((float)hrtime(true) - (float)$startedAt) / 1e9;
            $ticksWhileWaiting = $ticks;
            $group->wait();

            self::assertInstanceOf(PoolExhaustedException::class, $exhausted);
            self::assertGreaterThan(0.25, $waited);
            self::assertLessThan(0.55, $waited, 'Ожидание должно закончиться по acquire_timeout, а не по освобождению');
            self::assertGreaterThanOrEqual(
                5,
                $ticksWhileWaiting,
                'Пока одна корутина ждала слот, остальные обязаны работать',
            );
            self::assertSame(1, self::pool($registry)->stats()->acquireTimeoutsTotal);
        });
    }

    public function testAConnectToAServerThatNeverAnswersEndsAtConnectTimeoutAndFreesTheSlot(): void
    {
        // TCP-рукопожатие проходит в ядре без accept(), а стартовый пакет libpq остаётся без ответа —
        // так выглядит зависший Postgres/pgbouncer: под хуком такой коннект без connect_timeout вечен.
        $silent = stream_socket_server('tcp://127.0.0.1:0') ?: self::fail('Не удалось открыть порт');
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($silent, false), ':'), 1);
        $dispatcher = new RecordingDispatcher();

        try {
            $this->runInCoroutine(static function (PoolRegistry $registry) use ($port): void {
                $hanging = new CoroutineSafeConnection(
                    ['host' => '127.0.0.1', 'port' => $port]
                        + self::db()->params(['size' => 1, 'acquire_timeout' => 5.0, 'connect_timeout' => 0.3]),
                    new Driver(registry: $registry),
                );
                $ticks = 0;
                $group = new WaitGroup();

                $group->add();
                Coroutine::create(static function () use ($group, &$ticks): void {
                    for ($i = 0; $i < 5; $i++) {
                        Coroutine::sleep(0.04);
                        $ticks++;
                    }

                    $group->done();
                });

                $failure = null;
                $startedAt = hrtime(true);

                try {
                    $hanging->fetchOne('SELECT 1');
                } catch (ConnectionException $e) {
                    $failure = $e;
                }

                $waited = ((float)hrtime(true) - (float)$startedAt) / 1e9;
                $ticksWhileWaiting = $ticks;
                $group->wait();

                self::assertInstanceOf(ConnectionException::class, $failure);
                self::assertNotInstanceOf(ConnectionLost::class, $failure);
                self::assertInstanceOf(ConnectTimeoutException::class, $failure->getPrevious());
                self::assertGreaterThan(0.25, $waited);
                self::assertLessThan(0.6, $waited, 'Коннект должен закончиться по connect_timeout');
                // 5 тиков по 40 мс укладываются в 0.3 с с запасом; на загруженном раннере таймеры опаздывают.
                self::assertGreaterThanOrEqual(
                    3,
                    $ticksWhileWaiting,
                    'Пока коннект висел, остальные корутины обязаны работать',
                );

                // size 1: если бы слот не вернулся, вторая попытка упёрлась бы в acquire_timeout 5 с.
                $startedAt = hrtime(true);

                try {
                    $hanging->fetchOne('SELECT 1');
                    self::fail('Вторая попытка тоже должна закончиться по connect_timeout');
                } catch (ConnectionException $e) {
                    self::assertInstanceOf(ConnectTimeoutException::class, $e->getPrevious());
                }

                self::assertLessThan(0.6, ((float)hrtime(true) - (float)$startedAt) / 1e9);

                $stats = self::pool($registry)->stats();
                self::assertSame(2, $stats->connectTimeoutsTotal);
                self::assertSame(0, $stats->open(), 'Прерванный коннект не оставил соединений');

                // Прерывание не задевает дальнейший ввод-вывод корутины: обычный запрос в той же корутине проходит.
                self::assertSame(1, (int)self::connection($registry)->fetchOne('SELECT 1'));
            }, $dispatcher);
        } finally {
            fclose($silent);
        }

        self::assertCount(2, $dispatcher->of(ConnectTimedOut::class));
    }

    /** @return iterable<string, array{float}> */
    public static function enormousTimeouts(): iterable
    {
        yield '1e300' => [1e300];
        yield 'INF' => [INF];
    }

    /** Огромный срок — это «без срока», а не мгновенный таймаут: время срабатывания таймера Swoole не переполняется. */
    #[DataProvider('enormousTimeouts')]
    public function testAnEnormousConnectTimeoutNeitherCancelsTheConnectNorSpins(float $timeout): void
    {
        $this->runInCoroutine(static function (PoolRegistry $registry) use ($timeout): void {
            // Swoole складывает интервал с текущим временем таймера: пусть оно уйдёт от нуля, как в живом воркере.
            Coroutine::sleep(0.3);
            $connection = self::connection($registry, [
                'connect_timeout' => $timeout,
                'acquire_timeout' => $timeout,
                'maintenance_interval' => 0,
            ]);

            self::assertSame(1, (int)$connection->fetchOne('SELECT 1'));
            Coroutine::sleep(0.1);
            self::assertSame(1, (int)$connection->fetchOne('SELECT 1'));
            self::assertSame(0, self::pool($registry)->stats()->connectTimeoutsTotal);
        });
    }

    /** Огромный acquire_timeout — ожидание без срока: слот дожидаются, а не получают отказ сразу. */
    public function testAnEnormousAcquireTimeoutWaitsForTheSlot(): void
    {
        $this->runInCoroutine(static function (): void {
            $slots = new ChannelSlots(1);
            self::assertSame(SlotResult::Acquired, $slots->acquire(1.0));
            Coroutine::create(static function () use ($slots): void {
                Coroutine::sleep(0.1);
                $slots->release();
            });
            $startedAt = microtime(true);

            self::assertSame(SlotResult::Acquired, $slots->acquire(INF));
            self::assertGreaterThanOrEqual(0.09, microtime(true) - $startedAt);
        });
    }

    /** Срок общий на все хосты: отказ первого не мешает считать прерванное ожидание второго таймаутом. */
    public function testAConnectInterruptedAfterAnotherHostRefusedIsStillAConnectTimeout(): void
    {
        $silent = stream_socket_server('tcp://127.0.0.1:0') ?: self::fail('Не удалось открыть порт');
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($silent, false), ':'), 1);

        try {
            $this->runInCoroutine(static function (PoolRegistry $registry) use ($port): void {
                // На 127.0.0.2 порт закрыт — отказ сразу, на 127.0.0.1 стартовый пакет остаётся без ответа.
                $connection = new CoroutineSafeConnection(
                    ['host' => '127.0.0.2,127.0.0.1', 'port' => $port]
                        + self::db()->params(['size' => 1, 'connect_timeout' => 0.3]),
                    new Driver(registry: $registry),
                );

                try {
                    $connection->fetchOne('SELECT 1');
                    self::fail('Коннект должен закончиться по connect_timeout');
                } catch (ConnectionException $e) {
                    self::assertNotInstanceOf(ConnectionLost::class, $e);
                    self::assertInstanceOf(ConnectTimeoutException::class, $e->getPrevious());
                    self::assertStringContainsString(
                        'Operation canceled',
                        $e->getPrevious()->getPrevious()?->getMessage() ?? '',
                        'Исходная ошибка драйвера сохраняется в цепочке',
                    );
                }
            });
        } finally {
            fclose($silent);
        }
    }

    /** SET NAMES (charset) — часть подключения: зависший на нём сервер держит слот не дольше connect_timeout. */
    public function testAStalledSetNamesIsCutByTheConnectTimeout(): void
    {
        $dispatcher = new RecordingDispatcher();

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            [$failure, $waited] = self::failureOnSetNames($registry, answerAfter: 0.8, connectTimeout: 0.2);

            self::assertInstanceOf(ConnectTimeoutException::class, $failure->getPrevious());
            self::assertGreaterThan(0.15, $waited);
            self::assertLessThan(0.5, $waited);
            self::assertSame(0, self::pool($registry)->stats()->open(), 'Прерванный коннект не оставил соединений');
        }, $dispatcher);

        self::assertCount(1, $dispatcher->of(ConnectTimedOut::class));
    }

    public function testAnErrorOnSetNamesWithinTheDeadlineIsNotReportedAsAConnectTimeout(): void
    {
        $dispatcher = new RecordingDispatcher();

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            [$failure] = self::failureOnSetNames($registry, answerAfter: 0.05, connectTimeout: 1.0);

            self::assertNotInstanceOf(ConnectTimeoutException::class, $failure->getPrevious());
            self::assertStringContainsString('query_wait_timeout', $failure->getMessage());
        }, $dispatcher);

        self::assertSame([], $dispatcher->of(ConnectTimedOut::class));
    }

    /** Swoole прерывает и сам запрос. Недочитанный ответ остался в сокете: такое соединение в пул не возвращается. */
    public function testAConnectionWhoseQueryWasCancelledIsNeverReused(): void
    {
        $dispatcher = new RecordingDispatcher();

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            $connection = self::connection($registry, ['size' => 1]);
            $pid = self::backendPid($connection);
            $cid = Coroutine::getCid();
            Coroutine::create(static function () use ($cid): void {
                Coroutine::sleep(0.1);
                Coroutine::cancel($cid);
            });
            $startedAt = microtime(true);

            try {
                $connection->fetchOne('SELECT pg_sleep(2)');
                self::fail('Прерванный запрос должен упасть');
            } catch (ConnectionLost) {
            }

            self::assertLessThan(0.5, microtime(true) - $startedAt);
            self::assertNotSame($pid, self::backendPid($connection), 'Следующий запрос — на новом бэкенде');
        }, $dispatcher);

        self::assertSame(CloseReason::Broken, $dispatcher->of(ConnectionClosed::class)[0]->reason);
    }

    /** Повтор по ConnectionLost — обычный рецепт, но отменённое приложением повторять нельзя: это нужно различать. */
    #[DataProvider('interruptedQueries')]
    public function testACancelledQueryIsDistinguishableFromALostConnection(Closure $query, bool $throw): void
    {
        $dispatcher = new RecordingDispatcher();

        $this->runInCoroutine(static function (PoolRegistry $registry) use ($query, $throw): void {
            $connection = self::connection($registry, ['size' => 1]);
            $connection->fetchOne('SELECT 1');
            $cid = Coroutine::getCid();
            Coroutine::create(static function () use ($cid, $throw): void {
                Coroutine::sleep(0.1);
                Coroutine::cancel($cid, $throw);
            });

            try {
                $query($connection);
                self::fail('Прерванный запрос должен упасть');
            } catch (ConnectionLost $e) {
                self::assertInstanceOf(CancelledException::class, $e->getPrevious());
            }

            self::assertFalse($connection->isTransactionActive());
            self::assertSame(1, (int)$connection->fetchOne('SELECT 1'), 'Следующий запрос — на новом соединении');
        }, $dispatcher);

        self::assertSame(CloseReason::Broken, $dispatcher->of(ConnectionClosed::class)[0]->reason);
    }

    /**
     * Отменить могут и до запроса, пока пул получает соединение: приложению незачем различать, на каком это этапе.
     */
    public function testCancellationWithAnExceptionLooksTheSameWhileWaitingForAConnection(): void
    {
        $dns = new ScriptedDnsApi();
        $dns->answers(v4: [0.5, null], v6: [0.5, null]);

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            $params = ['host' => 'db.invalid'] + self::db()->params(['size' => 1, 'connect_timeout' => 2.0]);
            $connection = new CoroutineSafeConnection($params, new Driver(registry: $registry));
            self::assertCancelled($connection, 'Ждали DNS');
        }, api: $dns);

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            $connection = self::connection($registry, ['size' => 1, 'acquire_timeout' => 2.0]);
            Coroutine::create(static function () use ($connection): void {
                $connection->fetchOne('SELECT 1');
                Coroutine::sleep(0.3);
            });
            Coroutine::sleep(0.05);
            self::assertCancelled($connection, 'Ждали слот');
            self::assertSame(1, (int)$connection->fetchOne('SELECT 1'), 'Слот не потерян');
        });
    }

    private static function assertCancelled(Connection $connection, string $message): void
    {
        $cid = Coroutine::getCid();
        Coroutine::create(static function () use ($cid): void {
            Coroutine::sleep(0.05);
            Coroutine::cancel($cid, true);
        });

        try {
            $connection->fetchOne('SELECT 1');
            self::fail($message);
        } catch (ConnectionLost $e) {
            self::assertInstanceOf(CancelledException::class, $e->getPrevious(), $message);
        }
    }

    /** @return iterable<string, array{Closure(Connection): mixed, bool}> */
    public static function interruptedQueries(): iterable
    {
        $queries = [
            'запрос' => static fn(Connection $c): mixed => $c->fetchOne('SELECT pg_sleep(1)'),
            'запрос с параметрами' => static fn(Connection $c): mixed => $c->fetchOne('SELECT pg_sleep(?::float)', [1]),
            'транзакция' => static fn(Connection $c): mixed => $c->transactional(
                static fn(): mixed => $c->fetchOne('SELECT pg_sleep(1)'),
            ),
            'вложенная транзакция' => static fn(Connection $c): mixed => $c->transactional(
                static fn(): mixed => $c->transactional(static fn(): mixed => $c->fetchOne('SELECT pg_sleep(1)')),
            ),
        ];

        foreach ($queries as $name => $query) {
            yield $name . ', cancel()' => [$query, false];
            yield $name . ', cancel() с исключением' => [$query, true];
        }
    }

    public function testAWaiterIsWokenAsSoonAsAConnectionIsReleased(): void
    {
        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $connection = self::connection($registry, ['size' => 1, 'acquire_timeout' => 2.0]);
            $group = new WaitGroup();
            $group->add();

            Coroutine::create(static function () use ($connection, $group): void {
                $connection->fetchOne('SELECT 1');
                Coroutine::sleep(0.2);
                $connection->close();
                $group->done();
            });

            Coroutine::sleep(0.02);
            $startedAt = hrtime(true);
            self::assertSame(1, (int)$connection->fetchOne('SELECT 1'));
            $waited = ((float)hrtime(true) - (float)$startedAt) / 1e9;
            $group->wait();

            self::assertGreaterThan(0.1, $waited);
            self::assertLessThan(0.6, $waited, 'Ожидающий должен проснуться по release, а не по таймауту');
        });
    }

    public function testValidationDetectsAConnectionKilledWhileIdle(): void
    {
        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $connection = self::connection($registry, ['size' => 1, 'validate_idle_after' => 0]);

            $pid = self::backendPid($connection);
            $connection->close();
            self::db()->terminateBackend($pid);
            Coroutine::sleep(0.05);

            self::assertNotSame($pid, self::backendPid($connection), 'Убитое idle-соединение поймано проверкой, запрос прошёл без ошибки');
            self::assertSame(1, self::pool($registry)->stats()->validationFailuresTotal);
        });
    }

    public function testIdleConnectionsAboveMinIdleAreClosedByMaintenance(): void
    {
        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $connection = self::connection($registry, [
                'size' => 3,
                'min_idle' => 1,
                'idle_timeout' => 0.2,
                'maintenance_interval' => 0.1,
            ]);
            $group = new WaitGroup();

            for ($i = 0; $i < 3; $i++) {
                $group->add();
                Coroutine::create(static function () use ($connection, $group): void {
                    $connection->executeQuery('SELECT pg_sleep(0.1)');
                    // close() до done(): release уступает планировщику на DISCARD ALL, а defer сработал бы уже после wait().
                    $connection->close();
                    $group->done();
                });
            }

            $group->wait();
            self::assertSame(3, self::pool($registry)->stats()->idle);

            Coroutine::sleep(0.6);

            self::assertSame(1, self::pool($registry)->stats()->idle, 'Обслуживание оставило ровно min_idle');
            self::assertSame(2, self::pool($registry)->stats()->closedTotal);
        });
    }

    public function testMaxLifetimeRecyclesConnectionsUnderLoadWithoutErrors(): void
    {
        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $connection = self::connection($registry, ['size' => 2, 'max_lifetime' => 0.1]);
            $group = new WaitGroup();
            $errors = 0;

            for ($i = 0; $i < 6; $i++) {
                $group->add();
                Coroutine::create(static function () use ($connection, $group, &$errors): void {
                    for ($j = 0; $j < 5; $j++) {
                        try {
                            $connection->fetchOne('SELECT 1');
                            $connection->close();
                            Coroutine::sleep(0.03);
                        } catch (\Throwable) {
                            $errors++;
                        }
                    }

                    $group->done();
                });
            }

            $group->wait();

            self::assertSame(0, $errors);
            self::assertGreaterThan(2, self::pool($registry)->stats()->createdTotal, 'Соединения пересоздавались по max_lifetime');
            self::assertLessThanOrEqual(2, self::pool($registry)->stats()->open());
        });
    }

    public function testClosingThePoolWaitsForLeasesAndALaterQueryGetsAFreshPool(): void
    {
        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $connection = self::connection($registry, ['size' => 2]);
            $group = new WaitGroup();
            $group->add();

            Coroutine::create(static function () use ($connection, $group): void {
                $connection->fetchOne('SELECT 1');
                Coroutine::sleep(0.2);
                $connection->close();
                $group->done();
            });

            Coroutine::sleep(0.02);
            $startedAt = hrtime(true);
            $registry->closeAll(2.0);
            $waited = ((float)hrtime(true) - (float)$startedAt) / 1e9;
            $group->wait();

            self::assertGreaterThan(0.1, $waited, 'close ждёт занятое соединение');
            self::assertSame(0, $registry->count());

            // Закрытый пул не воскресает — следующий запрос получает новый (как вторая команда после console.terminate).
            self::assertSame(1, (int)$connection->fetchOne('SELECT 1'));
            self::assertSame(1, $registry->count());
            self::assertSame(1, self::pool($registry)->stats()->createdTotal, 'Свежий пул, а не закрытый');
        });
    }

    /** Отдельный процесс: после первого Coroutine\run() хуки остаются включёнными, и PDO вне корутины запрещён. */
    #[RunInSeparateProcess]
    public function testTheDriverWorksOutsideTheSchedulerInDirectMode(): void
    {
        $registry = new PoolRegistry();
        $connection = self::connection($registry);

        self::assertSame(1, (int)$connection->fetchOne('SELECT 1'));
        $connection->beginTransaction();
        self::assertSame(1, $connection->getTransactionNestingLevel());
        $connection->commit();
        $connection->close();
        self::assertSame(1, (int)$connection->fetchOne('SELECT 1'), 'После close соединение открывается заново');

        self::assertSame(0, $registry->count(), 'Вне корутины пул не создаётся');
        $connection->close();
    }

    /** @return array{DbalException, float} ошибка подключения и сколько её ждали */
    private static function failureOnSetNames(PoolRegistry $registry, float $answerAfter, float $connectTimeout): array
    {
        $port = self::postgresFailingTheFirstQueryAfter($answerAfter, 'query_wait_timeout');
        $connection = new CoroutineSafeConnection(
            ['host' => '127.0.0.1', 'port' => $port, 'charset' => 'UTF8']
                + self::db()->params(['size' => 1, 'connect_timeout' => $connectTimeout]),
            new Driver(registry: $registry),
        );
        $startedAt = microtime(true);

        try {
            $connection->fetchOne('SELECT 1');
        } catch (DbalException $e) {
            return [$e, microtime(true) - $startedAt];
        }

        self::fail('SET NAMES обязан закончиться ошибкой');
    }

    /** Postgres без пароля: пускает сразу, на первый запрос отвечает ошибкой спустя $delay секунд. Только в корутине. */
    private static function postgresFailingTheFirstQueryAfter(float $delay, string $message): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0') ?: self::fail('Не удалось открыть порт');
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($server, false), ':'), 1);

        Coroutine::create(static function () use ($server, $delay, $message): void {
            $client = stream_socket_accept($server, 5.0);
            fclose($server);

            if ($client === false) {
                return;
            }

            try {
                self::answerTheFirstQueryWithAnError($client, $delay, $message);
            } catch (RuntimeException) {
                // Клиент ушёл раньше времени: исход виден в самом тесте, а исключение в корутине уронило бы процесс.
            } finally {
                fclose($client);
            }
        });

        return $port;
    }

    /** @param resource $client */
    private static function answerTheFirstQueryWithAnError($client, float $delay, string $message): void
    {
        $read = static function (int $length) use ($client): string {
            $data = '';

            while (strlen($data) < $length) {
                $chunk = fread($client, $length - strlen($data));

                if ($chunk === false || $chunk === '') {
                    throw new RuntimeException('Клиент закрыл соединение');
                }

                $data .= $chunk;
            }

            return $data;
        };
        $message32 = static fn(string $type, string $body): string => $type . pack('N', 4 + strlen($body)) . $body;
        $int32 = static function (string $bytes): int {
            $value = unpack('N', $bytes);

            return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
        };

        // SSLRequest и GSSENCRequest отклоняются, следом приходит стартовый пакет.
        do {
            $length = $int32($read(4));
            $code = $int32($read($length - 4));
            $encryptionRequest = $code === 80877103 || $code === 80877104;

            if ($encryptionRequest) {
                fwrite($client, 'N');
            }
        } while ($encryptionRequest);

        fwrite($client, $message32('R', pack('N', 0))
            . $message32('S', "server_version\x0017.0\x00")
            . $message32('S', "client_encoding\x00UTF8\x00")
            . $message32('K', pack('NN', 1, 2))
            . $message32('Z', 'I'));

        $header = $read(5);
        $read($int32(substr($header, 1)) - 4);
        Coroutine::sleep($delay);
        $error = "SERROR\x00VERROR\x00C08P01\x00M{$message}\x00\x00";
        fwrite($client, $message32('E', $error) . $message32('Z', 'I'));

        while (($chunk = fread($client, 1024)) !== false && $chunk !== '') {
        }
    }
}
