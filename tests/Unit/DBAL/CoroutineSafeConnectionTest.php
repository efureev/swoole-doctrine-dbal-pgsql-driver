<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\DBAL;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException as DbalDriverException;
use Doctrine\DBAL\Exception\NoActiveTransaction;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use Doctrine\DBAL\TransactionIsolationLevel;
use PDOException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use SwooleDoctrinePool\DBAL\CoroutineSafeConnection;
use SwooleDoctrinePool\Driver\Driver;
use SwooleDoctrinePool\Driver\VirtualConnection;
use SwooleDoctrinePool\Exception\PoolExhaustedException;
use SwooleDoctrinePool\Pool\CountingSlots;
use SwooleDoctrinePool\Pool\PoolRegistry;
use SwooleDoctrinePool\Pool\Slots;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeClock;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeCoroutineApi;
use SwooleDoctrinePool\Tests\Unit\Fake\FakeInnerDriver;
use SwooleDoctrinePool\Tests\Unit\Fake\FakePdo;

use function getmypid;

#[CoversClass(CoroutineSafeConnection::class)]
final class CoroutineSafeConnectionTest extends TestCase
{
    /** @var array<string, mixed> */
    private const array PARAMS = [
        'host' => 'db',
        'dbname' => 'app',
        'user' => 'app',
        'password' => 'secret',
        'serverVersion' => '17.2',
        'wrapperClass' => CoroutineSafeConnection::class,
        'driverOptions' => ['pool' => ['size' => 4]],
    ];

    private FakeCoroutineApi $api;
    private FakeInnerDriver $inner;
    private PoolRegistry $registry;

    #[Override]
    protected function setUp(): void
    {
        $this->api = new FakeCoroutineApi(cid: 1);
        $this->inner = new FakeInnerDriver();
        $this->registry = new PoolRegistry(
            api: $this->api,
            clock: new FakeClock(),
            slotsFactory: static fn(int $size): Slots => new CountingSlots($size),
        );
    }

    public function testTransactionNestingLevelIsIsolatedPerCoroutine(): void
    {
        $connection = $this->connection();

        $connection->beginTransaction();
        self::assertSame(1, $connection->getTransactionNestingLevel());

        $this->api->switchTo(2);
        self::assertFalse($connection->isTransactionActive(), 'Чужая транзакция не видна');
        self::assertSame(0, $connection->getTransactionNestingLevel());

        $connection->beginTransaction();
        self::assertSame(1, $connection->getTransactionNestingLevel(), 'Уровень 1, а не 2: у корутины свой счётчик');
        self::assertCount(2, $this->inner->connections);
        self::assertSame(['beginTransaction'], $this->inner->connections[1]->pdo->log, 'BEGIN, а не SAVEPOINT');

        $this->api->switchTo(1);
        self::assertSame(1, $connection->getTransactionNestingLevel());
    }

    public function testNestedTransactionsUseSavepointsOnTheSameConnection(): void
    {
        $connection = $this->connection();

        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->rollBack();
        self::assertSame(1, $connection->getTransactionNestingLevel());
        $connection->commit();

        self::assertSame(
            ['beginTransaction', 'exec:SAVEPOINT DOCTRINE_2', 'exec:ROLLBACK TO SAVEPOINT DOCTRINE_2', 'commit'],
            $this->pdo()->log,
        );
        self::assertSame(0, $connection->getTransactionNestingLevel());
        self::assertCount(1, $this->inner->connections);
    }

    public function testWithAutoCommitOffATransactionIsOpenedOnFirstUseAndReopenedAfterCommit(): void
    {
        $config = new Configuration();
        $config->setAutoCommit(false);
        $connection = $this->connection($config);

        $connection->executeStatement('UPDATE t SET x = 1');
        self::assertSame(1, $connection->getTransactionNestingLevel(), 'Транзакция открыта автоматически, ровно одна');

        $connection->beginTransaction();
        self::assertSame(2, $connection->getTransactionNestingLevel());
        $connection->commit();
        $connection->commit();

        self::assertSame(1, $connection->getTransactionNestingLevel(), 'После commit без autocommit транзакция открыта снова');
        self::assertSame(
            ['beginTransaction', 'exec:UPDATE t SET x = 1', 'exec:SAVEPOINT DOCTRINE_2', 'exec:RELEASE SAVEPOINT DOCTRINE_2', 'commit', 'beginTransaction'],
            $this->pdo()->log,
        );
    }

