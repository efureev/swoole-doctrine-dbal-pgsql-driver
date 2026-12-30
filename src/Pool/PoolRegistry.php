<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Pool;

use Closure;
use Doctrine\DBAL\Driver as DoctrineDriver;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use SwooleDoctrinePool\Config\PoolConfig;
use SwooleDoctrinePool\Coroutine\CancellableCoroutineApi;
use SwooleDoctrinePool\Coroutine\CoroutineApi;
use SwooleDoctrinePool\Coroutine\SwooleCoroutineApi;
use SwooleDoctrinePool\Event\EventEmitter;
use SwooleDoctrinePool\Lease\LeaseBinder;
use Throwable;

use function array_count_values;
use function array_filter;
use function array_map;
use function count;
use function getmypid;
use function max;
use function spl_object_id;
use function sprintf;
use function substr;

/**
 * Пулы одного воркера, по одному на DSN. Один экземпляр на процесс (в SWOOLE_THREAD — на поток:
 * объекты PHP между потоками не разделяются, так что изоляция получается сама собой).
 */
final class PoolRegistry
{
    /** @var array<string, Pool> hash => pool */
    private array $pools = [];
    private ?int $pid = null;
    private ?DoctrineDriver $innerDriver = null;
    private bool $hookWarned = false;
    private bool $cancelWarned = false;
    /** @var array<string, true> */
    private array $configWarned = [];
    private readonly CoroutineApi $api;
    private readonly Clock $clock;
    private readonly EventEmitter $events;
    private readonly LeaseBinder $binder;
    private readonly HostResolver $hosts;
    /** @var Closure(int): Slots */
    private readonly Closure $slotsFactory;

    /** @param ?Closure(int): Slots $slotsFactory подмена семафора в тестах */
    public function __construct(
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        ?CoroutineApi $api = null,
        ?Clock $clock = null,
        ?Closure $slotsFactory = null,
    ) {
        $this->api = $api ?? SwooleCoroutineApi::create();
        $this->clock = $clock ?? new MonotonicClock();
        $this->events = new EventEmitter($dispatcher, $logger);
        $this->binder = new LeaseBinder($this->api);
        $this->hosts = new HostResolver($this->api, $this->clock, $this->events);
        $this->slotsFactory = $slotsFactory ?? static fn(int $size): Slots => new ChannelSlots($size);
    }

