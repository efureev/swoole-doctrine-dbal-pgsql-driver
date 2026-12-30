<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Driver;

use Closure;
use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use Doctrine\DBAL\Driver\PDO\Connection;
use Doctrine\DBAL\Driver\PDO\Exception;
use Override;
use PDO;
use PDOException;
use Pdo\Pgsql;
use SensitiveParameter;
use SwooleDoctrinePool\Exception\HostNotResolvedException;
use SwooleDoctrinePool\Exception\InvalidConfigurationException;
use SwooleDoctrinePool\Pool\HostResolver;

use function class_exists;
use function getenv;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function str_contains;
use function str_repeat;
use function substr_count;

/**
 * Подключение через PDO pgsql без штатного Doctrine\DBAL\Driver\PDO\PgSQL\Driver: тот на PHP >= 8.4
 * обращается к классу Pdo\Pgsql, которого во встроенном в Swoole драйвере pdo_pgsql нет. Логика та же:
 * DSN из параметров DBAL, ERRMODE_EXCEPTION, отключённые серверные prepared statements, SET NAMES.
 *
 * @psalm-suppress InternalClass, InternalMethod Driver\PDO\Connection и Exception::new — то, чем пользуется сам DBAL
 */
final class PgsqlDriver extends AbstractPostgreSQLDriver
{
    /** Значение PDO::PGSQL_ATTR_DISABLE_PREPARES (в PHP 8.5 константа deprecated в пользу Pdo\Pgsql). */
    private const int ATTR_DISABLE_PREPARES = 1000;

    /** @var list<string> */
    private const array DSN_PARAMS = [
        'host',
        'hostaddr',
        'port',
        'dbname',
        'sslmode',
        'sslrootcert',
        'sslcert',
        'sslkey',
        'sslcrl',
        'application_name',
        'gssencmode',
    ];

    #[Override]
    public function connect(
        #[SensitiveParameter]
        array $params,
    ): Connection {
        if (!empty($params['persistent'])) {
            throw InvalidConfigurationException::persistentNotAllowed();
        }

        foreach (['user', 'password'] as $key) {
            if (isset($params[$key]) && !is_string($params[$key])) {
                throw InvalidConfigurationException::invalidValue($key, $params[$key], 'строка');
            }
        }

        $options = [];

        if (isset($params['driverOptions']) && is_array($params['driverOptions'])) {
            foreach ($params['driverOptions'] as $attribute => $value) {
                if (is_int($attribute)) {
                    $options[$attribute] = $value;
                }
            }
        }

        try {
            $dsn = self::dsn(self::withAddresses($params, HostResolver::current()));
            $pdo = new PDO($dsn, $params['user'] ?? '', $params['password'] ?? '', $options);
        } catch (PDOException $e) {
            throw Exception::new($e);
        }

        $disablePrepares = class_exists(Pgsql::class) ? Pgsql::ATTR_DISABLE_PREPARES : self::ATTR_DISABLE_PREPARES;

        if (!isset($options[$disablePrepares]) || $options[$disablePrepares] === true) {
            $pdo->setAttribute($disablePrepares, true);
        }

        $connection = new Connection($pdo);

        if (isset($params['charset']) && is_string($params['charset'])) {
            // SET NAMES, а не client_encoding в DSN: последнее ломает pgbouncer.
            $connection->exec("SET NAMES '" . $params['charset'] . "'");
        }

        return $connection;
    }

    /**
     * Дополняет параметры адресами сервера: libpq разбирала бы имя сама, останавливая воркер. Имя остаётся в host: по
     * нему libpq проверяет сертификат (sslmode=verify-full).
     *
     * @internal
     *
     * @param array<string, mixed> $params
     * @param (Closure(string): list<string>)|null $resolve
     *
     * @return array<string, mixed>
     *
     * @throws HostNotResolvedException
     */
    public static function withAddresses(
        #[SensitiveParameter]
        array $params,
        ?Closure $resolve,
    ): array {
        $host = $params['host'] ?? null;

        if ($resolve === null || !is_string($host) || !empty($params['hostaddr'])) {
            return $params;
        }

        // Адрес из окружения и файла сервисов libpq берёт сама, hostaddr в DSN его перекрыл бы.
        foreach (['PGHOSTADDR', 'PGSERVICE'] as $variable) {
            if ((string)getenv($variable, true) !== '') {
                return $params;
            }
        }

        $addresses = $resolve($host);

        return $addresses === [] ? $params : ['hostaddr' => implode(',', $addresses)] + $params;
    }

    /** @param array<string, mixed> $params */
    public static function dsn(
        #[SensitiveParameter]
        array $params,
    ): string {
        $host = $params['host'] ?? null;
        $addresses = $params['hostaddr'] ?? null;

        // libpq сопоставляет host и hostaddr попарно: на несколько адресов одного сервера имя нужно повторить.
        if (is_string($host) && $host !== '' && is_string($addresses) && !str_contains($host, ',')) {
            $params['host'] = $host . str_repeat(',' . $host, substr_count($addresses, ','));
        }

        $dsn = 'pgsql:';

        foreach (self::DSN_PARAMS as $name) {
            $value = $params[$name] ?? null;

            if ($value === null || $value === '' || (!is_string($value) && !is_int($value))) {
                continue;
            }

            $dsn .= $name . '=' . $value . ';';
        }

        return $dsn;
    }
}
