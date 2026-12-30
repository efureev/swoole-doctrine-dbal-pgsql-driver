<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Pool;

use Doctrine\DBAL\Driver as DoctrineDriver;
use Override;
use PDO;
use SensitiveParameter;
use SwooleDoctrinePool\Config\PoolConfig;
use SwooleDoctrinePool\Exception\InvalidConfigurationException;
use SwooleDoctrinePool\Exception\UnsupportedRuntimeException;

use function getenv;
use function implode;
use function is_array;
use function is_string;

/**
 * Открывает соединения через штатный DBAL-драйвер pdo_pgsql: DSN, ATTR_DISABLE_PREPARES, SET NAMES
 * и ERRMODE_EXCEPTION — ровно как без пула. Опции пула из driverOptions вырезаются, int-ключи
 * (PDO::ATTR_*) доходят до PDO.
 */
final class DbalConnectionFactory implements ConnectionFactory
{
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

    #[Override]
    public function open(int $id): PhysicalConnection
    {
        $startedAt = $this->clock->now();
        $connection = $this->inner->connect($this->resolvedParams());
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

    /**
     * Имя остаётся в host, адреса идут рядом: по имени libpq проверяет сертификат (sslmode=verify-full), а внутренний
     * драйвер, не знающий hostaddr, подключится по имени, как обычно.
     *
     * @return array<string, mixed>
     */
    private function resolvedParams(): array
    {
        $host = $this->params['host'] ?? null;

        if ($this->hosts === null || !is_string($host) || !empty($this->params['hostaddr'])) {
            return $this->params;
        }

        // Адрес из окружения libpq берёт сама, hostaddr в DSN его перекрыл бы.
        if ((string)getenv('PGHOSTADDR', true) !== '') {
            return $this->params;
        }

        $addresses = $this->hosts->resolve($host, $this->connectTimeout);

        return $addresses === [] ? $this->params : ['hostaddr' => implode(',', $addresses)] + $this->params;
    }
}
