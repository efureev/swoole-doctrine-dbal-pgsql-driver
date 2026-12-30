<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Integration;

use Closure;
use Doctrine\DBAL\Driver as DoctrineDriver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use ErrorException;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionProperty;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\System;
use SwooleDoctrinePool\Coroutine\SwooleCoroutineApi;
use SwooleDoctrinePool\DBAL\CoroutineSafeConnection;
use SwooleDoctrinePool\Driver\Driver;
use SwooleDoctrinePool\Driver\PgsqlDriver;
use SwooleDoctrinePool\Event\ConnectTimedOut;
use SwooleDoctrinePool\Exception\ConnectTimeoutException;
use SwooleDoctrinePool\Exception\HostNotResolvedException;
use SwooleDoctrinePool\Pool\PoolRegistry;
use SwooleDoctrinePool\Tests\Integration\Support\CoroutineTestCase;
use SwooleDoctrinePool\Tests\Integration\Support\ScriptedDnsApi;
use SwooleDoctrinePool\Tests\Integration\Support\ShiftedClock;
use SwooleDoctrinePool\Tests\Unit\Fake\RecordingDispatcher;
use SwooleDoctrinePool\Tests\Unit\Fake\RecordingLogger;

use function array_diff_key;
use function array_map;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function gethostbyname;
use function getmypid;
use function ip2long;
use function is_string;
use function is_writable;
use function max;
use function microtime;
use function ord;
use function pack;
use function posix_mkfifo;
use function proc_close;
use function proc_open;
use function range;
use function restore_error_handler;
use function serialize;
use function set_error_handler;
use function stream_set_blocking;
use function stream_socket_get_name;
use function stream_socket_recvfrom;
use function stream_socket_sendto;
use function stream_socket_server;
use function strlen;
use function strpos;
use function strrchr;
use function substr;
use function swoole_async_set;
use function swoole_cpu_num;
use function sys_get_temp_dir;
use function unlink;
use function unserialize;

