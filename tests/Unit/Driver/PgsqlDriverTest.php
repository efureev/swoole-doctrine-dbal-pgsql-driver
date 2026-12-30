<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Driver;

use Doctrine\DBAL\Driver\API\PostgreSQL\ExceptionConverter;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Connection\StaticServerVersionProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleDoctrinePool\Driver\PgsqlDriver;
use SwooleDoctrinePool\Exception\InvalidConfigurationException;

#[CoversClass(PgsqlDriver::class)]
final class PgsqlDriverTest extends TestCase
{
    public function testTheDsnMirrorsDoctrineParameters(): void
    {
        $dsn = PgsqlDriver::dsn([
            'host' => 'db',
            'port' => 5433,
            'dbname' => 'app',
            'user' => 'app',
            'password' => 'secret',
            'sslmode' => 'require',
            'application_name' => 'svc',
            'charset' => 'utf8',
            'driverOptions' => ['pool' => []],
        ]);

        self::assertSame('pgsql:host=db;port=5433;dbname=app;sslmode=require;application_name=svc;', $dsn);
        self::assertStringNotContainsString('secret', $dsn);
    }

    public function testEmptyValuesAreSkipped(): void
    {
        self::assertSame('pgsql:dbname=app;', PgsqlDriver::dsn(['host' => '', 'port' => null, 'dbname' => 'app']));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function addresses(): iterable
    {
        yield 'один адрес' => [['host' => 'db', 'hostaddr' => '10.0.0.1'], 'pgsql:host=db;hostaddr=10.0.0.1;'];
        yield 'имя повторяется на каждый адрес' => [
            ['host' => 'db', 'hostaddr' => 'fd00::1,10.0.0.1'],
            'pgsql:host=db,db;hostaddr=fd00::1,10.0.0.1;',
        ];
        yield 'свои пары хостов и адресов не трогаются' => [
            ['host' => 'a,b', 'hostaddr' => '10.0.0.1,10.0.0.2'],
            'pgsql:host=a,b;hostaddr=10.0.0.1,10.0.0.2;',
        ];
        yield 'адрес без имени' => [['hostaddr' => '10.0.0.1,10.0.0.2'], 'pgsql:hostaddr=10.0.0.1,10.0.0.2;'];
    }

    /**
     * libpq отвергает разное число host и hostaddr.
     *
     * @param array<string, mixed> $params
     */
    #[DataProvider('addresses')]
    public function testTheHostNameIsPairedWithEveryAddress(array $params, string $dsn): void
    {
        self::assertSame($dsn, PgsqlDriver::dsn($params));
    }

    public function testPersistentConnectionsAreRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new PgsqlDriver())->connect(['persistent' => true, 'host' => 'db']);
    }

    public function testItIsAPostgresDriverForDbal(): void
    {
        $driver = new PgsqlDriver();

        self::assertInstanceOf(PostgreSQLPlatform::class, $driver->getDatabasePlatform(new StaticServerVersionProvider('17.0')));
        self::assertInstanceOf(ExceptionConverter::class, $driver->getExceptionConverter());
    }
}
