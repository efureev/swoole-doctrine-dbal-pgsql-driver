<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Exception;

use Doctrine\DBAL\Driver\AbstractException;
use Throwable;

use function sprintf;

/**
 * SQLSTATE 08001 (unable to establish connection): DBAL-конвертер пакета превращает его в ConnectionException.
 * Исходная ошибка прерванного ввода-вывода — в getPrevious(): у pdo_pgsql она без текста, «SQLSTATE[08006] [7]».
 */
final class ConnectTimeoutException extends AbstractException implements Exception
{
    public static function afterWaiting(string $poolLabel, float $waited, float $timeout, Throwable $previous): self
    {
        return new self(
            sprintf(
                'Пул %s: Postgres не установил соединение за %.3f с (connect_timeout %.3f с) — подключение прервано, '
                . 'слот возвращён в пул. Проверьте доступность Postgres/pgbouncer и сеть.',
                $poolLabel,
                $waited,
                $timeout,
            ),
            '08001',
            0,
            $previous,
        );
    }
}
