<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Pool;

use Doctrine\DBAL\Driver as DoctrineDriver;
use Doctrine\DBAL\Driver\Connection;
use Override;
use PDO;
use SensitiveParameter;
use SwooleDoctrinePool\Config\PoolConfig;
use SwooleDoctrinePool\Coroutine\CoroutineApi;
use SwooleDoctrinePool\Exception\InvalidConfigurationException;
use SwooleDoctrinePool\Exception\UnsupportedRuntimeException;

use function ceil;
use function is_array;
use function is_finite;
use function min;

/**
 * Открывает соединения через штатный DBAL-драйвер pdo_pgsql: DSN, ATTR_DISABLE_PREPARES, SET NAMES
 * и ERRMODE_EXCEPTION — ровно как без пула. Опции пула из driverOptions вырезаются, int-ключи
 * (PDO::ATTR_*) доходят до PDO.
 */
final class DbalConnectionFactory implements ConnectionFactory
{
    /** Срок подключения у самого PDO: столько секунд на каждый хост, если PDO::ATTR_TIMEOUT не задан. */
    private const int PDO_CONNECT_TIMEOUT = 30;
    /** Больше libpq не примет: срок для неё — int. */
    private const int MAX_PDO_CONNECT_TIMEOUT = 2_147_483_647;

    /** @var array<string, mixed> */
    private readonly array $params;

    /** @param array<string, mixed> $params */
    public function __construct(
        private readonly DoctrineDriver $inner,
        #[SensitiveParameter]
        array $params,
        private readonly Clock $clock,
        private readonly ?HostResolver $hosts = null,
        private readonly float $connectTimeout = PoolConfig::DEFAULT_CONNECT_TIMEOUT,
        private readonly ?CoroutineApi $api = null,
    ) {
        if (!empty($params['persistent'])) {
            throw InvalidConfigurationException::persistentNotAllowed();
        }

        unset($params['wrapperClass'], $params['driverClass']);

        if (isset($params['driverOptions']) && is_array($params['driverOptions'])) {
            unset($params['driverOptions'][PoolConfig::OPTIONS_KEY]);
        }

        $this->params = $params;
    }

    /**
     * Первым должен выйти срок пула: по своему PDO завершил бы подключение как потерянное соединение, и приложение
     * получило бы ConnectionLost вместо PoolConnectTimeoutException. Заданный приложением срок PDO остаётся как есть.
     *
     * Только в корутине: вне её срока у пула нет, а по сроку PDO libpq переходит к следующему хосту. Под хуком Swoole
     * она этого не делает, сколько ни задай.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private static function withPdoTimeout(
        #[SensitiveParameter]
        array $params,
        float $connectTimeout,
    ): array {
        $options = $params['driverOptions'] ?? [];

        if (
            !is_finite($connectTimeout)
            || $connectTimeout < (float)self::PDO_CONNECT_TIMEOUT
            || !is_array($options)
            || isset($options[PDO::ATTR_TIMEOUT])
        ) {
            return $params;
        }

        $options[PDO::ATTR_TIMEOUT] = (int)min(ceil($connectTimeout) + 1.0, (float)self::MAX_PDO_CONNECT_TIMEOUT);

        return ['driverOptions' => $options] + $params;
    }

    #[Override]
    public function open(int $id): PhysicalConnection
    {
        $startedAt = $this->clock->now();
        $connection = $this->connect();
        $native = $connection->getNativeConnection();

        if (!$native instanceof PDO) {
            throw UnsupportedRuntimeException::notPdo($native);
        }

        return new PhysicalConnection(
            $id,
            $native,
            $connection,
            (string)$native->getAttribute(PDO::ATTR_SERVER_VERSION),
            $startedAt,
        );
    }

    /** Вне пула разбор имени драйверу не передаётся, и имя разбирает libpq. */
    private function connect(): Connection
    {
        $params = $this->api?->inCoroutine() === true
            ? self::withPdoTimeout($this->params, $this->connectTimeout)
            : $this->params;
        $connect = fn(): Connection => $this->inner->connect($params);

        return $this->hosts === null ? $connect() : $this->hosts->whileConnecting($this->connectTimeout, $connect);
    }
}