use const AF_INET;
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

    #[Override]
    protected function tearDown(): void
    {
        Coroutine::set(['aio_core_worker_num' => 0, 'aio_worker_num' => 0]);
        parent::tearDown();
    }

    /** На одном-двух CPU предел по потокам сработал бы раньше того, что проверяет тест. */
    private static function assumeManyThreads(): void
    {
        Coroutine::set(['aio_worker_num' => 64]);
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

    /** Без IPv6 спрашивать о нём незачем: glibc в поисках AAAA обходит все домены search, а libpq — нет. */
    public function testWithoutIpv6OnTheWorkerOnlyIpv4IsAskedFor(): void
    {
        $this->dns->ipv6 = false;
        $this->dns->answers(v4: [0.0, [self::$address]], v6: [1.0, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            self::assertLessThan(0.03, self::seconds(static function () use ($registry): void {
                self::assertSame([self::$address], $registry->hosts()->resolve(self::NAME, 1.0));
            }));
            self::assertSame(1, $this->dns->takeAsked());

            // Одного IPv4 мало, если его адресов нет или это loopback: ::1 доступен и без сети.
            $this->dns->answers(v4: [0.0, ['127.0.0.1']], v6: [0.0, ['::1']]);
            self::assertSame([], $registry->hosts()->resolve('loopback.invalid', 1.0));
            $this->dns->answers(v6: [0.0, ['fd00::1']]);
            self::assertSame(['fd00::1'], $registry->hosts()->resolve('v6.invalid', 1.0));
        }, api: $this->dns);
    }

    /** Мгновенный отказ (SERVFAIL) воркер не держит: без нового вопроса имя надолго осталось бы libpq. */
    public function testAFamilyThatFailedAtOnceIsAskedForAgain(): void
    {
        $this->dns->answers(v4: [0.01, [self::$address]], v6: [0.02, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            self::assertSame([], $registry->hosts()->resolve(self::NAME, 1.0));
            $this->dns->answers(v4: [0.01, [self::$address]]);
            self::assertSame([self::$address], $registry->hosts()->resolve(self::NAME, 1.0));
        }, api: $this->dns);
    }

    /** Адрес уже есть, и ожидание второго семейства не должно съесть весь срок подключения. */
    public function testTheSecondFamilyTakesOnlyAPartOfAShortDeadline(): void
    {
        $this->dns->answers(v4: [0.0, ['127.0.0.9']], v6: [0.5, null]);

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            self::assertLessThan(0.03, self::seconds(static function () use ($registry): void {
                self::assertSame([], $registry->hosts()->resolve(self::$realName, 0.04));
            }));
        }, api: $this->dns);
    }

    /** Запрос про IPv6 застрял, хотя DNS отвечает: каждый новый держал бы воркер на рецикле. */
    public function testAStuckFamilyIsNotAskedForAgain(): void
    {
        $this->dns->answers(v4: [0.005, ['127.0.0.9']], v6: [0.6, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            // Между подключениями проходит больше времени, чем до первого повтора: повторять застрявший тоже незачем.
            for ($i = 0; $i < 3; $i++) {
                self::assertSame([], $registry->hosts()->resolve(self::$realName, 0.4));
                Coroutine::sleep(0.12);
            }

            self::assertSame(4, $this->dns->takeAsked(), 'Три раза про IPv4 и один — про IPv6');
            Coroutine::sleep(0.6);

            self::assertLessThan(0.03, self::seconds(static function () use ($registry): void {
                self::assertSame([], $registry->hosts()->resolve(self::$realName, 1.0));
            }));
            self::assertSame(1, $this->dns->takeAsked());
        }, api: $this->dns);
    }

    /** Swoole теряет зону (fe80::1%eth0), а без неё по адресу не подключиться. */
    public function testALinkLocalAddressIsLeftToLibpq(): void
    {
        $this->dns->answers(v6: [0.0, ['fe80::1']]);

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            self::assertSame([], $registry->hosts()->resolve(self::NAME, 1.0));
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

            self::assertSame(3, $this->dns->takeAsked(), 'По запросу на семейство и один повтор про IPv4');
            Coroutine::sleep(0.7);

            $this->dns->answers(v4: [0.0, ['10.1.1.1']]);
            self::assertSame(['10.1.1.1'], $registry->hosts()->resolve(self::NAME, 0.4), 'Адрес обновился');
        }, logger: $logger, api: $this->dns);

        self::assertCount(1, $logger->records, 'О прежнем адресе предупреждают не чаще раза в минуту');
    }

    /** Запросы перекрываются: пока один отказывает, следующий уже в пути. Предупредить всё равно нужно. */
    public function testALongSilenceIsReportedWhileNewRequestsAreOnTheirWay(): void
    {
        $this->dns->answers(v4: [0.0, [self::$address]]);
        $logger = new RecordingLogger();

        $this->runInCoroutine(function (PoolRegistry $registry) use ($logger): void {
            $registry->hosts()->resolve(self::NAME, 0.4);
            $this->dns->answers(v4: [1.8, null], v6: [1.8, null]);

            for ($i = 0; $i < 20; $i++) {
                $registry->hosts()->resolve(self::NAME, 0.4);
                Coroutine::sleep(0.1);
            }

            self::assertNotSame([], $this->dns->asking(), 'Более новые запросы ещё в пути');
            self::assertCount(1, $logger->records);
        }, logger: $logger, api: $this->dns);
    }

    /** Молчит только IPv4 — единственное семейство имени: ответы про IPv6 не должны возвращать ожидание в полсрока. */
    public function testAnAnswerAboutTheOtherFamilyDoesNotEndTheSilence(): void
    {
        $this->dns->answers(v4: [0.0, [self::$address]]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $registry->hosts()->resolve(self::NAME, 0.4);
            $this->dns->answers(v4: [2.0, null], v6: [0.01, []]);
            $registry->hosts()->resolve(self::NAME, 0.4);

            for ($i = 0; $i < 10; $i++) {
                Coroutine::sleep(0.05);
                self::assertLessThan(0.1, self::seconds(
                    static fn(): array => $registry->hosts()->resolve(self::NAME, 0.4),
                ));
            }
        }, api: $this->dns);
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

            // Потерянные запросы ещё не завершены, а адрес уже известен: DNS всё равно спрашивают заново.
            $this->dns->answers(v4: [0.0, ['10.1.1.1']]);
            self::assertLessThan(0.03, self::seconds(static function () use ($registry): void {
                self::assertSame(['10.1.1.1'], $registry->hosts()->resolve(self::NAME, 1.0));
            }));
        }, api: $this->dns);
    }

    /** Ответ потерян, а DNS исправен и отдаёт новый адрес: прежний не должен держаться, пока не сдастся libc. */
    public function testASilentDnsIsAskedAgainWithoutWaitingForTheLostAnswer(): void
    {
        $this->dns->answers(v4: [0.0, ['10.0.0.1']]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $registry->hosts()->resolve(self::NAME, 0.2);
            $this->dns->answers(v4: [2.0, null], v6: [2.0, null]);
            self::assertSame(['10.0.0.1'], $registry->hosts()->resolve(self::NAME, 0.2));

            $this->dns->answers(v4: [0.01, ['10.0.0.2']], v6: [0.01, []]);
            Coroutine::sleep(0.3);
            self::assertSame(['10.0.0.2'], $registry->hosts()->resolve(self::NAME, 0.2));
        }, api: $this->dns);
    }

    /**
     * DNS терял запросы 0,3 с, пока подключений было много: на их запросы уйдут секунды libc, но уже следующие обязаны
     * успеть в свой срок.
     */
    public function testAShortDnsOutageUnderLoadDoesNotOutliveItself(): void
    {
        $this->dns->answers(v4: [5.0, null], v6: [5.0, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $results = [];

            for ($i = 0; $i < 10; $i++) {
                $results[] = self::resolving($registry, 2.0);
            }

            Coroutine::sleep(0.3);
            $this->dns->answers(v4: [0.0, [self::$address]]);

            foreach ($results as $result) {
                self::assertSame([self::$address], $result->pop(0.5), 'Ждущим отвечает повторный запрос');
            }

            foreach ($this->dns->asking() as $cid) {
                Coroutine::cancel($cid);
            }
        }, api: $this->dns);
    }

    /** Ответ про IPv4 не должен опередить повтор про IPv6: без него имя досталось бы libpq. */
    public function testBothFamiliesAreRetriedTogetherEvenWhenAskedAtDifferentTimes(): void
    {
        $this->dns->answers(v4: [1.0, null], v6: [1.0, null]);
        $this->dns->ipv6 = false;

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $first = self::resolving($registry, 0.8);
            Coroutine::sleep(0.1);
            $this->dns->ipv6 = true;
            $second = self::resolving($registry, 0.8);
            $this->dns->answers(v4: [0.0, [self::$address]]);

            self::assertSame([self::$address], $first->pop(0.3));
            self::assertSame([self::$address], $second->pop(0.3));
        }, api: $this->dns);
    }

    /** Каждый запрос занимает поток, а на них Swoole работает и с файлами. */
    public function testRetriesStopWhenManyNamesAreSilent(): void
    {
        $this->dns->answers(v4: [0.4, null], v6: [0.4, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $limit = 6 * swoole_cpu_num();

            for ($i = 0; $i < $limit / 2; $i++) {
                self::resolving($registry, 0.8, 'db-' . $i . '.invalid');
            }

            Coroutine::sleep(0.35);
            self::assertSame($limit, $this->dns->takeAsked(), 'Только первые запросы, без повторов');
        }, api: $this->dns);
    }

    /**
     * Срока у ожидания нет (connect_timeout: .inf), но DNS, на котором сдалась libc, — это отказ. Повторяй мы запросы и
     * после него, в пути всегда был бы ещё один.
     */
    public function testADeadDnsIsAFailureAndNotAnEndlessWait(): void
    {
        $this->dns->answers(v4: [0.35, null], v6: [0.35, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $failure = self::resolving($registry, 0.4)->pop(1.5);

            self::assertInstanceOf(HostNotResolvedException::class, $failure);
            self::assertStringContainsString('DNS отказал', $failure->getMessage());
        }, api: $this->dns);
    }

    /** Отказал старый запрос, более новый потерян: подключение, начатое после этого, спрашивает само. */
    public function testAConnectStartedAfterAFailureDoesNotWaitForLostRequests(): void
    {
        $this->dns->answers(v4: [0.2, null], v6: [0.2, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            self::resolving($registry, 0.4);
            // Повтор, который уйдёт через 0.1 с, потерян надолго.
            $this->dns->answers(v4: [1.0, null], v6: [1.0, null]);
            Coroutine::sleep(0.25);
            $this->dns->answers(v4: [0.0, [self::$address]]);

            self::assertSame([self::$address], self::resolving($registry, 0.4)->pop(0.3));
        }, api: $this->dns);
    }

    /** Ответил первый запрос, а повтор потерян: DNS исправен, и следующее подключение не ждёт потерянного. */
    public function testALostRetryDoesNotDelayTheNextConnect(): void
    {
        $this->dns->answers(v4: [0.12, [self::$address]], v6: [0.12, []]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $first = self::resolving($registry, 0.4);
            $this->dns->answers(v4: [1.0, null], v6: [1.0, null]);
            self::assertSame([self::$address], $first->pop(0.3));

            $this->dns->answers(v4: [0.0, [self::$address]]);
            self::assertLessThan(0.02, self::seconds(static function () use ($registry): void {
                self::assertSame([self::$address], $registry->hosts()->resolve(self::NAME, 0.4));
            }));
        }, api: $this->dns);
    }

    /** Чужой запрос отказал сразу после начала подключения, а свой ещё в пути: срок только начался. */
    public function testTheFailureOfSomeoneElsesRequestIsNotFinal(): void
    {
        $this->dns->answers(v4: [0.2, null], v6: [0.2, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            self::resolving($registry, 2.0);
            Coroutine::sleep(0.15);
            $this->dns->answers(v4: [0.05, [self::$address]], v6: [0.05, []]);

            self::assertSame([self::$address], self::resolving($registry, 0.4)->pop(0.3));
        }, api: $this->dns);
    }

    /** libc ещё держит потерянный запрос, но спрашивали давно: DNS мог ожить, а адрес — смениться. */
    public function testAfterAnIdlePeriodALostRequestIsNoProofOfSilence(): void
    {
        $this->dns->answers(v4: [0.0, ['10.0.0.1']]);

        $this->runInCoroutine(function (): void {
            $clock = new ShiftedClock();
            $hosts = (new PoolRegistry(api: $this->dns, clock: $clock))->hosts();
            $hosts->resolve(self::NAME, 0.2);
            $this->dns->answers(v4: [0.6, null], v6: [0.6, null]);
            self::assertSame(['10.0.0.1'], $hosts->resolve(self::NAME, 0.2), 'DNS молчит');

            $clock->ahead = 20.0;
            $this->dns->answers(v4: [0.02, ['10.0.0.2']], v6: [0.02, []]);
            self::assertSame(['10.0.0.2'], $hosts->resolve(self::NAME, 0.4));
        });
    }

    /** DNS недавно молчал, но мог уже ожить: только что отправленному запросу дают ответить, прежде чем взять старый адрес. */
    public function testAfterAShortOutageConnectsWaitForTheRequestJustSent(): void
    {
        $this->dns->answers(v4: [0.0, ['10.0.0.1']]);

        $this->runInCoroutine(function (): void {
            $clock = new ShiftedClock();
            $hosts = (new PoolRegistry(api: $this->dns, clock: $clock))->hosts();
            $hosts->resolve(self::NAME, 0.4);
            $this->dns->answers(v4: [1.0, null], v6: [1.0, null]);
            self::assertSame(['10.0.0.1'], $hosts->resolve(self::NAME, 0.4), 'DNS молчит');

            $clock->ahead = 3.0;
            $this->dns->answers(v4: [0.01, ['10.0.0.2']], v6: [0.01, []]);
            $results = new Channel(5);

            for ($i = 0; $i < 5; $i++) {
                Coroutine::create(static function () use ($hosts, $results): void {
                    $results->push($hosts->resolve(self::NAME, 0.4));
                });
            }

            for ($i = 0; $i < 5; $i++) {
                self::assertSame(['10.0.0.2'], $results->pop(1.0));
            }

            // Пока DNS и правда молчит, цена этого — миллисекунды.
            $this->dns->answers(v4: [1.0, null], v6: [1.0, null]);
            $hosts->resolve(self::NAME, 0.4);
            $clock->ahead = 6.0;
            self::assertLessThan(0.1, self::seconds(static function () use ($hosts): void {
                self::assertSame(['10.0.0.2'], $hosts->resolve(self::NAME, 0.4));
            }));
        });
    }

    /** Подключение с коротким сроком, начатое сразу после сбоя DNS, должно дождаться своего запроса. */
    public function testAShortConnectTimeoutIsEnoughRightAfterAnOutage(): void
    {
        self::assumeManyThreads();
        $this->dns->answers(v4: [3.0, null], v6: [3.0, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            self::resolving($registry, 0.4);
            Coroutine::sleep(1.0);
            $this->dns->answers(v4: [0.002, [self::$address]], v6: [0.002, []]);

            self::assertSame([self::$address], self::resolving($registry, 0.4)->pop(0.35));
        }, api: $this->dns);
    }

    /**
     * Пулы с разным сроком к одному серверу: запросы, потерянные при коротком, не должны запрещать спросить другому —
     * имя ушло бы в libpq, и молчащий DNS остановил бы воркер.
     */
    public function testLostRequestsOfOnePoolDoNotKeepAnotherFromAsking(): void
    {
        self::assumeManyThreads();

        foreach (['DNS ожил' => false, 'DNS ответил и замолчал снова' => true] as $case => $isAnsweredOnce) {
            $this->dns->answers(v4: [20.0, null], v6: [20.0, null]);

            $this->runInCoroutine(function () use ($case, $isAnsweredOnce): void {
                $clock = new ShiftedClock();
                $registry = new PoolRegistry(api: $this->dns, clock: $clock);

                for ($i = 0; $i < 12; $i++) {
                    $cid = Coroutine::create(static function () use ($registry): void {
                        try {
                            $registry->hosts()->resolve(self::NAME, 0.4);
                        } catch (HostNotResolvedException) {
                        }
                    });
                    $clock->ahead += 1.0;
                    Coroutine::cancel((int)$cid);
                }

                if ($isAnsweredOnce) {
                    $this->dns->answers(v4: [0.0, ['10.0.0.1']], v6: [0.0, ['fd00::1']]);
                    $registry->hosts()->resolve(self::NAME, 0.4);
                }

                $this->dns->takeAsked();
                $this->dns->answers(v4: [0.05, [self::$address]], v6: [0.05, []]);
                $addresses = self::resolving($registry, 2.0)->pop(0.4);
                $asked = $this->dns->takeAsked();

                foreach ($this->dns->asking() as $cid) {
                    Coroutine::cancel($cid);
                }

                self::assertSame([self::$address], $addresses, $case);
                self::assertSame(2, $asked, $case);
            });
        }
    }

    /** Без срока подключения (.inf) известный адрес тоже не ждёт, пока сдастся libc. */
    public function testWithoutAConnectTimeoutTheKnownAddressIsStillUsedSoon(): void
    {
        $this->dns->answers(v4: [0.0, ['10.0.0.1']]);

        $this->runInCoroutine(function (): void {
            $clock = new ShiftedClock();
            $registry = new PoolRegistry(api: $this->dns, clock: $clock);
            $registry->hosts()->resolve(self::NAME, INF);
            $this->dns->answers(v4: [1.5, null], v6: [1.5, null]);

            $result = self::resolving($registry, INF);
            self::assertFalse($result->pop(0.1), 'DNS дают время ответить');
            $clock->ahead = 2.0;
            self::assertSame(['10.0.0.1'], $result->pop(1.0));
        });
    }

    /** Повторы идут, пока libc не повторит запрос сама (5 с), как бы часто их ни отправляли. */
    #[DataProvider('retriesDuringSilence')]
    public function testRetriesLastUntilLibcRepeatsTheRequest(float $connectTimeout, int $expected): void
    {
        self::assumeManyThreads();
        $this->dns->answers(v4: [0.0, ['10.0.0.1']]);

        $this->runInCoroutine(function () use ($connectTimeout, $expected): void {
            $clock = new ShiftedClock();
            $hosts = (new PoolRegistry(api: $this->dns, clock: $clock))->hosts();
            $hosts->resolve(self::NAME, $connectTimeout);
            $this->dns->answers(v4: [20.0, null], v6: [20.0, null]);

            for ($i = 0; $i < 30; $i++) {
                $hosts->resolve(self::NAME, $connectTimeout);
                $clock->ahead += 1.0;
            }

            $asking = $this->dns->asking();

            foreach ($asking as $cid) {
                Coroutine::cancel($cid);
            }

            self::assertCount($expected + 1, $asking, 'Про IPv4 — до предела, про IPv6 — один: адресов там нет');
        });
    }

    /** @return iterable<string, array{float, int}> */
    public static function retriesDuringSilence(): iterable
    {
        yield 'повтор через 0,25 с' => [0.4, 20];
        yield 'повтор через 1 с' => [2.0, 10];
    }

    /** Предел запросов выбран, новый не отправить: ждать нечего, и подключения сразу берут известный адрес. */
    public function testWhileNoMoreRequestsFitTheSilenceIsNotForgotten(): void
    {
        $this->dns->answers(v4: [0.0, ['10.0.0.1']]);

        $this->runInCoroutine(function (): void {
            $clock = new ShiftedClock();
            $hosts = (new PoolRegistry(api: $this->dns, clock: $clock))->hosts();
            $hosts->resolve(self::NAME, 0.2);
            $this->dns->answers(v4: [1.0, null], v6: [1.0, null]);

            for ($i = 0; $i < 24; $i++) {
                $hosts->resolve(self::NAME, 0.02);
                $clock->ahead += 1.0;
            }

            $this->dns->takeAsked();
            $clock->ahead += 20.0;

            self::assertLessThan(0.1, self::seconds(static function () use ($hosts): void {
                for ($i = 0; $i < 3; $i++) {
                    self::assertSame(['10.0.0.1'], $hosts->resolve(self::NAME, 0.4));
                }
            }));
            self::assertSame(0, $this->dns->takeAsked(), 'Предел и правда выбран');
        });
    }

    /** DNS молчал дольше первых повторов: подключение, начатое после него, не должно дожидаться libc. */
    public function testAfterALongOutageANewConnectGetsItsOwnRequest(): void
    {
        self::assumeManyThreads();
        $this->dns->answers(v4: [5.0, null], v6: [5.0, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            self::resolving($registry, 1.0);
            Coroutine::sleep(1.3);
            $this->dns->answers(v4: [0.0, [self::$address]]);

            $addresses = self::resolving($registry, 1.0)->pop(0.7);

            foreach ($this->dns->asking() as $cid) {
                Coroutine::cancel($cid);
            }

            self::assertSame([self::$address], $addresses);
        }, api: $this->dns);
    }

    /** Ответ про IPv6 потерян, а про IPv4 на этот раз отказ: без повтора ждать было бы нечего. */
    public function testALostAnswerAboutIpv6IsRetriedWhenIpv4Fails(): void
    {
        $this->dns->answers(v4: [0.01, [self::$address]], v6: [1.5, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            self::assertSame([], $registry->hosts()->resolve(self::NAME, 0.8));
            $this->dns->answers(v4: [0.0, null], v6: [0.0, []]);

            self::assertSame([self::$address], self::resolving($registry, 0.8)->pop(0.4));
        }, api: $this->dns);
    }

    /** Потоков у Swoole может быть и меньше обычного: предел повторов берётся от настоящего числа. */
    public function testRetriesRespectTheConfiguredNumberOfThreads(): void
    {
        $this->dns->answers(v4: [0.6, null], v6: [0.6, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            // Потоки уже запущены и простаивают: повторам они не мешают.
            System::readFile(__FILE__);
            Coroutine::set(['aio_core_worker_num' => 1, 'aio_worker_num' => 4]);

            try {
                self::resolving($registry, 0.4);
                Coroutine::sleep(0.5);
            } finally {
                Coroutine::set(['aio_core_worker_num' => 0, 'aio_worker_num' => 0]);
            }

            self::assertSame(4, $this->dns->takeAsked(), 'По запросу и одному повтору на семейство');
        }, api: $this->dns);
    }

    /** Потоки async-io в SWOOLE_THREAD общие на процесс: занять их могут и другие рабочие потоки, и файлы. */
    public function testRetriesRespectThreadsTakenByOthers(): void
    {
        $this->dns->answers(v4: [0.6, null], v6: [0.6, null]);
        $fifo = sys_get_temp_dir() . '/swoole-pool-' . (int)getmypid() . '.fifo';
        self::assertTrue(posix_mkfifo($fifo, 0600));

        try {
            $this->runInCoroutine(function (PoolRegistry $registry) use ($fifo): void {
                Coroutine::set(['aio_core_worker_num' => 1, 'aio_worker_num' => 4]);

                for ($i = 0; $i < 3; $i++) {
                    // Пока в канал никто не пишет, чтение держит поток.
                    Coroutine::create(static fn(): mixed => System::readFile($fifo));
                }

                try {
                    self::resolving($registry, 0.4);
                    Coroutine::sleep(0.5);
                    self::assertSame(2, $this->dns->takeAsked(), 'По запросу на семейство, без повторов');
                } finally {
                    Coroutine::set(['aio_core_worker_num' => 0, 'aio_worker_num' => 0]);
                    $writer = fopen($fifo, 'r+') ?: self::fail('Не удалось открыть канал');
                    Coroutine::sleep(0.05);
                    fclose($writer);
                }
            }, api: $this->dns);
        } finally {
            unlink($fifo);
        }
    }

    /** Предел из swoole_async_set() пакету не виден. Все потоки заняты — повтор только удлинил бы очередь. */
    #[RunInSeparateProcess]
    public function testRetriesStopWhenThreadsRunOutBelowTheKnownLimit(): void
    {
        self::assertTrue(swoole_async_set(['aio_core_worker_num' => 1, 'aio_worker_num' => 2]));
        $this->dns->answers(v4: [0.6, null], v6: [0.6, null]);
        $fifo = sys_get_temp_dir() . '/swoole-pool-' . (int)getmypid() . '.fifo';
        self::assertTrue(posix_mkfifo($fifo, 0600));
        // Открыть канал сам процесс не сможет: свободных потоков у него не останется.
        $writer = proc_open(['sh', '-c', 'sleep 0.6; exec 3<>"$0"; sleep 0.2', $fifo], [], $pipes);
        self::assertIsResource($writer);

        try {
            $this->runInCoroutine(function (PoolRegistry $registry) use ($fifo): void {
                foreach ([$fifo, $fifo, __FILE__] as $file) {
                    // Два чтения из канала держат оба потока, третье ждёт в очереди.
                    Coroutine::create(static fn(): mixed => System::readFile($file));
                }

                self::resolving($registry, 0.4);
                Coroutine::sleep(0.4);
                self::assertSame(2, $this->dns->takeAsked(), 'По запросу на семейство, без повторов');
            }, api: $this->dns);
        } finally {
            proc_close($writer);
            unlink($fifo);
        }
    }

    /** Потоки были заняты, когда подошло время повтора: освободятся — повтор обязан уйти. */
    public function testARetryPostponedByBusyThreadsIsStillSent(): void
    {
        $this->dns->answers(v4: [1.5, null], v6: [1.5, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $limit = 6 * swoole_cpu_num();

            for ($i = 0; $i < $limit / 2; $i++) {
                self::resolving($registry, 0.8, 'db-' . $i . '.invalid');
            }

            $others = $this->dns->asking();
            $result = self::resolving($registry, 0.8);
            Coroutine::sleep(0.1);
            $this->dns->answers(v4: [0.0, [self::$address]]);

            foreach ($others as $cid) {
                Coroutine::cancel($cid);
            }

            self::assertSame([self::$address], $result->pop(0.4));
        }, api: $this->dns);
    }

    /** Молчит ли DNS, каждый пул судит по своему сроку: короткий срок соседа — не повод идти на прежний адрес. */
    public function testAShortDeadlineOfOnePoolDoesNotMakeOthersUseTheOldAddress(): void
    {
        $this->dns->answers(v4: [0.0, ['10.0.0.1']]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $registry->hosts()->resolve(self::NAME, 1.0);
            $this->dns->answers(v4: [0.1, ['10.0.0.2']], v6: [0.1, []]);

            self::assertSame(['10.0.0.1'], $registry->hosts()->resolve(self::NAME, 0.02));
            self::assertSame(['10.0.0.2'], $registry->hosts()->resolve(self::NAME, 2.0));
        }, api: $this->dns);
    }

    /** Приложение прерывает все корутины подряд: запрос к DNS — чужая для него корутина, и падать ей нельзя. */
    public function testCancellingTheDnsRequestIsAFailureAndNotACrash(): void
    {
        $this->dns->answers(v4: [1.0, null], v6: [1.0, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            Coroutine::create(function (): void {
                Coroutine::sleep(0.05);

                foreach ($this->dns->asking() as $cid) {
                    Coroutine::cancel($cid, true);
                }
            });
            $this->expectException(HostNotResolvedException::class);
            $registry->hosts()->resolve(self::NAME, 1.0);
        }, api: $this->dns);
    }

    /** Корутину для запроса создать нельзя: DNS не отказывал, и подключаться это не мешает. */
    public function testWhenTheCoroutineLimitIsReachedTheConnectDoesNotFail(): void
    {
        $this->dns->answers(v4: [0.0, [self::$address]]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $registry->hosts()->resolve(self::NAME, 1.0);
            $limit = Coroutine::getOptions()['max_coroutine'] ?? 100_000;
            Coroutine::set(['max_coroutine' => Coroutine::stats()['coroutine_num']]);
            set_error_handler(static fn(int $code, string $message): never => throw new ErrorException($message));

            try {
                $known = $registry->hosts()->resolve(self::NAME, 1.0);
                $unknown = $registry->hosts()->resolve('other.invalid', 1.0);
            } finally {
                restore_error_handler();
                Coroutine::set(['max_coroutine' => $limit]);
            }

            self::assertSame([self::$address], $known);
            self::assertSame([], $unknown, 'Имя разбирает libpq');
        }, api: $this->dns);
    }

    /** Старый запрос отказал, пока подключение с найденным адресом ждёт второе семейство. */
    public function testALateFailureOfAnOldRequestDoesNotCancelTheFoundAddress(): void
    {
        $this->dns->answers(v4: [1.0, null], v6: [1.0, null]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $result = self::resolving($registry, 0.8, self::$realName);
            [$oldV4] = $this->dns->asking();
            $this->dns->answers(v4: [0.0, ['127.0.0.9']], v6: [1.0, null]);

            // Повтор — через четверть срока, и ещё 50 мс ждут IPv6: старый запрос отказывает в этом промежутке.
            Coroutine::sleep(0.22);
            Coroutine::cancel($oldV4);

            self::assertSame([], $result->pop(0.3), 'Имя достаётся libpq');
        }, api: $this->dns);
    }

    /** Про единственное семейство DNS отказал сразу: молчание про второе ничего не добавит. */
    public function testWhenTheOnlyFamilyFailsTheOtherOneIsNotWaitedFor(): void
    {
        $this->dns->answers(v4: [0.0, [self::$address]]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $registry->hosts()->resolve(self::NAME, 1.0);
            $this->dns->answers(v4: [0.01, null], v6: [1.0, null]);

            for ($i = 0; $i < 3; $i++) {
                self::assertLessThan(0.1, self::seconds(static function () use ($registry): void {
                    self::assertSame([self::$address], $registry->hosts()->resolve(self::NAME, 1.0));
                }));
            }
        }, api: $this->dns);
    }

    /** Swoole молча отбрасывает адреса после шестнадцатого: полный список возьмёт libpq, пока DNS отвечает. */
    public function testANameWithTooManyAddressesIsLeftToLibpqUnlessDnsIsSilent(): void
    {
        $addresses = array_map(static fn(int $i): string => '10.0.0.' . $i, range(1, 16));
        $this->dns->answers(v4: [0.0, $addresses]);

        $this->runInCoroutine(function (PoolRegistry $registry) use ($addresses): void {
            self::assertSame([], $registry->hosts()->resolve(self::NAME, 0.2));
            $this->dns->answers(v4: [0.3, null], v6: [0.3, null]);
            self::assertSame($addresses, $registry->hosts()->resolve(self::NAME, 0.2));
        }, api: $this->dns);
    }

    /** Логического имени в DNS нет: разбирать нужно то, с которым декоратор подключается на самом деле. */
    public function testADecoratorThatReplacesTheHostIsRespected(): void
    {
        $this->dns->answers(v4: [0.0, [self::$address]]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $decorator = new class (new PgsqlDriver(), self::NAME) extends AbstractDriverMiddleware {
                public function __construct(DoctrineDriver $driver, private readonly string $host)
                {
                    parent::__construct($driver);
                }

                #[Override]
                public function connect(array $params): DriverConnection
                {
                    return parent::connect(['host' => $this->host] + $params);
                }
            };
            $connection = new CoroutineSafeConnection(
                ['host' => 'orders-primary'] + self::db()->params(),
                new Driver($decorator, $registry),
            );

            self::assertSame(1, (int)$connection->fetchOne('SELECT 1'));
            self::assertSame([self::NAME], $this->dns->askedNames());
        }, api: $this->dns);
    }

    /** Декоратор вправе сериализовать параметры или взять их ключом кеша: ничего лишнего в них быть не должно. */
    public function testParametersReachADecoratorUnchanged(): void
    {
        $this->dns->answers(v4: [0.0, [self::$address]]);

        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            $decorator = new class (new PgsqlDriver()) extends AbstractDriverMiddleware {
                /** @var array<string, mixed> */
                public array $seen = [];

                #[Override]
                public function connect(array $params): DriverConnection
                {
                    $this->seen = (array)unserialize(serialize($params));

                    return parent::connect($params);
                }
            };
            $params = ['host' => self::NAME] + self::db()->params();
            $connection = new CoroutineSafeConnection($params, new Driver($decorator, $registry));

            self::assertSame(1, (int)$connection->fetchOne('SELECT 1'));
            self::assertSame([], array_diff_key($decorator->seen, $params));
        }, api: $this->dns);
    }

    /**
     * Настоящий getaddrinfo(): 127.1 — адрес IPv4 в краткой записи, адреса IPv6 у него нет, и DNS для этого не нужен.
     */
    public function testARealAnswerTellsAMissingFamilyFromAFailure(): void
    {
        $this->runInCoroutine(static function (PoolRegistry $registry): void {
            self::assertSame(['127.0.0.1'], $registry->hosts()->resolve('127.1', 1.0));
        });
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

            self::assertSame(2, $this->dns->takeAsked(), 'По запросу на семейство адресов');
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

    /** Запросы к DNS, начатые до fork, в воркере не завершатся: он не должен ни ждать их, ни считать своими. */
    public function testAForkedWorkerStartsWithoutTheRequestsOfItsParent(): void
    {
        $this->dns->answers(v4: [0.0, [self::$address]]);

        $this->runInCoroutine(function (PoolRegistry $registry): void {
            $registry->hosts()->resolve(self::NAME, 0.2);
            $this->dns->answers(v4: [1.0, null], v6: [1.0, null]);
            self::assertSame([self::$address], $registry->hosts()->resolve(self::NAME, 0.2));

            (new ReflectionProperty(PoolRegistry::class, 'pid'))->setValue($registry, (int)getmypid() + 1);
            $registry->warmUpAll();
            $this->dns->answers();

            $this->expectException(HostNotResolvedException::class);
            $registry->hosts()->resolve(self::NAME, 0.2);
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

    /**
     * Настоящий getaddrinfo() и настоящие ответы DNS: «имени нет» и «адреса этого семейства нет» — ответ, SERVFAIL — сбой.
     */
    public function testRealDnsAnswersAreToldApart(): void
    {
        $dns = is_writable(self::RESOLV_CONF)
            ? @stream_socket_server('udp://127.0.0.1:53', $code, $error, STREAM_SERVER_BIND)
            : false;

        if ($dns === false) {
            self::markTestSkipped('Нужны root и контейнер: тест подменяет /etc/resolv.conf и занимает порт 53');
        }

        stream_set_blocking($dns, false);
        $resolvConf = (string)file_get_contents(self::RESOLV_CONF);
        file_put_contents(self::RESOLV_CONF, "nameserver 127.0.0.1\noptions timeout:1 attempts:1\n");

        try {
            $this->runInCoroutine(static function () use ($dns): void {
                $finished = new Channel(1);
                Coroutine::create(static function () use ($dns, $finished): void {
                    while ($finished->isEmpty()) {
                        self::answerDnsQuery($dns);
                        Coroutine::sleep(0.002);
                    }
                });
                $api = new SwooleCoroutineApi();
                $answers = array_map(
                    static fn(string $name): ?array => $api->resolveHost($name . '.invalid', AF_INET),
                    ['found' => 'found', 'nxdomain' => 'nxdomain', 'nodata' => 'nodata', 'servfail' => 'servfail'],
                );
                $finished->push(true);

                self::assertSame(
                    ['found' => ['192.0.2.1'], 'nxdomain' => [], 'nodata' => [], 'servfail' => null],
                    $answers,
                );
            });
        } finally {
            file_put_contents(self::RESOLV_CONF, $resolvConf);
            fclose($dns);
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

    /**
     * Ответ DNS, который задан первой меткой имени: found, nxdomain, servfail, остальное — имя есть, адреса нет.
     *
     * @param resource $dns
     */
    private static function answerDnsQuery(mixed $dns): void
    {
        $query = (string)@stream_socket_recvfrom($dns, 512, 0, $client);

        if ($query === '') {
            return;
        }

        $name = substr($query, 13, ord($query[12]));
        $question = substr($query, 12, (int)strpos($query, "\0", 12) + 5 - 12);
        $code = ['nxdomain' => 3, 'servfail' => 2][$name] ?? 0;
        $answer = $name === 'found' ? pack('nnnNnN', 0xC00C, 1, 1, 60, 4, ip2long('192.0.2.1')) : '';
        $header = substr($query, 0, 2) . pack('n5', 0x8180 | $code, 1, $answer === '' ? 0 : 1, 0, 0);
        $response = $header . $question . $answer;
        self::assertSame(strlen($response), stream_socket_sendto($dns, $response, 0, $client));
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

    /** Разбор в своей корутине. @return Channel адреса или HostNotResolvedException */
    private static function resolving(PoolRegistry $registry, float $connectTimeout, string $host = self::NAME): Channel
    {
        $result = new Channel(1);
        Coroutine::create(static function () use ($registry, $connectTimeout, $host, $result): void {
            try {
                $result->push($registry->hosts()->resolve($host, $connectTimeout));
            } catch (HostNotResolvedException $e) {
                $result->push($e);
            }
        });

        return $result;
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
