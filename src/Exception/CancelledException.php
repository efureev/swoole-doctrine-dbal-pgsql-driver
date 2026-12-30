<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Exception;

use Doctrine\DBAL\Driver\AbstractException;
use Throwable;

use function ltrim;
use function sprintf;

/**
 * Приложение прервало ожидание через Coroutine::cancel(). На уровне DBAL это ConnectionLost с этим исключением в
 * getPrevious(): соединение и правда непригодно, но повторять запрос, как после обрыва, нельзя — его отменили, а
 * Postgres мог его и выполнить.
 */
final class CancelledException extends AbstractException implements Exception
{
    public static function during(Throwable $interrupted): self
    {
        return new self(
            ltrim(sprintf(
                '%s. Ожидание прервано через Coroutine::cancel(); если запрос уже отправлен, Postgres его выполнит.',
                $interrupted->getMessage(),
            ), '. '),
            '08006',
            (int)$interrupted->getCode(),
            $interrupted,
        );
    }
}