    public function testCloseReleasesOnlyTheCurrentCoroutineLease(): void
    {
        $connection = $this->connection();
        $connection->executeQuery('SELECT 1');
        $this->api->switchTo(2);
        $connection->executeQuery('SELECT 2');

        $this->api->switchTo(1);
        $connection->close();

        self::assertFalse($connection->isConnected());
        self::assertSame(1, $this->pool()->stats()->inUse, 'Lease второй корутины не тронут');
        $this->api->switchTo(2);
        self::assertTrue($connection->isConnected());
    }

    public function testACoroutineEndingMidTransactionIsRolledBackAndLeavesNoState(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $connection->executeStatement('INSERT INTO t VALUES (1)');
        $pdo = $this->pdo();

        $this->api->finishCoroutine(1);

        self::assertContains('rollBack', $pdo->log, 'Незакоммиченная работа откачена, а не отдана следующему');
        self::assertSame(1, $this->pool()->stats()->rollbacksOnReleaseTotal);
        self::assertSame(0, $connection->getTransactionNestingLevel(), 'Новая корутина с тем же cid начинает с нуля');
        self::assertFalse($connection->isConnected());
    }

    public function testALostConnectionDuringAQueryEndsTheLeaseAndTheTransactionState(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $this->pdo()->failOn['exec'] = $this->pdoException('08006', 'server closed the connection unexpectedly');

        try {
            $connection->executeStatement('UPDATE t SET x = 1');
            self::fail('Ожидался ConnectionLost');
        } catch (ConnectionLost) {
        }

        self::assertSame(0, $connection->getTransactionNestingLevel());
        self::assertFalse($connection->isConnected());
        self::assertSame(1, $this->pool()->stats()->closedTotal, 'Мёртвое соединение уничтожено, не возвращено');

        $connection->executeQuery('SELECT 1');
        self::assertCount(2, $this->inner->connections, 'Следующий запрос идёт на свежем соединении');
    }

    /** @psalm-suppress UnusedVariable, RedundantCondition psalm считает, что never-closure не даёт выйти из try */
    public function testTransactionalRollsBackWhenTheCallbackThrows(): void
    {
        $connection = $this->connection();

        $escaped = false;

        try {
            $connection->transactional(static function (): void {
                throw new RuntimeException('business error');
            });
        } catch (RuntimeException) {
            $escaped = true;
        }

        self::assertTrue($escaped, 'Исключение должно пройти наружу');
        self::assertSame(['beginTransaction', 'rollBack'], $this->pdo()->log);
        self::assertSame(0, $connection->getTransactionNestingLevel());
    }

    public function testLastInsertIdRunsOnTheSameConnectionAsTheInsert(): void
    {
        $connection = $this->connection();

        $connection->executeStatement('INSERT INTO t VALUES (1)');
        self::assertSame('42', $connection->lastInsertId());
        self::assertCount(1, $this->inner->connections);
        self::assertSame(['exec:INSERT INTO t VALUES (1)', 'lastInsertId'], $this->pdo()->log);
    }

    public function testRollbackOnlyIsTrackedPerCoroutine(): void
    {
        $connection = $this->connection();

        try {
            $connection->setRollbackOnly();
            self::fail('Без транзакции setRollbackOnly невозможен');
        } catch (NoActiveTransaction) {
        }

        $connection->beginTransaction();
        $connection->setRollbackOnly();
        self::assertTrue($connection->isRollbackOnly());

        $this->api->switchTo(2);
        $connection->beginTransaction();
        self::assertFalse($connection->isRollbackOnly());
        $this->api->switchTo(1);

        $this->expectException(CommitFailedRollbackOnly::class);
        $connection->commit();
    }

