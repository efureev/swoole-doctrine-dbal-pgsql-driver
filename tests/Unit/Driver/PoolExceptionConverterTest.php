<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Driver;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\API\PostgreSQL\ExceptionConverter;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PDOException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SwooleDoctrinePool\Driver\PoolExceptionConverter;
use SwooleDoctrinePool\Exception\AcquireTimeoutException;
use SwooleDoctrinePool\Exception\CancelledException;
use SwooleDoctrinePool\Exception\ConnectionLostException;
use SwooleDoctrinePool\Exception\ConnectTimeoutException;
use SwooleDoctrinePool\Exception\Exception as PackageException;
use SwooleDoctrinePool\Exception\HostNotResolvedException;
use SwooleDoctrinePool\Exception\PoolClosedException;
use SwooleDoctrinePool\Exception\PoolConnectTimeoutException;
use SwooleDoctrinePool\Exception\PoolExhaustedException;
use SwooleDoctrinePool\Pool\LostConnectionClassifier;

#[CoversClass(PoolExceptionConverter::class)]
final class PoolExceptionConverterTest extends TestCase
{
    private PoolExceptionConverter $converter;

    #[Override]
    protected function setUp(): void
    {
        $this->converter = new PoolExceptionConverter(new ExceptionConverter(), new LostConnectionClassifier());
    }

    public function testAcquireTimeoutBecomesPoolExhaustedWhichIsAConnectionException(): void
    {
        $converted = $this->converter->convert(AcquireTimeoutException::afterWaiting('p', 5.0, 10, 2), null);

        self::assertInstanceOf(PoolExhaustedException::class, $converted);
        self::assertInstanceOf(ConnectionException::class, $converted);
        self::assertNotInstanceOf(ConnectionLost::class, $converted, 'Исчерпание пула — не потеря соединения: lease нечего закрывать');
    }

    public function testConnectTimeoutBecomesAConnectionExceptionWithThePackageMarkerNotConnectionLost(): void
    {
        $converted = $this->converter->convert(
            ConnectTimeoutException::afterWaiting('p', 0.5, 0.5, new PDOException('SQLSTATE[08006] [7]')),
            null,
        );

        self::assertInstanceOf(ConnectionException::class, $converted);
        self::assertNotInstanceOf(ConnectionLost::class, $converted, 'Соединения не было — терять нечего');
        self::assertNotInstanceOf(PoolExhaustedException::class, $converted, 'Пул не исчерпан: Postgres не ответил');
        self::assertInstanceOf(PoolConnectTimeoutException::class, $converted);
        self::assertInstanceOf(PackageException::class, $converted, 'Маркер пакета ловит и таймаут подключения');
    }

    /** @return iterable<string, array{DriverException, bool}> */
    public static function connectionFailures(): iterable
    {
        yield 'запрос прерван' => [self::pdoException(['08006', 7, 'Operation canceled']), true];
        yield 'прервано ожидание DNS' => [HostNotResolvedException::interrupted('db'), true];
        yield 'cancel() с исключением' => [CancelledException::during(new RuntimeException()), true];
        yield 'он же в обёртке middleware' => [
            self::wrapped('08006', CancelledException::during(new RuntimeException())),
            true,
        ];
        yield 'запрос прерван, в обёртке' => [
            self::wrapped('08006', self::pdoException(['08006', 7, 'Operation canceled'])),
            true,
        ];
        yield 'обрыв' => [self::pdoException(['08006', 7, 'server closed the connection unexpectedly']), false];
        yield 'DNS отказал' => [HostNotResolvedException::dnsFailed('db'), false];
    }

    /** Соединение непригодно в обоих случаях, но повторять можно только после обрыва. */
    #[DataProvider('connectionFailures')]
    public function testACancellationIsALostConnectionWithItsOwnCause(DriverException $failure, bool $isCancelled): void
    {
        $converted = $this->converter->convert($failure, null);

        self::assertInstanceOf(ConnectionLost::class, $converted, 'DBAL закрывает соединение только по нему');
        self::assertSame($isCancelled, $converted->getPrevious() instanceof CancelledException);
        self::assertSame('08006', $converted->getSQLState());
    }

    /** Подключение прервал срок пула, а не приложение. */
    public function testAWrappedConnectTimeoutIsNotACancellation(): void
    {
        $timeout = ConnectTimeoutException::afterWaiting(
            'p',
            0.5,
            0.5,
            self::pdoException(['08006', 7, 'Operation canceled']),
        );

        self::assertNotInstanceOf(
            ConnectionLost::class,
            $this->converter->convert(self::wrapped('08001', $timeout), null),
        );
    }

    /** Middleware над пулом вправе обернуть исключение драйвера в своё. */
    private static function wrapped(string $sqlState, DriverException $previous): DriverException
    {
        return new class ('wrapped', $sqlState, 0, $previous) extends AbstractException {
        };
    }

    /** Текст отмены в чужой ошибке — например, из RAISE в функции — отменой не делает. */
    public function testTheTextOfACancellationAloneIsNotACancellation(): void
    {
        $converted = $this->converter->convert(self::pdoException(['P0001', 7, 'Operation canceled']), null);

        self::assertNotInstanceOf(ConnectionLost::class, $converted);
    }

    /** @param array{string, int, string} $errorInfo */
    private static function pdoException(array $errorInfo): DriverException
    {
        $exception = new PDOException('SQLSTATE[' . $errorInfo[0] . ']: ' . $errorInfo[1] . ' ' . $errorInfo[2]);
        $exception->errorInfo = $errorInfo;

        return Exception::new($exception);
    }

    /** DBAL конвертирует поверх connect() и getServerVersion() обёртки, которые уже сконвертировали сами. */
    public function testAnAlreadyConvertedExceptionIsReturnedAsIs(): void
    {
        $once = $this->converter->convert(AcquireTimeoutException::afterWaiting('p', 5.0, 10, 2), null);

        self::assertSame($once, $this->converter->convert($once, null));
    }

    public function testPoolClosedBecomesPoolExhausted(): void
    {
        self::assertInstanceOf(PoolExhaustedException::class, $this->converter->convert(PoolClosedException::forPool('p'), null));
    }

    public function testOurConnectionLostBecomesDbalConnectionLost(): void
    {
        $converted = $this->converter->convert(ConnectionLostException::brokenInTransaction('p', 1), null);

        self::assertInstanceOf(ConnectionLost::class, $converted);
    }

    public function testSqlState08006IsUpgradedToConnectionLost(): void
    {
        self::assertInstanceOf(ConnectionLost::class, $this->converter->convert($this->pdo('08006', 'connection failure'), null));
    }

    public function testAdminShutdownIsUpgradedToConnectionLost(): void
    {
        self::assertInstanceOf(ConnectionLost::class, $this->converter->convert($this->pdo('57P01', 'terminating'), null));
    }

    public function testOrdinaryErrorsKeepTheirSpecificDbalClass(): void
    {
        self::assertInstanceOf(
            UniqueConstraintViolationException::class,
            $this->converter->convert($this->pdo('23505', 'duplicate key'), null),
        );
        self::assertInstanceOf(
            DeadlockException::class,
            $this->converter->convert($this->pdo('40P01', 'deadlock detected'), null),
        );
    }

    private function pdo(string $sqlState, string $message): Exception
    {
        $e = new PDOException($message);
        $e->errorInfo = [$sqlState, 7, $message];

        return Exception::new($e);
    }
}
