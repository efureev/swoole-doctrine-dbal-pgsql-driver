<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Exception;

use Doctrine\DBAL\Driver\AbstractException;

use function sprintf;

/**
 * SQLSTATE 08006 — тот же, с которым имя не разбирает libpq: для приложения это обычный отказ подключения. Если
 * разбор прервал connect_timeout, пул заворачивает его в ConnectTimeoutException.
 */
final class HostNotResolvedException extends AbstractException implements Exception
{
    private const string CONNECTION_FAILURE = '08006';

    /** Ожидание прервано: срок вышел или отменило приложение */
    public private(set) bool $isInterrupted = false;

    public static function noAddress(string $host): self
    {
        return new self(
            sprintf('У имени сервера «%s» нет адреса в DNS. Проверьте host и домены search.', $host),
            self::CONNECTION_FAILURE,
        );
    }

    public static function dnsFailed(string $host): self
    {
        return new self(
            sprintf('DNS отказал в разборе имени сервера «%s». Проверьте доступность DNS.', $host),
            self::CONNECTION_FAILURE,
        );
    }

    public static function interrupted(string $host): self
    {
        $interrupted = new self(
            sprintf('Подключение прервано, пока DNS разбирал имя сервера «%s».', $host),
            self::CONNECTION_FAILURE,
        );
        $interrupted->isInterrupted = true;

        return $interrupted;
    }
}
