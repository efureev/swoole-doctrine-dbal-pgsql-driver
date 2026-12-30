<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Exception;

use Doctrine\DBAL\Driver\AbstractException;
use Throwable;

use function sprintf;

/**
 * SQLSTATE 08001 (unable to establish connection): DBAL-конвертер пакета превращает его в ConnectionException.
 * Исходная ошибка прерванного ввода-вывода — в getPrevious(): у pdo_pgsql это «SQLSTATE[08006] [7] Operation canceled».
 */
final class ConnectTimeoutException extends AbstractException implements Exception
{
    public static function afterWaiting(string $poolLabel, float $waited, float $timeout, Throwable $previous): self
    {
        return new self(
            sprintf(
                'Пул %s: %s за %.3f с (connect_timeout %.3f с) — подключение прервано, слот возвращён в пул. '
                . 'Проверьте %s.',
                $poolLabel,
                $previous instanceof HostNotResolvedException
                    ? 'DNS не разобрал имя сервера'
                    : 'Postgres не установил соединение',
                $waited,
                $timeout,
                $previous instanceof HostNotResolvedException
                    ? 'доступность DNS'
                    : 'доступность Postgres/pgbouncer и сеть',
            ),
            '08001',
            0,
            $previous,
        );
    }
}
