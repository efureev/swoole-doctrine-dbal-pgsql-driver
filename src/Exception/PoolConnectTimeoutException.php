<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Exception;

use Doctrine\DBAL\Exception\ConnectionException;

/**
 * ConnectTimeoutException на уровне обёртки DBAL: ConnectionException, но не ConnectionLost — повтор по нему при
 * зависшем Postgres только множил бы коннекты, держащие слот весь срок.
 */
final class PoolConnectTimeoutException extends ConnectionException implements Exception
{
}
