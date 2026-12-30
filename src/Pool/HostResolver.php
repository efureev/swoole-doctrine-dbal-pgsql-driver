<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Pool;

use Closure;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use SwooleDoctrinePool\Coroutine\CoroutineApi;
use SwooleDoctrinePool\Coroutine\ResolvingCoroutineApi;
use SwooleDoctrinePool\Event\EventEmitter;
use SwooleDoctrinePool\Exception\HostNotResolvedException;
use Throwable;

use function array_unique;
use function array_values;
use function ceil;
use function count;
use function extension_loaded;
use function filter_var;
use function in_array;
use function max;
use function min;
use function preg_match;
use function spl_object_id;
use function swoole_cpu_num;

use const FILTER_VALIDATE_IP;
use const INF;

/**
 * Разбирает имя сервера до подключения, чтобы молчащий DNS держал подключения к этому имени, а не весь воркер. Один
 * на воркер: помнит последние адреса и отдаёт их, пока DNS недоступен.
 *
 * Swoole спрашивает адреса IPv4 и IPv6 только порознь, libpq — вместе. Результат тот же, если у одного из семейств
 * адресов нет или у воркера нет IPv6 (исключение — в HostAddresses::isV4Enough()). Иначе по раздельным ответам не
 * узнать, какие из них взяла бы libpq: это решают /etc/hosts, search и gai.conf, и догадка увела бы подключение на
 * чужой сервер. Такое имя, как только DNS ответил, разбирает она сама.
 */
final class HostResolver
{
    /** Ключ контекста корутины, под которым драйвер находит разбор имени. */
    private const string CONTEXT_KEY = 'swoole_doctrine_pool.resolve_host';

    /**
     * Сколько ждать ответа, когда адреса уже есть, но не дольше четверти connect_timeout: про второе семейство
     * (Resolution Delay из RFC 8305) и на только что отправленный запрос, если DNS до этого молчал. Больше — и каждое
     * подключение при молчащем DNS стало бы заметно дольше; меньше — не успел бы и исправный.
     */
    private const float GRACE = 0.05;

    /** Дольше этого не ждать молчащий DNS, если адрес известен: client response timer из RFC 8767. */
    private const float MAX_SILENCE = 1.8;

    /**
     * Запросов на имя и семейство одновременно. Одного мало: при потерянном ответе libc повторяет запрос через секунды.
     * Хватить должно до тех пор, пока она не начнёт повторять сама, поэтому при частых повторах их больше — см.
     * maxPending().
     */
    private const int MAX_PENDING = 10;
    /** Через сколько libc повторяет запрос сама (timeout в resolv.conf по умолчанию). */
    private const float LIBC_RETRY = 5.0;

    /**
     * Повторы прекращаются, когда запросы про все имена воркера заняли такую долю потоков Swoole: на них же он работает
     * с файлами. Первый запрос про имя уходит всегда.
     */
    private const float RETRY_THREADS = 0.75;
    /** Потоков на CPU, если aio_worker_num не задан (SW_AIO_THREAD_NUM_MULTIPLE). */
    private const int THREADS_PER_CPU = 8;

    /**
     * Через сколько повторять неотвеченный запрос: через четверть connect_timeout, но не позже этого. Следующие — втрое
     * реже, но не реже половины connect_timeout: подключение, начатое после долгого сбоя, должно дождаться своего.
     */
    private const float FIRST_RETRY = 0.5;
    private const float RETRY_GROWTH = 3.0;
    /**
     * Границы этой половины. Чаще — слишком много потоков уйдёт на молчащий DNS; поэтому при connect_timeout меньше
     * этого подключение может и не дождаться своего запроса. Реже — ни к чему.
     */
    private const float MIN_LAST_RETRY = 0.25;
    private const float MAX_LAST_RETRY = 1.0;

    /** Повтор отложен: заняты потоки. Когда они освободятся, никто не сообщит. */
    private const float BUSY_RECHECK = 0.05;

    private const float WARNING_INTERVAL = 60.0;

    /** Больше Swoole не отдаёт (SW_DNS_HOST_BUFFER_SIZE), лишние адреса отбрасывает молча. */
    private const int MAX_ADDRESSES = 16;

    /** @var array<string, HostAddresses> */
    private array $names = [];

    public function __construct(
        private readonly CoroutineApi $api,
        private readonly Clock $clock,
        private readonly EventEmitter $events,
    ) {
    }

