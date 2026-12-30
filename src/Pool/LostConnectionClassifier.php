<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Pool;

use Doctrine\DBAL\Driver\Exception as DriverException;
use PDOException;
use SwooleDoctrinePool\Exception\AcquireTimeoutException;
use SwooleDoctrinePool\Exception\CancelledException;
use SwooleDoctrinePool\Exception\ConnectTimeoutException;
use SwooleDoctrinePool\Exception\HostNotResolvedException;
use SwooleDoctrinePool\Exception\PoolClosedException;
use Throwable;

use function extension_loaded;
use function in_array;
use function is_string;
use function str_contains;
use function str_starts_with;
use function swoole_strerror;

/**
 * Отличает «соединение мертво» от прочих ошибок. Только для таких соединение уничтожается вместо
 * возврата в пул; constraint-ошибки и deadlock под это не попадают — соединение после них исправно.
 */
final class LostConnectionClassifier
{
    /** @var list<string> SQLSTATE class 08 целиком плюс operator intervention (57P0x). */
    private const array SQLSTATES = ['57P01', '57P02', '57P03', '57P05'];

    /** @var list<string> */
    private const array MESSAGES = [
        'server closed the connection unexpectedly',
        'terminating connection',
        'no connection to the server',
        'could not send data to server',
        'could not receive data from server',
        'SSL SYSCALL error',
        'connection not open',
        'Connection refused',
        'timeout expired',
        'is dead or not enabled',
        'server conn crashed',
    ];

    public function isLost(Throwable $exception): bool
    {
        if (self::isRefusedByPool($exception)) {
            return false;
        }

        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            $sqlState = self::sqlState($e);

            if ($sqlState !== null && str_starts_with($sqlState, '08')) {
                return true;
            }

            if ($sqlState !== null && in_array($sqlState, self::SQLSTATES, true)) {
                return true;
            }

            foreach (self::MESSAGES as $needle) {
                if (str_contains($e->getMessage(), $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Прервало ли ожидание само приложение (Coroutine::cancel()). Отдельного кода у этого нет, у pdo_pgsql — только
     * текст ECANCELED на языке, который приложение задало через setlocale().
     */
    public static function isCancelled(Throwable $exception): bool
    {
        if (self::isRefusedByPool($exception)) {
            return false;
        }

        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            if (
                $e instanceof CancelledException
                || ($e instanceof HostNotResolvedException && $e->isInterrupted)
            ) {
                return true;
            }

            if (self::sqlState($e) !== '08006') {
                continue;
            }

            if (
                str_contains($e->getMessage(), 'Operation canceled')
                || (extension_loaded('swoole') && str_contains($e->getMessage(), swoole_strerror(SOCKET_ECANCELED)))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Отказ пула выдать соединение: потерять было нечего, и отменило ожидание не приложение. Проверяется по всей
     * цепочке до SQLSTATE: DBAL-обёртка отдаёт его 08001, а внутри ConnectTimeoutException — 08006 прерванного
     * коннекта.
     */
    private static function isRefusedByPool(Throwable $exception): bool
    {
        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            if (
                $e instanceof AcquireTimeoutException
                || $e instanceof ConnectTimeoutException
                || $e instanceof PoolClosedException
            ) {
                return true;
            }
        }

        return false;
    }

    private static function sqlState(Throwable $e): ?string
    {
        if ($e instanceof DriverException) {
            return $e->getSQLState();
        }

        if ($e instanceof PDOException && isset($e->errorInfo[0]) && is_string($e->errorInfo[0])) {
            return $e->errorInfo[0];
        }

        return null;
    }
}