    public function testDirectModeOutsideCoroutinesTracksTransactionsInTheWrapper(): void
    {
        $this->api->leaveCoroutines();
        $connection = $this->connection();

        $connection->beginTransaction();
        $connection->executeStatement('INSERT INTO t VALUES (1)');
        self::assertSame(1, $connection->getTransactionNestingLevel());
        $connection->commit();
        self::assertSame(0, $connection->getTransactionNestingLevel());
        self::assertSame(['beginTransaction', 'exec:INSERT INTO t VALUES (1)', 'commit'], $this->pdo()->log);

        $connection->beginTransaction();
        $connection->close();
        self::assertFalse($connection->isConnected());
        self::assertSame(0, $connection->getTransactionNestingLevel());
        self::assertContains('rollBack', $this->pdo()->log, 'close() с открытой транзакцией откатывает её');
    }

    public function testIsolationLevelLivesWithTheLease(): void
    {
        $connection = $this->connection();

        $connection->setTransactionIsolation(TransactionIsolationLevel::SERIALIZABLE);
        self::assertSame(TransactionIsolationLevel::SERIALIZABLE, $connection->getTransactionIsolation());

        $this->api->switchTo(2);
        self::assertSame(TransactionIsolationLevel::READ_COMMITTED, $connection->getTransactionIsolation());
    }

    public function testPoolKeyIsExposedForDiagnostics(): void
    {
        self::assertSame('app@db:5432/app', $this->connection()->getPoolKey()->label);
    }

    /** Без serverVersion соединение впервые берётся из пула при определении платформы — DBAL тут не конвертирует. */
    public function testAPoolFailureWhileDetectingThePlatformArrivesAsADbalException(): void
    {
        $params = self::PARAMS;
        unset($params['serverVersion']);
        $connection = new CoroutineSafeConnection($params, new Driver($this->inner, $this->registry), null, $this->api);
        $this->inner->failWith = $this->pdoException('08006', 'Connection refused');

        try {
            $connection->getDatabasePlatform();
            self::fail('Ожидался отказ подключения');
        } catch (DbalDriverException $e) {
            self::assertInstanceOf(ConnectionException::class, $e);
        }
    }

    /** @return iterable<string, array{Closure(CoroutineSafeConnection): mixed}> */
    public static function methodsDbalCallsWithoutConversion(): iterable
    {
        yield 'quote()' => [static fn(CoroutineSafeConnection $c): string => $c->quote('x')];
        yield 'getNativeConnection()' => [static fn(CoroutineSafeConnection $c): mixed => $c->getNativeConnection()];
    }

    /**
     * DBAL зовёт их без convertException, а соединение из пула берётся лениво: отказ пула должен прийти тем же
     * исключением DBAL, что и из запроса.
     *
     * @param Closure(CoroutineSafeConnection): mixed $call
     */
    #[DataProvider('methodsDbalCallsWithoutConversion')]
    public function testAPoolFailureInAMethodDbalDoesNotConvertArrivesAsADbalException(Closure $call): void
    {
        $connection = $this->connection();
        $this->inner->failWith = $this->pdoException('08006', 'Connection refused');

        try {
            $call($connection);
            self::fail('Ожидался отказ подключения');
        } catch (DbalDriverException $e) {
            self::assertInstanceOf(ConnectionException::class, $e);
        }
    }

