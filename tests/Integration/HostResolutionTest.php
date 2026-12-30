<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Integration;

use Closure;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use SwooleDoctrinePool\DBAL\CoroutineSafeConnection;
use SwooleDoctrinePool\Driver\Driver;
use SwooleDoctrinePool\Event\ConnectTimedOut;
use SwooleDoctrinePool\Exception\ConnectTimeoutException;
use SwooleDoctrinePool\Exception\HostNotResolvedException;
use SwooleDoctrinePool\Pool\PoolRegistry;
use SwooleDoctrinePool\Tests\Integration\Support\CoroutineTestCase;
use SwooleDoctrinePool\Tests\Integration\Support\ScriptedDnsApi;
use SwooleDoctrinePool\Tests\Unit\Fake\RecordingDispatcher;
use SwooleDoctrinePool\Tests\Unit\Fake\RecordingLogger;

use function fclose;
use function file_get_contents;
use function file_put_contents;
use function gethostbyname;
use function is_string;
use function is_writable;
use function max;
use function microtime;
use function stream_socket_get_name;
use function stream_socket_server;
use function strrchr;
use function substr;

use const STREAM_SERVER_BIND;

/**
 * Разбор имени сервера: молчащий DNS держит одно подключение не дольше connect_timeout, а не весь воркер.
 *
 * Имени db.invalid нет ни в одном DNS (RFC 2606): подключение с ним удаётся, только если libpq имя не разбирает.
 */
#[CoversNothing]
final class HostResolutionTest extends CoroutineTestCase
{
    private const string NAME = 'db.invalid';
    private const string RESOLV_CONF = '/etc/resolv.conf';