    public function api(): CoroutineApi
    {
        return $this->api;
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    public function events(): EventEmitter
    {
        return $this->events;
    }

    public function binder(): LeaseBinder
    {
        return $this->binder;
    }

    public function hosts(): HostResolver
    {
        return $this->hosts;
    }

    /**
     * Драйвер, через который открываются физические соединения (обычно pdo_pgsql DBAL). Запоминает
     * первый, чтобы прогрев мог создать пул по параметрам соединения без доступа к его драйверу.
     */
    public function rememberInnerDriver(DoctrineDriver $driver): void
    {
        $this->innerDriver ??= $driver;
    }

    public function innerDriver(): ?DoctrineDriver
    {
        return $this->innerDriver;
    }

    /**
     * Пул для ключа; создаётся лениво при первом обращении из корутины. Пул, унаследованный от
     * родительского процесса (создан до fork), выбрасывается: его сокеты разделены с родителем.
     */
    public function poolFor(PoolKey $key, PoolConfig $config, ConnectionFactory $factory): Pool
    {
        $this->guardProcess();

        $existing = $this->existingPool($key, $config);

        if ($existing !== null) {
            return $existing;
        }

        $this->warnIfHookDisabled();
        $this->warnIfConnectsCannotBeCancelled();

        // Логгер предупреждений мог уступить управление, и первый запрос другой корутины за это время создал пул на
        // тот же DSN: второй остался бы сиротой — вне closeAll(), со своим таймером и соединениями сверх size.
        $existing = $this->existingPool($key, $config);

        if ($existing !== null) {
            return $existing;
        }

        // Предупреждение о разных настройках относилось к прежнему пулу: у нового «действующие» — уже свои.
        unset($this->configWarned[$key->hash]);
        $pool = $this->pools[$key->hash] = new Pool(
            $key,
            $config,
            $factory,
            ($this->slotsFactory)($config->size),
            $this->api,
            $this->clock,
            $this->events,
            start: false,
        );
        // Уже из реестра: слушатель PoolCreated тоже может уступить управление.
        $pool->start();

        return $pool;
    }

    /**
     * Живой пул на этот DSN или null — и тогда до первой уступки управления место в реестре свободно (или занято
     * закрытым пулом).
     */
    private function existingPool(PoolKey $key, PoolConfig $config): ?Pool
    {
        // Логгер предупреждения может уступить управление: за это время пул могут закрыть, а другая корутина —
        // положить на его место новый. Тогда смотрим заново, иначе вызывающий затёр бы этот новый своим.
        while (($pool = $this->pools[$key->hash] ?? null) !== null && !$pool->isClosed()) {
            $this->warnIfConfigDiffers($pool, $config);

            if (self::stillOpen($pool) !== null) {
                return $pool;
            }
        }

        return null;
    }

    private static function stillOpen(Pool $pool): ?Pool
    {
        return $pool->isClosed() ? null : $pool;
    }

    public function get(string $hash): ?Pool
    {
        $this->guardProcess();

        return $this->livePools()[$hash] ?? null;
    }

    /** @return array<string, Pool> */
    public function all(): array
    {
        $this->guardProcess();

        return $this->livePools();
    }

    /** @return array<string, PoolStats> label => stats */
    public function stats(): array
    {
        $this->guardProcess();

        $stats = [];

        $pools = $this->livePools();
        $sharing = array_count_values(array_map(static fn(Pool $pool): string => $pool->key->label, $pools));

        foreach ($pools as $pool) {
            $label = $pool->key->label;

            // Метку делят пулы, отличающиеся только hostaddr, TLS-параметрами или driverOptions. Хеш получает каждый:
            // иначе голая метка доставалась бы созданному первым, и после пересоздания ряды метрик менялись бы местами.
            if ($sharing[$label] > 1) {
                $label .= '#' . substr($pool->key->hash, 0, 8);
                $stats[$label] = $pool->stats()->withLabel($label);

                continue;
            }

            $stats[$label] = $pool->stats();
        }

        return $stats;
    }

    public function warmUpAll(): void
    {
        $this->guardProcess();

        foreach ($this->pools as $pool) {
            $pool->warmUp();
        }
    }

    /**
     * Воркер уходит, но запросы ещё в полёте (worker_exit при reload_async): таймеры сняты,
     * простаивающие закрыты, занятые закроются при возврате. Идемпотентно.
     */
    public function drainAll(): void
    {
        $this->guardProcess();

        foreach ($this->pools as $pool) {
            $pool->drain();
        }
    }

    /**
     * Идемпотентно; гасит таймеры обслуживания — иначе воркер ждёт max_wait_time на reload. Lease вызывающей
     * корутины в пулах этого реестра возвращаются первыми (открытая транзакция откатывается): пока она ждёт в
     * close(), вернуть их некому. drainTimeout — общий срок на все пулы.
     */
    public function closeAll(float $drainTimeout = 5.0): void
    {
        $this->guardProcess();

        // Все свои — до первого ожидания: lease в пуле, до которого очередь ещё не дошла, держал бы то, чего ждут в
        // уже закрываемом (блокировку строки, например).
        foreach ($this->pools as $hash => $pool) {
            $this->releaseOwnLease($hash, $pool);
        }

        $deadline = $this->clock->now() + $drainTimeout;
        $failure = null;
        // Сами пулы, а не их id: освобождённый объект отдал бы свой id новому пулу, и тот сошёл бы за закрытый.
        /** @var array<int, Pool> $seen */
        $seen = [];

        // close() уступает управление, и другая корутина за это время может создать в реестре новый пул — в том
        // числе на месте закрытого, под тем же DSN: его тоже нужно закрыть, иначе живой таймер обслуживания не даст
        // завершиться процессу. Новые круги — только в пределах срока; после него — один проход без ожидания.
        do {
            $pending = $this->closeUnseen($seen, $deadline, $failure);
        } while ($pending && $this->clock->now() < $deadline);

        if ($pending) {
            $this->closeUnseen($seen, $deadline, $failure);
        }

        // Пул, который ещё закрывается в другой корутине, остаётся: poolFor() отдаст его (acquire откажет
        // PoolClosedException), а не создаст на тот же DSN второй сверх size.
        $this->pools = array_filter($this->pools, static fn(Pool $pool): bool => !$pool->isClosed());

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function releaseOwnLease(string $hash, Pool $pool): void
    {
        $lease = $this->binder->current($hash);

        if ($lease !== null && $lease->isFor($pool)) {
            $lease->release();
        }
    }

    /**
     * @param array<int, Pool> $seen
     * @return bool были ли незакрытые этим closeAll() пулы
     */
    private function closeUnseen(array &$seen, float $deadline, ?Throwable &$failure): bool
    {
        $pending = array_filter($this->pools, static fn(Pool $pool): bool => !isset($seen[spl_object_id($pool)]));

        foreach ($pending as $hash => $pool) {
            $seen[spl_object_id($pool)] = $pool;
            $this->releaseOwnLease($hash, $pool);

            // Прерванное ожидание (Coroutine::cancel($cid, true)) просило не ждать, но таймеры остальных пулов и
            // ждущие в них acquire() оставлять нельзя: они закрываются без ожидания.
            try {
                $pool->close($failure === null ? max(0.0, $deadline - $this->clock->now()) : 0.0);
            } catch (Throwable $e) {
                if ($failure !== null) {
                    $this->events->logger()->error('swoole_pool: закрытие пула не удалось', [
                        'pool' => $pool->key->label,
                        'exception' => $e,
                    ]);
                }

                $failure ??= $e;
            }
        }

        return $pending !== [];
    }

    /** Освобождает lease текущей корутины во всех пулах. Вне корутины — 0. */
    public function releaseCurrentCoroutine(): int
    {
        return $this->binder->releaseAll();
    }

    public function count(): int
    {
        $this->guardProcess();

        return count($this->livePools());
    }

    /**
     * Без закрытых: closeAll() оставляет пул, который ещё закрывается в другой корутине, и тот, закрывшись, лежит в
     * реестре до следующего poolFor() или closeAll().
     *
     * @return array<string, Pool>
     */
    private function livePools(): array
    {
        return array_filter($this->pools, static fn(Pool $pool): bool => !$pool->isClosed());
    }

    /**
     * Без хука pdo_pgsql PDO блокирует процесс на время запроса. В консоли и в master это допустимо —
     * там одна корутина; в HTTP-воркере это потеря конкурентности, а не данных, поэтому warning,
     * а не отказ: иначе первая же консольная команда падала бы.
     */
    private function warnIfHookDisabled(): void
    {
        if ($this->hookWarned || !$this->api->inCoroutine() || $this->api->pdoHookEnabled()) {
            return;
        }

        $this->hookWarned = true;
        $this->events->logger()->warning(
            'swoole_pool: SWOOLE_HOOK_PDO_PGSQL не включён — PDO блокирует процесс на время каждого запроса '
            . 'и подключения, connect_timeout не действует. '
            . 'Для HTTP-воркера добавьте SWOOLE_HOOK_PDO_PGSQL (входит в SWOOLE_HOOK_ALL) в hook_flags; '
            . 'Swoole должен быть собран с --enable-swoole-pgsql.',
        );
    }

    /**
     * Ключ пула — адрес и учётка: DBAL-соединения на один DSN делят один пул, а значит и настройки того, что
     * создало его первым. Иное было бы не видно до первого инцидента — например, connect_timeout 5 вместо 0.5.
     */
    private function warnIfConfigDiffers(Pool $pool, PoolConfig $config): void
    {
        if (
            $pool->config === $config
            || isset($this->configWarned[$pool->key->hash])
            || $pool->config->toArray() === $config->toArray()
        ) {
            return;
        }

        $this->configWarned[$pool->key->hash] = true;
        $this->events->logger()->warning(
            'swoole_pool: соединения на один DSN заданы с разными настройками пула, действуют настройки первого',
            ['pool' => $pool->key->label, 'used' => $pool->config->toArray(), 'ignored' => $config->toArray()],
        );
    }

    /** Свой CoroutineApi (например, обёртка для трассировки) без cancel() срок подключения не держит. */
    private function warnIfConnectsCannotBeCancelled(): void
    {
        if ($this->cancelWarned || !$this->api->inCoroutine() || $this->api instanceof CancellableCoroutineApi) {
            return;
        }

        $this->cancelWarned = true;
        $this->events->logger()->warning(sprintf(
            'swoole_pool: %s не реализует %s — connect_timeout не действует, зависший коннект ждёт без срока.',
            $this->api::class,
            CancellableCoroutineApi::class,
        ));
    }

    private function guardProcess(): void
    {
        $pid = getmypid();

        if ($this->pid === null) {
            $this->pid = $pid;

            return;
        }

        if ($this->pid === $pid) {
            return;
        }

        $parent = $this->pid;
        $inherited = count($this->pools);
        // Без close(): ROLLBACK и DISCARD ALL ушли бы в сессию родителя. Освобождённые PDO её всё равно завершат
        // (libpq шлёт Terminate) — отсюда warning.
        $this->pools = [];
        $this->hosts->reset();
        $this->pid = $pid;
        // Предупреждения родителя ушли в его лог, а хуки у воркера свои.
        $this->hookWarned = false;
        $this->cancelWarned = false;
        $this->configWarned = [];

        // После сброса: логгер может уступить управление, и пул, созданный за это время другой корутиной, этот сброс
        // выбросил бы.
        if ($inherited > 0) {
            $this->events->logger()->warning(
                'swoole_pool: пулы созданы в процессе {parent}, а используются в {pid} — унаследованные после fork '
                . 'соединения отброшены. Не обращайтесь к БД до старта воркера.',
                ['parent' => $parent, 'pid' => $pid, 'pools' => $inherited],
            );
        }
    }
}