    /**
     * Выполняет $connect, дав драйверу разбор имени. Разбирает имя сам драйвер, а не пул: декоратор между ними может
     * подменить host, и адрес прежнего имени увёл бы на прежний сервер. Через контекст корутины, а не параметры
     * соединения: их декоратор вправе сериализовать, хешировать и писать в лог.
     *
     * @template T
     *
     * @param Closure(): T $connect
     *
     * @return T
     */
    public function whileConnecting(float $connectTimeout, Closure $connect): mixed
    {
        if (!$this->api->inCoroutine()) {
            return $connect();
        }

        $context = $this->api->context();
        $outer = $context[self::CONTEXT_KEY] ?? null;
        $context[self::CONTEXT_KEY] = fn(string $host): array => $this->resolve($host, $connectTimeout);

        try {
            return $connect();
        } finally {
            if ($outer === null) {
                unset($context[self::CONTEXT_KEY]);
            } else {
                $context[self::CONTEXT_KEY] = $outer;
            }
        }
    }

    /** @return (Closure(string): list<string>)|null null — подключается не пул, имя разбирает libpq */
    public static function current(): ?Closure
    {
        if (!extension_loaded('swoole') || Coroutine::getCid() <= 0) {
            return null;
        }

        /** @var (Closure(string): list<string>)|null */
        return Coroutine::getContext()[self::CONTEXT_KEY] ?? null;
    }

    /** После fork: запросы родителя здесь не завершатся никогда. */
    public function reset(): void
    {
        $this->names = [];
    }

    /**
     * Пока адрес неизвестен, ждёт без своего срока: ожидание прерывает connect_timeout пула. Известный адрес берёт, не
     * дождавшись нового за половину connect_timeout, — остаток нужен самому подключению.
     *
     * @return list<string> пустой — имя разбирает libpq
     *
     * @throws HostNotResolvedException
     */
    public function resolve(string $host, float $connectTimeout): array
    {
        $api = $this->api;

        if (!$api instanceof ResolvingCoroutineApi || !$api->inCoroutine() || !self::isName($host)) {
            return [];
        }

        $name = $this->names[$host] ??= new HostAddresses();
        $name->ipv6 = $api->hasIpv6();
        $knownFrom = $name->knownFrom;
        $inbox = new Channel(1);
        $name->waiting[spl_object_id($inbox)] = $inbox;

        try {
            $asked = $this->await($inbox, $api, $host, $name, $connectTimeout);
        } finally {
            unset($name->waiting[spl_object_id($inbox)]);
        }

        return $this->choose($host, $name, $knownFrom, $asked);
    }

