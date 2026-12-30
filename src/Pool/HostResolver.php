<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Pool;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use SwooleDoctrinePool\Coroutine\CoroutineApi;
use SwooleDoctrinePool\Coroutine\ResolvingCoroutineApi;
use SwooleDoctrinePool\Event\EventEmitter;
use SwooleDoctrinePool\Exception\HostNotResolvedException;

use function filter_var;
use function in_array;
use function spl_object_id;
use function strpbrk;

use const FILTER_VALIDATE_IP;
use const INF;

/**
 * Разбирает имя сервера до подключения, чтобы молчащий DNS держал подключения к этому имени, а не весь воркер. Один
 * на воркер: помнит последние адреса и отдаёт их, пока DNS недоступен.
 *
 * Swoole спрашивает адреса IPv4 и IPv6 только порознь, libpq — вместе. Результат заведомо тот же, только если у одного
 * из семейств адресов нет. Иначе по раздельным ответам не узнать, какие из них взяла бы libpq: это решают /etc/hosts,
 * search и gai.conf, и догадка увела бы подключение на чужой сервер. Такое имя, как только DNS ответил, разбирает она
 * сама.
 */
final class HostResolver
{
    /** Сколько ждать ответа про второе семейство, когда адреса первого уже есть (Resolution Delay из RFC 8305). */
    private const float SECOND_FAMILY_DELAY = 0.05;

    /**
     * Запросов на имя и семейство одновременно. Одного мало: при потерянном ответе libc повторяет запрос через секунды.
     * Без предела молчащий DNS занял бы все потоки, на которых Swoole работает и с файлами.
     */
    private const int MAX_PENDING = 3;

    /** @var array<string, HostAddresses> */
    private array $names = [];

    public function __construct(
        private readonly CoroutineApi $api,
        private readonly Clock $clock,
        private readonly EventEmitter $events,
    ) {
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
        $family = $name->onlyFamily();

        // Ждать DNS ещё раз незачем. Одного незавершённого запроса для этого мало: ответ может прийти через мгновение,
        // и после смены адреса подключения ушли бы на прежний сервер.
        if ($family !== null && $name->silent && $name->pending[$family] > 0) {
            return $name->known[$family];
        }

        $since = $name->answered;
        $inbox = new Channel(1);
        $name->waiting[spl_object_id($inbox)] = $inbox;

        try {
            foreach ([HostAddresses::V4, HostAddresses::V6] as $asked) {
                if ($name->pending[$asked] < ($family === null ? self::MAX_PENDING : 1)) {
                    $this->ask($api, $host, $name, $asked);
                }
            }

            $this->await($inbox, $host, $name, $since, $this->clock->now() + $connectTimeout / 2.0);
        } finally {
            unset($name->waiting[spl_object_id($inbox)]);
        }

        return $this->choose($host, $name, $since);
    }

    /** Сокеты (/ и @) и список хостов (,) — синтаксис libpq; двоеточие бывает только в адресе IPv6. */
    private static function isName(string $host): bool
    {
        return $host !== ''
            && !in_array($host[0], ['/', '@'], true)
            && strpbrk($host, ',:') === false
            && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    private function ask(ResolvingCoroutineApi $api, string $host, HostAddresses $name, int $family): void
    {
        $name->pending[$family]++;
        $started = false;

        try {
            $started = Coroutine::create(function () use ($api, $host, $name, $family): void {
                $addresses = $api->resolveHost($host, $family);
                $name->answer($family, $addresses);

                if ($addresses === null && $name->onlyFamily() === $family) {
                    $this->events->logger()->warning(
                        'swoole_pool: DNS не ответил на запрос имени {host}, берём последний известный адрес',
                        ['host' => $host, 'addresses' => $name->known[$family]],
                    );
                }
            }) !== false;
        } finally {
            // Достигнут max_coroutine: спросить некому. Swoole сообщает об этом предупреждением, а обработчик ошибок
            // приложения может сделать из него исключение.
            if (!$started) {
                $name->answer($family, null);
            }
        }
    }

    /**
     * @param array<int, int> $since
     *
     * @throws HostNotResolvedException ожидание прервано: продолжать нельзя и с известным адресом, срок уже вышел
     */
    private function await(Channel $inbox, string $host, HostAddresses $name, array $since, float $half): void
    {
        $secondFamilyDeadline = null;

        while (!$name->completeSince($since)) {
            $now = $this->clock->now();
            $only = $name->onlyFamily() !== null;
            $found = $name->foundSince($since);

            if ($found) {
                $secondFamilyDeadline ??= $now + self::SECOND_FAMILY_DELAY;
                $deadline = $only ? $now : $secondFamilyDeadline;
            } else {
                $deadline = $only ? $half : INF;
            }

            if ($deadline <= $now) {
                $name->silent = !$found;

                return;
            }

            if (
                $inbox->pop(ChannelSlots::popTimeout($deadline - $now)) === false
                && $inbox->errCode === SWOOLE_CHANNEL_CANCELED
            ) {
                throw HostNotResolvedException::interrupted($host);
            }
        }
    }

    /**
     * @param array<int, int> $since
     *
     * @return list<string>
     *
     * @throws HostNotResolvedException
     */
    private function choose(string $host, HostAddresses $name, array $since): array
    {
        $only = $name->onlyFamily();

        if ($only !== null) {
            return $name->known[$only];
        }

        if ($name->foundSince($since)) {
            return [];
        }

        throw $name->anyFailed()
            ? HostNotResolvedException::dnsFailed($host)
            : HostNotResolvedException::noAddress($host);
    }
}
