<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Driver;

use Closure;
use Doctrine\DBAL\Driver\API\PostgreSQL\ExceptionConverter;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Connection\StaticServerVersionProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SensitiveParameterValue;
use SwooleDoctrinePool\Driver\PgsqlDriver;
use SwooleDoctrinePool\Exception\HostNotResolvedException;
use SwooleDoctrinePool\Exception\InvalidConfigurationException;

use function array_column;
use function ini_set;
use function putenv;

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

    /** @return iterable<string, array{list<string>, array<string, mixed>}> */
    public static function resolvedNames(): iterable
    {
        yield 'адреса идут рядом с именем' => [
            ['10.0.0.1', '10.0.0.2'],
            ['hostaddr' => '10.0.0.1,10.0.0.2', 'host' => 'db', 'port' => 5432],
        ];
        yield 'имя остаётся libpq' => [[], ['host' => 'db', 'port' => 5432]];
    }

    /**
     * @param list<string> $addresses
     * @param array<string, mixed> $expected
     */
    #[DataProvider('resolvedNames')]
    public function testTheHostIsResolvedTheWayThePoolAsks(array $addresses, array $expected): void
    {
        $asked = [];
        $resolve = static function (string $host) use (&$asked, $addresses): array {
            $asked[] = $host;

            return $addresses;
        };

        self::assertSame($expected, PgsqlDriver::withAddresses(['host' => 'db', 'port' => 5432], $resolve));
        self::assertSame(['db'], $asked);
    }

    public function testAnAddressGivenByTheApplicationIsNotReplaced(): void
    {
        $params = ['host' => 'db', 'hostaddr' => '10.0.0.1'];

        self::assertSame($params, PgsqlDriver::withAddresses($params, self::neverAsked()));
    }

    /** @return iterable<string, array{string, string}> */
    public static function addressesFromTheEnvironment(): iterable
    {
        yield 'сам адрес' => ['PGHOSTADDR', '10.0.0.1'];
        yield 'файл сервисов: адрес может быть в нём' => ['PGSERVICE', 'orders'];
    }

    /** hostaddr в DSN перекрыл бы адрес, который libpq берёт из окружения. */
    #[DataProvider('addressesFromTheEnvironment')]
    public function testAnAddressFromTheEnvironmentIsLeftToLibpq(string $variable, string $value): void
    {
        putenv($variable . '=' . $value);

        try {
            $params = PgsqlDriver::withAddresses(['host' => 'db'], self::neverAsked());
        } finally {
            putenv($variable);
        }

        self::assertSame(['host' => 'db'], $params);
    }

    /** Отказ DNS летит через методы, которым передали параметры соединения, а трассу пишут в лог. */
    public function testAFailedLookupDoesNotLeakThePassword(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            PgsqlDriver::withAddresses(
                ['host' => 'db', 'password' => 's3cret'],
                static fn(string $host): never => throw HostNotResolvedException::dnsFailed($host),
            );
            self::fail('Отказ обязан дойти до вызывающего');
        } catch (HostNotResolvedException $e) {
            $frames = array_column($e->getTrace(), 'args', 'function');

            self::assertInstanceOf(SensitiveParameterValue::class, $frames['withAddresses'][0] ?? null);
        } finally {
            ini_set('zend.exception_ignore_args', (string)$previous);
        }
    }

    /** Без пула драйвер работает как прежде: имя разбирает libpq. */
    public function testWithoutThePoolTheHostIsLeftToLibpq(): void
    {
        self::assertSame(['host' => 'db'], PgsqlDriver::withAddresses(['host' => 'db'], null));
    }

    /** @return Closure(string): never */
    private static function neverAsked(): Closure
    {
        return static fn(string $host): never => self::fail('Имя ' . $host . ' разбирать не нужно');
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