    /**
     * Всё остальное — синтаксис libpq: сокеты (/ и @), списки хостов, кавычки, пробелы и перевод строки вокруг имени,
     * другие параметры после него.
     */
    private static function isName(string $host): bool
    {
        return preg_match('/^[a-z0-9._-]+$/iD', $host) === 1 && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    /**
     * @param list<string> $addresses
     *
     * @return list<string>
     */
    private static function unique(array $addresses): array
    {
        return array_values(array_unique($addresses));
    }

    /**
     * Нельзя ли обойтись этими адресами: список мог прийти неполным, а у link-local потеряна зона (fe80::1%eth0).
     *
     * @param list<string> $addresses
     */
    private static function isIncomplete(array $addresses): bool
    {
        foreach ($addresses as $address) {
            if (preg_match('/^fe[89ab]/i', $address) === 1) {
                return true;
            }
        }

        return count($addresses) >= self::MAX_ADDRESSES;
    }

    /**
     * Через сколько секунд повторить незавершённый запрос; INF — не повторять.
     */
    private function retryIn(HostAddresses $name, int $family, int $since, float $connectTimeout): float
    {
        if (!$name->isWorthRetrying($family, $since)) {
            return INF;
        }

        $pending = $name->pendingCount($family);
        $interval = min(
            min(self::FIRST_RETRY, $connectTimeout / 4.0) * self::RETRY_GROWTH ** (float)max(0, $pending - 1),
            self::lastRetry($connectTimeout),
        );
        $retryIn = $interval - $name->sinceAsked($family, $this->clock->now());

        return $this->canRepeat($name, $family, $connectTimeout) ? $retryIn : max(self::BUSY_RECHECK, $retryIn);
    }

    private static function lastRetry(float $connectTimeout): float
    {
        return min(self::MAX_LAST_RETRY, max(self::MIN_LAST_RETRY, $connectTimeout / 2.0));
    }

    private static function maxPending(HostAddresses $name, float $connectTimeout): int
    {
        return $name->maxPending = max(
            $name->maxPending,
            self::MAX_PENDING,
            (int)ceil(self::LIBC_RETRY / self::lastRetry($connectTimeout)),
        );
    }

    private function canRepeat(HostAddresses $name, int $family, float $connectTimeout): bool
    {
        return $name->pendingCount($family) < self::maxPending($name, $connectTimeout) && !$this->isBusy();
    }

    /** Занято ли столько потоков, что повторять запросы к DNS уже нельзя. */
    private function isBusy(): bool
    {
        // В SWOOLE_THREAD потоки async-io — одни на весь процесс, а реестр у каждого рабочего потока свой.
        $stats = Coroutine::stats();
        $idle = (int)($stats['aio_idle_worker_num'] ?? 0);
        $queued = (int)($stats['aio_queue_size'] ?? 0);

        // Поток Swoole добавляет сразу, как только их не хватает. Очередь — значит, больше нельзя, а сколько именно их
        // может быть, известно не всегда (см. threads()).
        if ($queued > $idle) {
            return true;
        }

        $busy = (int)($stats['aio_worker_num'] ?? 0) - $idle + $queued;
        $pending = 0;

        foreach ($this->names as $name) {
            $pending += $name->pendingCount(HostAddresses::V4) + $name->pendingCount(HostAddresses::V6);
        }

        return (float)max($busy, $pending) >= self::threads() * self::RETRY_THREADS;
    }

    /**
     * Сколько потоков Swoole заведёт самое большее: на каждый запрос к DNS уходит один. Заданное через
     * swoole_async_set() узнать нельзя, а заданное через Coroutine::set() Swoole не применяет.
     */
    private static function threads(): float
    {
        // Сюда попадает заданное через Server::set(). 0 — не задано.
        $options = Coroutine::getOptions() ?? [];
        $most = (int)($options['aio_worker_num'] ?? 0);
        $least = (int)($options['aio_core_worker_num'] ?? 0);

        return (float)($most > 0
            ? max($most, $least > 0 ? $least : swoole_cpu_num())
            : self::THREADS_PER_CPU * swoole_cpu_num());
    }

    /** @return bool false — спросить некому */
    private function ask(ResolvingCoroutineApi $api, string $host, HostAddresses $name, int $family): bool
    {
        $request = $name->ask($family, $this->clock->now());

        // Достигнут max_coroutine: Swoole сообщает об этом предупреждением, и обработчик ошибок приложения вправе
        // превратить его в исключение.
        try {
            $started = Coroutine::create(function () use ($api, $host, $name, $family, $request): void {
                // Coroutine::cancel($cid, true) бросает из ожидания, а непойманное здесь исключение роняет воркер.
                try {
                    $addresses = $api->resolveHost($host, $family);
                } catch (Throwable) {
                    $addresses = null;
                }

                $this->accept($host, $name, $family, $request, $addresses);
            }) !== false;
        } catch (Throwable) {
            $started = false;
        }

        if (!$started) {
            $name->forget($family, $request);
        }

        return $started;
    }

    /** @param list<string>|null $addresses */
    private function accept(string $host, HostAddresses $name, int $family, int $request, ?array $addresses): void
    {
        $now = $this->clock->now();
        $current = $name->answer($family, $request, $addresses, $now);

        if (
            !$current
            || $addresses !== null
            || $name->onlyFamily() !== $family
            || $now - $name->warnedAt < self::WARNING_INTERVAL
        ) {
            return;
        }

        $name->warnedAt = $now;
        $this->events->logger()->warning(
            'swoole_pool: DNS не ответил на запрос имени {host}, берём последний известный адрес',
            ['host' => $host, 'addresses' => self::unique($name->known[$family])],
        );
    }

    /**
     * Спрашивает DNS и ждёт ответа. Запрос один на всех ждущих; потерянный повторяется, не дожидаясь libc.
     *
     * @return bool false — спросить некому, ответа не будет
     *
     * @throws HostNotResolvedException ожидание прервано: продолжать нельзя и с известным адресом, срок уже вышел
     */
    private function await(
        Channel $inbox,
        ResolvingCoroutineApi $api,
        string $host,
        HostAddresses $name,
        float $connectTimeout,
    ): bool {
        $startedAt = $this->clock->now();
        $knownFrom = $name->knownFrom;
        $since = $name->nextRequest();
        $secondFamilyDeadline = null;
        $name->forgetOutdated($startedAt, fn(int $family): bool => $this->canRepeat($name, $family, $connectTimeout));

        while (($unanswered = $name->unanswered($knownFrom, $since, $this->clock->now())) !== []) {
            if (!$this->askUnanswered($api, $host, $name, $unanswered, $since, $connectTimeout)) {
                return false;
            }

            // Ответ мог прийти сразу.
            $wakeIn = [];

            foreach ($name->unanswered($knownFrom, $since, $this->clock->now()) as $family) {
                if ($name->isAsked($family)) {
                    $wakeIn[] = $this->retryIn($name, $family, $since, $connectTimeout);
                }
            }

            if ($wakeIn === []) {
                continue;
            }

            $now = $this->clock->now();
            $only = $name->onlyFamily();
            $deadline = INF;

            // Известный адрес берут, когда DNS молчит уже половину срока, считая и ожидание тех, кто пришёл раньше. Но
            // не дольше MAX_SILENCE: срок бывает и .inf.
            // Просто незавершённого запроса мало: ответ может прийти через мгновение, и после смены адреса
            // подключения ушли бы на прежний сервер. По той же причине дают ответить и запросу, который только что
            // отправлен: DNS молчал раньше, а сейчас мог ожить.
            $grace = min(self::GRACE, $connectTimeout / 4.0);

            if ($only !== null) {
                $deadline = max(
                    ($name->silentSince ?? $startedAt) + min(self::MAX_SILENCE, $connectTimeout / 2.0),
                    $now - $name->sinceAsked($only, $now) + $grace,
                );
            } elseif ($name->foundSince($knownFrom)) {
                $deadline = $secondFamilyDeadline ??= $now + $grace;
            }

            if ($deadline <= $now) {
                if ($only !== null) {
                    $name->silentSince ??= $startedAt;
                }

                return true;
            }

            if (
                $inbox->pop(ChannelSlots::popTimeout(min($deadline - $now, ...$wakeIn))) === false
                && $inbox->errCode === SWOOLE_CHANNEL_CANCELED
            ) {
                throw HostNotResolvedException::interrupted($host);
            }
        }

        return true;
    }

    /**
     * Спрашивает про семейства, запроса о которых в пути нет, и повторяет те, что слишком долго без ответа.
     *
     * @param list<int> $families
     *
     * @return bool false — спросить некому
     */
    private function askUnanswered(
        ResolvingCoroutineApi $api,
        string $host,
        HostAddresses $name,
        array $families,
        int $since,
        float $connectTimeout,
    ): bool {
        $retryIn = [];

        // До первого запроса и сразу для обоих семейств: ответ про одно может прийти раньше, чем подойдёт время
        // другого, и повторять запрос про другое будет уже не нужно — а потерян был и он.
        foreach ($families as $family) {
            if ($name->isAsked($family)) {
                $retryIn[$family] = $this->retryIn($name, $family, $since, $connectTimeout);
            }
        }

        $isTimeToRetry = $retryIn !== [] && min($retryIn) <= 0.0;

        foreach ($families as $family) {
            // Пределы — только для повторов: без запроса в пути имя ушло бы в libpq, а она остановила бы воркер.
            // Хватает ли потоков, решено выше для обоих семейств сразу: повторы про них уходят вместе.
            if (!isset($retryIn[$family])) {
                if (!$this->ask($api, $host, $name, $family)) {
                    return false;
                }
            } elseif (
                $isTimeToRetry
                && $retryIn[$family] < INF
                && $name->pendingCount($family) < self::maxPending($name, $connectTimeout)
            ) {
                $this->ask($api, $host, $name, $family);
            }
        }

        return true;
    }

    /**
     * @param array<int, int> $knownFrom
     *
     * @return list<string>
     *
     * @throws HostNotResolvedException
     */
    private function choose(string $host, HostAddresses $name, array $knownFrom, bool $asked): array
    {
        $only = $name->onlyFamily();
        $found = $name->foundSince($knownFrom);

        // DNS только что ответил: неполный список возьмёт libpq сама. Пока он молчит, хорош и такой.
        if ($only !== null && !($found && self::isIncomplete($name->known[$only]))) {
            return self::unique($name->known[$only]);
        }

        if ($found || !$asked) {
            return [];
        }

        throw $name->anyFailed()
            ? HostNotResolvedException::dnsFailed($host)
            : HostNotResolvedException::noAddress($host);
    }
}