    private static string $address = '';
    private static string $realName = '';
    private ScriptedDnsApi $dns;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (static::$database !== null) {
            $host = self::db()->params()['host'] ?? null;
            self::$realName = is_string($host) ? $host : 'localhost';
            self::$address = gethostbyname(self::$realName);
        }
    }

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->dns = new ScriptedDnsApi();
    }

    public function testTheAddressComesFromTheResolverAndNotFromLibpq(): void
    {
        $this->dns->answers(v4: [0.0, [self::$address]]);

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            self::assertSame(1, (int)self::named($registry)->fetchOne('SELECT 1'));
        }, api: $this->dns);
    }

    public function testEveryAddressOfTheNameIsTried(): void
    {
        // На 127.0.0.9 порт закрыт: libpq идёт дальше по списку, как и при разборе имени своими силами.
        $this->dns->answers(v4: [0.0, ['127.0.0.9', self::$address]]);

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            self::assertSame(1, (int)self::named($registry)->fetchOne('SELECT 1'));
        }, api: $this->dns);
    }

    /**
     * Какие из адресов двух семейств взяла бы libpq, решают /etc/hosts, search и gai.conf. Раздельные ответы этого не
     * говорят: здесь оба адреса — чужие, и подключение удаётся, только если имя разбирает сама libpq.
     */
    public function testANameWithBothFamiliesIsLeftToLibpq(): void
    {
        $this->dns->answers(v4: [0.0, ['127.0.0.9']], v6: [0.0, ['::1']]);

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            self::assertSame(1, (int)self::named($registry, host: self::$realName)->fetchOne('SELECT 1'));
        }, api: $this->dns);
    }

    /** @return iterable<string, array{array{float, list<string>}, array{float, list<string>}}> */
    public static function answersWithOneFamilyLate(): iterable
    {
        yield 'опаздывает IPv6' => [[0.0, ['127.0.0.9']], [1.0, []]];
        yield 'опаздывает IPv4' => [[1.0, []], [0.0, ['::1']]];
    }

    /**
     * Адрес из первого ответа мог найтись в чужом домене search, а свой — в опоздавшем. Опоздавшего долго не ждут:
     * его поиск по search бывает на секунды длиннее, чем у libpq, которая останавливается на первом найденном.
     *
     * @param array{float, list<string>} $v4
     * @param array{float, list<string>} $v6
     */
    #[DataProvider('answersWithOneFamilyLate')]
    public function testWhenOneFamilyIsLateTheNameIsLeftToLibpq(array $v4, array $v6): void
    {
        $this->dns->answers($v4, $v6);

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            $connection = self::named($registry, ['connect_timeout' => 0.6], host: self::$realName);

            self::assertLessThan(0.3, self::seconds(static fn(): mixed => $connection->fetchOne('SELECT 1')));
        }, api: $this->dns);
    }

    /** Что адресов IPv6 у имени нет, известно с прошлого раза: ждать ответа про них не нужно. */
    public function testAFamilyKnownToBeAbsentIsNotWaitedFor(): void
    {
        $this->dns->answers(v4: [0.0, [self::$address]]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $registry->hosts()->resolve(self::NAME, 1.0);
            $this->dns->answers(v4: [0.0, ['10.1.1.1']], v6: [0.5, []]);

            self::assertLessThan(0.03, self::seconds(static function () use ($registry): void {
                self::assertSame(['10.1.1.1'], $registry->hosts()->resolve(self::NAME, 1.0));
            }));
        }, api: $this->dns);
    }

    public function testANameWithIpv6OnlyIsResolved(): void
    {
        $this->dns->answers(v6: [0.0, ['fd00::1']]);

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            self::assertSame(['fd00::1'], $registry->hosts()->resolve(self::NAME, 1.0));
        }, api: $this->dns);
    }

    /** DNS замолчал, а у имени оба семейства: отдать его libpq значило бы остановить воркер. */
    public function testANameWithBothFamiliesIsNotGivenToLibpqWhileDnsIsSilent(): void
    {
        $this->dns->answers(v4: [0.0, [self::$address]], v6: [0.0, ['::1']]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            self::assertSame([], $registry->hosts()->resolve(self::$realName, 1.0));
            $this->dns->answers(v4: [0.6, null], v6: [0.6, null]);

            $failure = self::failureOf(self::named($registry, ['connect_timeout' => 0.3], host: self::$realName));

            self::assertInstanceOf(HostNotResolvedException::class, $failure->getPrevious()?->getPrevious());

            // DNS отказал сам, раньше срока: прежние адреса обоих семейств — ещё не повод звать libpq.
            Coroutine::sleep(0.6);
            $this->dns->answers(v4: [0.0, null], v6: [0.0, null]);
            $this->expectException(HostNotResolvedException::class);
            $registry->hosts()->resolve(self::$realName, 1.0);
        }, api: $this->dns);
    }

    public function testASilentDnsEndsTheConnectAtConnectTimeoutAndItsLateAnswerServesTheNextOne(): void
    {
        $this->dns->answers(v4: [0.5, [self::$address]], v6: [0.5, []]);
        $dispatcher = new RecordingDispatcher();

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $connection = self::named($registry, ['size' => 1, 'acquire_timeout' => 5.0, 'connect_timeout' => 0.3]);
            $failure = null;

            $waited = self::seconds(static function () use ($connection, &$failure): void {
                $failure = self::failureOf($connection);
            });

            self::assertNotInstanceOf(ConnectionLost::class, $failure);
            self::assertInstanceOf(ConnectTimeoutException::class, $failure->getPrevious());
            self::assertInstanceOf(HostNotResolvedException::class, $failure->getPrevious()->getPrevious());
            self::assertStringContainsString('DNS не разобрал имя сервера', $failure->getMessage());
            self::assertGreaterThan(0.25, $waited);
            self::assertLessThan(0.45, $waited);
            self::assertSame(1, self::pool($registry)->stats()->connectTimeoutsTotal);

            Coroutine::sleep(0.3);
            $this->dns->answers(v4: [1.0, null], v6: [1.0, null]);

            // size 1: запрос проходит, только если прерванное подключение вернуло слот, а поздний ответ запомнен.
            // Новый запрос к DNS молчит, поэтому известный адрес берётся за половину срока.
            $waited = self::seconds(static fn(): mixed => $connection->fetchOne('SELECT 1'));
            self::assertGreaterThan(0.1, $waited);
            self::assertLessThan(0.28, $waited, 'Известный адрес не должен ждать DNS весь connect_timeout');
        }, $dispatcher, api: $this->dns);

        self::assertCount(1, $dispatcher->of(ConnectTimedOut::class));
    }

    public function testWhileDnsIsSilentTheKnownAddressIsUsedAtOnceAndDnsIsNotFlooded(): void
    {
        $this->dns->answers(v4: [0.0, [self::$address]]);
        $logger = new RecordingLogger();

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            self::assertSame([self::$address], $registry->hosts()->resolve(self::NAME, 0.4));

            $this->dns->answers(v4: [0.6, null], v6: [0.6, null]);
            $this->dns->takeAsked();
            self::assertSame([self::$address], $registry->hosts()->resolve(self::NAME, 0.4));

            for ($i = 0; $i < 20; $i++) {
                $waited = self::seconds(static function () use ($registry): void {
                    self::assertSame([self::$address], $registry->hosts()->resolve(self::NAME, 0.4));
                });
                self::assertLessThan(0.02, $waited);
            }

            self::assertSame(2, $this->dns->takeAsked(), 'По одному запросу на семейство адресов');
            Coroutine::sleep(0.6);

            $this->dns->answers(v4: [0.0, ['10.1.1.1']]);
            self::assertSame(['10.1.1.1'], $registry->hosts()->resolve(self::NAME, 0.4), 'Адрес обновился');
        }, logger: $logger, api: $this->dns);

        self::assertCount(1, $logger->records, 'О прежнем адресе — одно предупреждение на запрос к DNS');
    }

    /** Потерян один ответ, DNS исправен: libc повторит запрос через секунды, следующее подключение их не ждёт. */
    public function testALostAnswerHoldsOnlyItsOwnConnect(): void
    {
        $this->dns->answers(v4: [1.0, null], v6: [1.0, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $connection = self::named($registry, ['connect_timeout' => 0.2]);
            self::failureOf($connection);
            $this->dns->answers(v4: [0.0, [self::$address]]);

            self::assertLessThan(0.15, self::seconds(static fn(): mixed => $connection->fetchOne('SELECT 1')));
        }, api: $this->dns);
    }

    /** Воркер ещё не знает адреса, DNS молчит: запросов — не больше предела, а ответ достаётся всем ждущим. */
    public function testWaitingConnectsShareABoundedNumberOfRequests(): void
    {
        $this->dns->answers(v4: [0.2, [self::$address]], v6: [0.2, []]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $results = new Channel(20);

            for ($i = 0; $i < 20; $i++) {
                Coroutine::create(static function () use ($registry, $results): void {
                    $results->push($registry->hosts()->resolve(self::NAME, 1.0));
                });
            }

            for ($i = 0; $i < 20; $i++) {
                self::assertSame([self::$address], $results->pop(1.0));
            }

            self::assertSame(6, $this->dns->takeAsked(), 'По три запроса на семейство адресов');
        }, api: $this->dns);
    }

    /** Запрос в пути — ещё не молчание: после failover все подключения должны уйти на новый сервер. */
    public function testAfterTheAddressChangesConcurrentConnectsAllGetTheNewOne(): void
    {
        $this->dns->answers(v4: [0.0, ['10.0.0.1']]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $registry->hosts()->resolve(self::NAME, 1.0);

            // Прежнее молчание DNS, которое уже кончилось, ничего не меняет.
            $this->dns->answers(v4: [0.2, ['10.0.0.1']], v6: [0.2, []]);
            self::assertSame(['10.0.0.1'], $registry->hosts()->resolve(self::NAME, 0.2));
            Coroutine::sleep(0.2);

            $this->dns->answers(v4: [0.02, ['10.0.0.2']], v6: [0.02, []]);
            $results = new Channel(10);

            for ($i = 0; $i < 10; $i++) {
                Coroutine::create(static function () use ($registry, $results): void {
                    $results->push($registry->hosts()->resolve(self::NAME, 1.0));
                });
            }

            for ($i = 0; $i < 10; $i++) {
                self::assertSame(['10.0.0.2'], $results->pop(1.0));
            }
        }, api: $this->dns);
    }

    /** Имя убрали из DNS: ответ окончательный, прежний адрес больше не действует. */
    public function testANameWithoutAnAddressFailsAtOnce(): void
    {
        $this->dns->answers(v4: [0.0, [self::$address]]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $registry->hosts()->resolve(self::NAME, 2.0);
            $this->dns->answers();
            $failure = null;

            $waited = self::seconds(static function () use ($registry, &$failure): void {
                $failure = self::failureOf(self::named($registry));
            });

            self::assertInstanceOf(ConnectionLost::class, $failure, 'Как и при отказе самого libpq');
            self::assertStringContainsString('нет адреса в DNS', $failure->getMessage());
            self::assertLessThan(0.2, $waited);
        }, api: $this->dns);
    }

    /** DNS ответил на исходе половины срока, а Postgres завис: срок у разбора имени и подключения общий. */
    public function testResolvingAndConnectingShareOneDeadline(): void
    {
        $silent = stream_socket_server('tcp://127.0.0.1:0') ?: self::fail('Не удалось открыть порт');
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($silent, false), ':'), 1);
        $this->dns->answers(v4: [0.3, ['127.0.0.1']]);

        try {
            $this->runInCoroutine(static function (PoolRegistry $registry) use ($port): void {
                $connection = self::named($registry, ['connect_timeout' => 0.5], $port);
                $failure = null;

                $waited = self::seconds(static function () use ($connection, &$failure): void {
                    $failure = self::failureOf($connection);
                });

                self::assertInstanceOf(ConnectTimeoutException::class, $failure->getPrevious());
                self::assertStringContainsString('Postgres не установил соединение', $failure->getMessage());
                self::assertGreaterThan(0.45, $waited);
                self::assertLessThan(0.7, $waited);
            }, api: $this->dns);
        } finally {
            fclose($silent);
        }
    }

    /** Весь путь с настоящим getaddrinfo(): порт 53 занят и не отвечает. */
    public function testARealSilentDnsServerDoesNotStopTheWorker(): void
    {
        $silent = is_writable(self::RESOLV_CONF)
            ? @stream_socket_server('udp://127.0.0.1:53', $code, $error, STREAM_SERVER_BIND)
            : false;

        if ($silent === false) {
            self::markTestSkipped('Нужны root и контейнер: тест подменяет /etc/resolv.conf и занимает порт 53');
        }

        $resolvConf = (string)file_get_contents(self::RESOLV_CONF);
        file_put_contents(self::RESOLV_CONF, "nameserver 127.0.0.1\noptions timeout:1 attempts:1\n");

        try {
            $this->runInCoroutine(static function (PoolRegistry $registry): void {
                $byAddress = new CoroutineSafeConnection(
                    ['host' => self::$address] + self::db()->params(),
                    new Driver(registry: $registry),
                );
                self::assertSame(1, (int)$byAddress->fetchOne('SELECT 1'));

                $gap = 0.0;
                $finished = new Channel(1);
                Coroutine::create(static function () use (&$gap, $finished): void {
                    while ($finished->isEmpty()) {
                        $gap = max($gap, self::seconds(static fn(): mixed => Coroutine::sleep(0.005)));
                    }
                });

                $failure = self::failureOf(self::named($registry, ['connect_timeout' => 0.3]));
                $finished->push(true);

                self::assertInstanceOf(ConnectTimeoutException::class, $failure->getPrevious());
                self::assertLessThan(0.15, $gap, 'Пока DNS молчал, остальные корутины обязаны работать');
            });
        } finally {
            file_put_contents(self::RESOLV_CONF, $resolvConf);
            fclose($silent);
        }
    }

    /** @param array<string, mixed> $pool */
    private static function named(
        PoolRegistry $registry,
        array $pool = [],
        ?int $port = null,
        string $host = self::NAME,
    ): CoroutineSafeConnection {
        $params = ['host' => $host] + self::db()->params($pool);

        return new CoroutineSafeConnection(
            $port === null ? $params : ['port' => $port] + $params,
            new Driver(registry: $registry),
        );
    }

    private static function failureOf(CoroutineSafeConnection $connection): ConnectionException
    {
        try {
            $connection->fetchOne('SELECT 1');
        } catch (ConnectionException $e) {
            return $e;
        }

        self::fail('Подключение обязано закончиться отказом');
    }

    /** @param Closure(): mixed $action */
    private static function seconds(Closure $action): float
    {
        $startedAt = microtime(true);
        $action();

        return microtime(true) - $startedAt;
    }
}