    /**
     * Именованные параметры первого запроса DBAL раскрывает через платформу — getServerVersion() внутри своего
     * try/catch: отказ пула, уже сконвертированный там, не должен потерять тип при второй конвертации.
     */
    public function testAPoolFailureWhileExpandingTheFirstQueryParametersKeepsItsType(): void
    {
        $params = self::PARAMS;
        unset($params['serverVersion']);
        $params['driverOptions'] = ['pool' => ['size' => 1]];
        $holder = new CoroutineSafeConnection($params, new Driver($this->inner, $this->registry), null, $this->api);
        $holder->beginTransaction();
        $this->api->switchTo(2);
        $connection = new CoroutineSafeConnection($params, new Driver($this->inner, $this->registry), null, $this->api);

        try {
            $connection->executeQuery('SELECT :x', ['x' => 1]);
            self::fail('Единственное соединение пула занято');
        } catch (DbalDriverException $e) {
            self::assertInstanceOf(PoolExhaustedException::class, $e);
        }
    }

    /**
     * Транзакция родителя (autoCommit=false открывает её на первом же запросе) осталась на брошенном после fork
     * соединении: воркер открывает свою, а не пишет в autocommit, считая её открытой.
     */
    public function testAForkedWorkerOutsideCoroutinesStartsItsOwnTransaction(): void
    {
        $this->api->leaveCoroutines();
        $config = new Configuration();
        $config->setAutoCommit(false);
        $connection = $this->connection($config);
        $connection->executeStatement('SELECT 1');
        $parentPdo = $this->pdo();
        $this->fork($connection);

        $connection->executeStatement('INSERT INTO t VALUES (1)');
        $connection->commit();

        self::assertNotSame($parentPdo, $this->pdo());
        self::assertSame(['beginTransaction', 'exec:INSERT INTO t VALUES (1)', 'commit', 'beginTransaction'], $this->pdo()->log);
        self::assertSame(['beginTransaction', 'exec:SELECT 1'], $parentPdo->log);
    }

    public function testAForkedWorkerOutsideCoroutinesHasNoTransactionOfTheParent(): void
    {
        $this->api->leaveCoroutines();
        $connection = $this->connection();
        $connection->beginTransaction();
        $this->fork($connection);

        self::assertFalse($connection->isTransactionActive());
    }

    /** При autoCommit=false connect() открывает транзакцию и сам конвертирует отказ — второй раз нельзя. */
    public function testAnAlreadyConvertedFailureFromConnectIsNotConvertedTwice(): void
    {
        $params = self::PARAMS;
        unset($params['serverVersion']);
        $config = new Configuration();
        $config->setAutoCommit(false);
        $connection = new CoroutineSafeConnection($params, new Driver($this->inner, $this->registry), $config, $this->api);
        $this->inner->failWith = $this->pdoException('08006', 'Connection refused');

        try {
            $connection->getDatabasePlatform();
            self::fail('Ожидался отказ подключения');
        } catch (DbalDriverException $e) {
            self::assertNotInstanceOf(DbalDriverException::class, $e->getPrevious(), 'Сконвертировано дважды');
        }
    }

    /** Обёртка, её driver-level соединение и реестр видят себя в другом процессе — как воркер после fork. */
    private function fork(CoroutineSafeConnection $connection): void
    {
        $pid = (int)getmypid() + 1;
        (new ReflectionProperty(CoroutineSafeConnection::class, 'pid'))->setValue($connection, $pid);
        $inner = (new ReflectionProperty(Connection::class, '_conn'))->getValue($connection);
        self::assertInstanceOf(VirtualConnection::class, $inner);
        (new ReflectionProperty(VirtualConnection::class, 'pid'))->setValue($inner, $pid);
        (new ReflectionProperty(PoolRegistry::class, 'pid'))->setValue($this->registry, $pid);
    }

    private function connection(?Configuration $config = null): CoroutineSafeConnection
    {
        return new CoroutineSafeConnection(self::PARAMS, new Driver($this->inner, $this->registry), $config, $this->api);
    }

    private function pdo(): FakePdo
    {
        return $this->inner->lastPdo();
    }

    private function pool(): \SwooleDoctrinePool\Pool\Pool
    {
        $pools = $this->registry->all();

        return $pools[array_key_first($pools)];
    }

    private function pdoException(string $sqlState, string $message): PDOException
    {
        $e = new PDOException($message);
        $e->errorInfo = [$sqlState, 7, $message];

        return $e;
    }
}
