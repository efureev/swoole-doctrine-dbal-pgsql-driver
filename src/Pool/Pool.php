<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Pool;

use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use PDOException;
use SwooleDoctrinePool\Config\PoolConfig;
use SwooleDoctrinePool\Config\ResetPolicy;
use SwooleDoctrinePool\Coroutine\CancellableCoroutineApi;
use SwooleDoctrinePool\Coroutine\CoroutineApi;
use SwooleDoctrinePool\Event\AcquireTimedOut;
use SwooleDoctrinePool\Event\ConnectionClosed;
use SwooleDoctrinePool\Event\ConnectionOpened;
use SwooleDoctrinePool\Event\ConnectTimedOut;
use SwooleDoctrinePool\Event\EventEmitter;
use SwooleDoctrinePool\Event\LeaseAcquired;
use SwooleDoctrinePool\Event\LeaseReleased;
use SwooleDoctrinePool\Event\PoolClosed;
use SwooleDoctrinePool\Event\PoolCreated;
use SwooleDoctrinePool\Event\RolledBackOnRelease;
use SwooleDoctrinePool\Exception\AcquireTimeoutException;
use SwooleDoctrinePool\Exception\ConnectTimeoutException;
use SwooleDoctrinePool\Exception\HostNotResolvedException;
use SwooleDoctrinePool\Exception\PoolClosedException;
use Throwable;

use function array_pop;
use function array_shift;
use function array_values;
use function count;
use function is_finite;

/**
 * Пул физических соединений одного DSN в одном воркере.
 *
 * Учёт: slots (токены = право держать соединение: inUse + connecting) + idle (LIFO-стек PHP-массива).
 * Простаивающее соединение токена не держит — токен возвращается вместе с ним в idle, и именно это
 * будит ожидающих acquire. Инварианты: inUse + connecting + available == size;
 * idle + inUse + connecting <= size. Ни одна операция не зависит от GC и не дренирует idle через
 * канал — терять соединения негде.
 */
final class Pool
{
    /** @var list<PhysicalConnection> вершина стека — последний элемент */
    private array $idle = [];
    private int $inUse = 0;
    private int $connecting = 0;
    private int $nextId = 1;
    private bool $draining = false;
    private bool $started = false;
    private bool $closing = false;
    private ?int $closingCid = null;
    /**
     * Сколько токенов (из inUse и connecting) корутина держит, пока сама находится в коде пула: в проверке,
     * открытии, закрытии или сбросе соединения. Если слушатель события из этих окон вызовет close(), ждать их
     * бессмысленно — они вернутся, только когда close() закончится.
     *
     * @var array<int, int>
     */
    private array $heldInside = [];
    private bool $deadlineUnarmedWarned = false;
    private bool $closed = false;
    private bool $maintaining = false;
    private ?int $timerId = null;
    private ?string $serverVersion = null;

    private int $createdTotal = 0;
    private int $closedTotal = 0;
    private int $acquiredTotal = 0;
    private int $acquireTimeoutsTotal = 0;
    private int $connectTimeoutsTotal = 0;
    private int $rollbacksOnReleaseTotal = 0;
    private int $validationFailuresTotal = 0;

    public function __construct(
        public readonly PoolKey $key,
        public readonly PoolConfig $config,
        private readonly ConnectionFactory $factory,
        private readonly Slots $slots,
        private readonly CoroutineApi $api,
        private readonly Clock $clock,
        private readonly EventEmitter $events,
        bool $start = true,
    ) {
        if ($start) {
            $this->start();
        }
    }

    /**
     * Объявляет пул (PoolCreated) и запускает обслуживание. Реестр зовёт это уже после регистрации пула: слушатель
     * может уступить управление, и первый запрос другой корутины должен застать пул в реестре, а не создать второй.
     *
     * @internal
     */
    public function start(): void
    {
        if ($this->started) {
            return;
        }

        $this->started = true;
        $this->events->emit(fn(): PoolCreated => new PoolCreated($this->key->label, $this->config));

        // Таймер только по явной настройке: живой таймер не даёт завершиться консольной команде,
        // демону и воркеру при reload_async — без него простаивающие закрываются лениво при release.
        if ($this->config->maintenanceInterval > 0.0 && !$this->closing && !$this->draining) {
            $this->timerId = $this->api->tick($this->config->maintenanceInterval, $this->maintain(...));
        }
    }

    /**
     * @throws AcquireTimeoutException
     * @throws ConnectTimeoutException
     * @throws PoolClosedException
     * @throws \Doctrine\DBAL\Driver\Exception при ошибке подключения
     */
    public function acquire(): PhysicalConnection
    {
        if ($this->closed || $this->closing) {
            throw PoolClosedException::forPool($this->key->label);
        }

        $startedAt = $this->clock->now();

        $result = $this->slots->acquire($this->config->acquireTimeout);

        if ($result === SlotResult::Closed) {
            throw PoolClosedException::forPool($this->key->label);
        }

        if ($result === SlotResult::TimedOut) {
            $waited = $this->clock->now() - $startedAt;
            $this->acquireTimeoutsTotal++;
            $this->events->emit(fn(): AcquireTimedOut => new AcquireTimedOut(
                $this->key->label,
                $this->api->cid(),
                $waited,
                $this->stats(),
            ));

            throw AcquireTimeoutException::afterWaiting(
                $this->key->label,
                $waited,
                $this->config->size,
                $this->slots->waiting(),
            );
        }

        // Токен на руках: с этого места любой выход, кроме return, обязан вернуть его через destroy()/release().
        $this->refuseIfClosing();

        while (($connection = array_pop($this->idle)) !== null) {
            $now = $this->clock->now();
            $reason = $connection->expiredReason($this->config, $now);

            if ($reason !== null) {
                $this->destroyHeld($connection, $reason);
                continue;
            }

            try {
                $valid = $this->validate($connection, $now);
            } catch (Throwable $e) {
                $this->validationFailuresTotal++;
                $this->destroy($connection, CloseReason::ValidationFailed);

                throw $e;
            }

            if (!$valid) {
                $this->destroyHeld($connection, CloseReason::ValidationFailed);
                continue;
            }

            return $this->handOut($connection, $startedAt, fromIdle: true);
        }

        // Проверка простаивающих могла уступить управление, и за это время начался close().
        $this->refuseIfClosing();

        return $this->handOut($this->open(), $startedAt, fromIdle: false);
    }

    /**
     * Никогда не бросает: любая ошибка на пути возврата заканчивается уничтожением соединения.
     * ROLLBACK незавершённой транзакции выполняется всегда — пул ничего не коммитит за приложение.
     */
    public function release(PhysicalConnection $connection, bool $broken, bool $viaDefer = false): void
    {
        $heldSince = $connection->lastReleasedAt;
        // До решения судьбы соединение числится занятым: ROLLBACK и DISCARD ALL уступают управление, и close()
        // должен его дождаться, а не закрыть пул у него за спиной.
        $cid = $this->api->cid();
        $this->enterHeld($cid);
        [$reason, $rolledBack] = $this->prepareForIdle($connection, $broken, $viaDefer);
        $this->leaveHeld($cid);
        $this->inUse--;

        if ($reason !== null) {
            $this->destroy($connection, $reason);

            return;
        }

        $now = $this->clock->now();
        $connection->lastReleasedAt = $now;
        $this->idle[] = $connection;
        $this->slots->release();
        $this->sweepIdle($now);

        $this->events->emit(fn(): LeaseReleased => new LeaseReleased(
            $this->key->label,
            $cid,
            $connection->id,
            $now - $heldSince,
            $rolledBack,
            $viaDefer,
        ));
    }

    /**
     * Обслуживание по таймеру: закрыть простаивающие сверх min_idle и пережившие max_lifetime,
     * дотянуть до min_idle. Из idle сначала вырезается, потом закрывается — двойная выдача невозможна.
     */
    public function maintain(): void
    {
        if ($this->maintaining || $this->draining || $this->closing || $this->closed) {
            return;
        }

        $this->maintaining = true;

        try {
            $now = $this->clock->now();
            $toClose = [];
            $keep = count($this->idle);

            foreach ($this->idle as $index => $connection) {
                $reason = $connection->expiredReason($this->config, $now);

                if (
                    $reason === null
                    && $this->config->idleTimeout !== null
                    && $keep > $this->config->minIdle
                    && $connection->idleFor($now) >= $this->config->idleTimeout
                ) {
                    $reason = CloseReason::IdleTimeout;
                }

                if ($reason !== null) {
                    $toClose[$index] = $reason;
                    $keep--;
                }
            }

            // Сначала из idle, потом закрывать: слушатель ConnectionClosed может уступить управление, и acquire()
            // другой корутины не должен застать в стеке ни закрываемое соединение, ни дыру в индексах.
            $closing = [];

            foreach ($toClose as $index => $reason) {
                $closing[] = [$this->idle[$index], $reason];
                unset($this->idle[$index]);
            }

            $this->idle = array_values($this->idle);

            // Сокеты — сразу все: пока слушатель уступает управление, другая корутина может открыть новое
            // соединение на освободившееся место, и физических не должно стать больше size.
            foreach ($closing as [$connection]) {
                $connection->close();
            }

            foreach ($closing as [$connection, $reason]) {
                $this->destroy($connection, $reason, releaseSlot: false);
            }

            $this->warmUp();
        } finally {
            $this->maintaining = false;
        }
    }

    /** Открывает соединения до min_idle, не превышая size и не ожидая занятых слотов. */
    public function warmUp(): void
    {
        while (count($this->idle) + $this->inUse + $this->connecting < $this->config->minIdle) {
            // На каждом шаге: возврат слота в конце предыдущего будит ждущую корутину, а та может начать close() или
            // drain().
            if ($this->draining || $this->closing || $this->closed || !$this->slots->tryAcquire()) {
                return;
            }

            try {
                $connection = $this->open();
            } catch (Throwable $e) {
                $this->events->logger()->warning('swoole_pool: прогрев пула не удался', [
                    'pool' => $this->key->label,
                    'exception' => $e,
                ]);

                return;
            }

            if ($this->isClosing()) {
                $this->destroy($connection, CloseReason::PoolClosed);

                return;
            }

            if ($this->isDraining()) {
                $this->destroy($connection, CloseReason::Drained);

                return;
            }

            $connection->lastReleasedAt = $this->clock->now();
            $this->idle[] = $connection;
            $this->slots->release();
        }
    }

    /**
     * Воркер уходит (worker_exit при reload_async): таймер снят, простаивающие закрыты, возвращаемые
     * соединения закрываются вместо возврата в idle — но запросы в полёте продолжают получать
     * соединения. Полное закрытие с отказом новым acquire — close() на worker_stop.
     */
    public function drain(): void
    {
        if ($this->draining || $this->closing || $this->closed) {
            return;
        }

        $this->draining = true;
        $this->stopTimer();

        while (($connection = array_pop($this->idle)) !== null) {
            $this->destroy($connection, CloseReason::Drained, releaseSlot: false);
        }
    }

    public function isDraining(): bool
    {
        return $this->draining;
    }

    /**
     * Закрывает простаивающие сразу, занятые — как только их вернут (release видит closing),
     * ждёт возврата до drainTimeout, затем будит ожидающих acquire ошибкой PoolClosed. Идемпотентно.
     * Lease вызывающей корутины пул не видит и ждёт его, как чужой: PoolRegistry::closeAll() их сначала возвращает.
     */
    public function close(float $drainTimeout = 5.0): void
    {
        if ($this->closed) {
            return;
        }

        $cid = $this->api->cid();

        if ($this->isClosing()) {
            $this->awaitClose($cid, $drainTimeout);

            return;
        }

        $this->closing = true;
        $this->closingCid = $cid;

        // Ожидание прерываемо (Coroutine::cancel($cid, true) бросает из sleep): закрытие всё равно доводится до
        // конца, иначе пул навсегда остался бы закрывающимся, а следующие close() только ждали бы его.
        try {
            $this->stopTimer();

            while (($connection = array_pop($this->idle)) !== null) {
                $this->destroy($connection, CloseReason::PoolClosed, releaseSlot: false);
            }

            $deadline = $this->clock->now() + $drainTimeout;

            // Вне корутины ждать нечего: пока процесс спит в usleep, ни одна корутина соединение не вернёт.
            while (
                !$this->isClosed()
                && $this->api->inCoroutine()
                && $this->heldElsewhere($cid) > 0
                && $this->clock->now() < $deadline
            ) {
                $this->api->sleep(0.05);
            }
        } finally {
            $this->finishClose($cid);
        }
    }

    /** Закрытие уже начато: второй PoolClosed не нужен, вызывающий дожидается закрытого пула — если есть чем и кого. */
    private function awaitClose(int $cid, float $drainTimeout): void
    {
        // Та же корутина (слушатель внутри первого close()) ждала бы сама себя, а корутина, чей токен первый close()
        // ждёт (слушатель внутри пула), — взаимно с ним.
        if ($cid === $this->closingCid || ($this->heldInside[$cid] ?? 0) > 0) {
            return;
        }

        // Вне корутины, пока ждём, не продолжится ни одна корутина — и первый закрывающий тоже: доводим за него, и
        // токены, что он держит внутри пула, остаются его.
        if (!$this->api->inCoroutine()) {
            $this->finishClose($this->closingCid ?? $cid);

            return;
        }

        $deadline = $this->clock->now() + $drainTimeout;

        // Срок второго закрывающего тоже обязателен, как и его прерванное ожидание: первый мог застрять (drainTimeout
        // INF, зависший слушатель), а пул, так и не закрытый, реестр отдавал бы дальше, и каждый acquire() получал бы
        // PoolClosed.
        try {
            while (!$this->closed && $this->clock->now() < $deadline) {
                $this->api->sleep(0.05);
            }
        } finally {
            $this->finishClose($this->closingCid ?? $cid);
        }
    }

    private function finishClose(int $cid): void
    {
        if ($this->closed) {
            return;
        }

        // Сразу: слушатель ConnectionClosed ниже может снова позвать close().
        $this->closed = true;
        $this->stopTimer();

        while (($connection = array_pop($this->idle)) !== null) {
            $this->destroy($connection, CloseReason::PoolClosed, releaseSlot: false);
        }

        $this->slots->close();
        $heldByCloser = $this->heldInside[$cid] ?? 0;

        if ($this->heldElsewhere($cid) > 0) {
            $this->events->logger()->warning('swoole_pool: пул закрыт, пока соединения ещё на руках', [
                'pool' => $this->key->label,
                'in_use' => $this->inUse,
                'connecting' => $this->connecting,
                'held_by_closer' => $heldByCloser,
            ]);
        }

        $this->events->emit(fn(): PoolClosed => new PoolClosed($this->key->label, $this->stats()));
    }

    private function heldElsewhere(int $cid): int
    {
        return $this->inUse + $this->connecting - ($this->heldInside[$cid] ?? 0);
    }

    private function enterHeld(int $cid): void
    {
        $this->heldInside[$cid] = ($this->heldInside[$cid] ?? 0) + 1;
    }

    private function leaveHeld(int $cid): void
    {
        if (--$this->heldInside[$cid] === 0) {
            unset($this->heldInside[$cid]);
        }
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** Вызов метода, а не чтение поля: пока acquire() ждал слот или коннект, другая корутина могла начать close(). */
    private function isClosing(): bool
    {
        return $this->closing;
    }

    /**
     * Откат и сброс сессии перед возвратом в idle.
     *
     * @return array{?CloseReason, bool} причина закрыть соединение вместо возврата (null — вернуть) и был ли откат
     */
    private function prepareForIdle(PhysicalConnection $connection, bool $broken, bool $viaDefer): array
    {
        if ($broken || $connection->broken) {
            return [CloseReason::Broken, false];
        }

        $rolledBack = false;

        try {
            if ($connection->pdo()->inTransaction()) {
                $connection->pdo()->rollBack();
                $rolledBack = true;
                $this->rollbacksOnReleaseTotal++;
                $this->events->logger()->warning(
                    'swoole_pool: соединение возвращено с открытой транзакцией — выполнен ROLLBACK',
                    ['pool' => $this->key->label, 'connection' => $connection->id, 'cid' => $this->api->cid()],
                );
                $this->events->emit(fn(): RolledBackOnRelease => new RolledBackOnRelease(
                    $this->key->label,
                    $this->api->cid(),
                    $connection->id,
                    $viaDefer,
                ));
            }
        } catch (Throwable $e) {
            $this->events->logger()->error('swoole_pool: ROLLBACK при возврате соединения не удался', [
                'pool' => $this->key->label,
                'connection' => $connection->id,
                'exception' => $e,
            ]);

            return [CloseReason::RollbackFailed, $rolledBack];
        }

        $reason = $this->shutdownReason() ?? $connection->expiredReason($this->config, $this->clock->now());

        if ($reason !== null) {
            return [$reason, $rolledBack];
        }

        if ($this->config->resetOnRelease === ResetPolicy::Discard) {
            try {
                $connection->pdo()->exec('DISCARD ALL');
            } catch (Throwable $e) {
                $this->events->logger()->error('swoole_pool: DISCARD ALL при возврате соединения не удался', [
                    'pool' => $this->key->label,
                    'connection' => $connection->id,
                    'exception' => $e,
                ]);

                return [CloseReason::ResetFailed, $rolledBack];
            }
        }

        // DISCARD ALL уступал управление: за это время мог начаться close() или drain().
        return [$this->shutdownReason(), $rolledBack];
    }

    private function shutdownReason(): ?CloseReason
    {
        if ($this->isClosing()) {
            return CloseReason::PoolClosed;
        }

        return $this->isDraining() ? CloseReason::Drained : null;
    }

    /** @throws PoolClosedException возвращает взятый токен, если другая корутина уже начала close() */
    private function refuseIfClosing(): void
    {
        if ($this->isClosing()) {
            $this->slots->release();

            throw PoolClosedException::forPool($this->key->label);
        }
    }

    private function stopTimer(): void
    {
        if ($this->timerId !== null) {
            $this->api->clearTimer($this->timerId);
            $this->timerId = null;
        }
    }

    /**
     * Ленивая чистка со дна стека (там самые давно возвращённые): просроченные по max_lifetime/max_uses
     * закрываются всегда, простоявшие дольше idle_timeout — пока idle больше min_idle. Без таймера
     * в полной тишине ничего не закрывается — до первого возврата соединения.
     */
    private function sweepIdle(float $now): void
    {
        while (($oldest = $this->idle[0] ?? null) !== null) {
            $reason = $oldest->expiredReason($this->config, $now);

            if (
                $reason === null
                && $this->config->idleTimeout !== null
                && count($this->idle) > $this->config->minIdle
                && $oldest->idleFor($now) >= $this->config->idleTimeout
            ) {
                $reason = CloseReason::IdleTimeout;
            }

            if ($reason === null) {
                return;
            }

            array_shift($this->idle);
            $this->destroy($oldest, $reason, releaseSlot: false);
        }
    }

    public function serverVersion(): ?string
    {
        return $this->serverVersion;
    }

    public function stats(): PoolStats
    {
        return new PoolStats(
            label: $this->key->label,
            size: $this->config->size,
            idle: count($this->idle),
            inUse: $this->inUse,
            connecting: $this->connecting,
            waiting: $this->slots->waiting(),
            createdTotal: $this->createdTotal,
            closedTotal: $this->closedTotal,
            acquiredTotal: $this->acquiredTotal,
            acquireTimeoutsTotal: $this->acquireTimeoutsTotal,
            rollbacksOnReleaseTotal: $this->rollbacksOnReleaseTotal,
            validationFailuresTotal: $this->validationFailuresTotal,
            connectTimeoutsTotal: $this->connectTimeoutsTotal,
        );
    }

    /**
     * Открывает соединение на уже взятом токене; при любой ошибке токен возвращается.
     *
     * Свой срок у pdo_pgsql есть (PDO::ATTR_TIMEOUT), но в целых секундах и по умолчанию 30 с на каждый хост: столько
     * зависший Postgres/pgbouncer держал бы слот и не давал воркеру завершиться при рецикле. Срок пула держит таймер,
     * прерывающий ожидание корутины. Он периодический: если в момент срабатывания ожидание прервать нельзя (файловый
     * ввод-вывод в стороннем драйвере), попытка повторяется через тот же срок. Снимается таймер раньше, чем корутина
     * снова уступит планировщику, поэтому следующий её ввод-вывод он не прервёт. В срок входят и разбор имени
     * (HostResolver), и SET NAMES.
     *
     * Таймаутом считается отказ подключения (08006) или разбора имени после сработавшего cancel(). Ответ сервера может
     * прийти одновременно со сроком, а сторонний драйвер — возобновить ожидание: такая ошибка приходит с кодом сервера
     * или HY000 и остаётся своей.
     *
     * @throws ConnectTimeoutException
     * @throws \Doctrine\DBAL\Driver\Exception
     */
    private function open(): PhysicalConnection
    {
        $api = $this->api;
        $cid = $api->cid();
        $startedAt = $this->clock->now();
        $timerId = null;
        $cancelled = false;
        $this->connecting++;
        $this->enterHeld($cid);

        try {
            // Внутренний finally снимает таймер раньше внешнего catch: слушатели ConnectTimedOut делают свой
            // ввод-вывод, и периодический таймер не должен его прерывать.
            try {
                // Без срока (.inf) таймер не нужен вовсе.
                if (
                    $api instanceof CancellableCoroutineApi
                    && $api->inCoroutine()
                    && is_finite($this->config->connectTimeout)
                ) {
                    $timerId = $api->tick(
                        $this->config->connectTimeout,
                        static function () use ($api, $cid, &$cancelled): void {
                            // Отмена уже дошла. Драйвер, который после неё снова встаёт в ожидание, повторные отмены
                            // лишь гоняли бы туда и обратно.
                            if ($cancelled) {
                                return;
                            }

                            // Swoole переключается на прерванную корутину внутри cancel(), до его возврата:
                            // её catch должен застать флаг уже поднятым.
                            $cancelled = true;
                            $cancelled = $api->cancel($cid);
                        },
                    );

                    if ($timerId === null) {
                        $this->warnDeadlineUnarmed();
                    }
                }

                $connection = $this->factory->open($this->nextId++);
            } finally {
                if ($timerId !== null) {
                    $api->clearTimer($timerId);
                }
            }
        } catch (Throwable $e) {
            // До release(): возврат токена сразу переключает на ждущую его корутину, и её работа до следующей
            // уступки попала бы в это время.
            $waited = $this->clock->now() - $startedAt;
            $this->leaveHeld($cid);
            $this->connecting--;
            $this->slots->release();

            if (!$cancelled || !self::isConnectFailure($e)) {
                throw $e;
            }

            $this->connectTimeoutsTotal++;
            $this->events->emit(fn(): ConnectTimedOut => new ConnectTimedOut(
                $this->key->label,
                $cid,
                $waited,
                $this->stats(),
            ));

            throw ConnectTimeoutException::afterWaiting($this->key->label, $waited, $this->config->connectTimeout, $e);
        }

        $this->createdTotal++;
        $this->serverVersion ??= $connection->serverVersion;
        // Слушатель может уступить управление: до возврата соединение числится открывающимся, иначе токен на
        // это время выпал бы из учёта и close() его не дождался бы.
        $this->events->emit(fn(): ConnectionOpened => new ConnectionOpened(
            $this->key->label,
            $connection->id,
            $this->clock->now() - $connection->createdAt,
        ));
        $this->leaveHeld($cid);
        $this->connecting--;

        return $connection;
    }

    private static function isConnectFailure(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof HostNotResolvedException) {
                return true;
            }

            if ($current instanceof PDOException) {
                return ($current->errorInfo[0] ?? null) === '08006';
            }
        }

        return false;
    }

    /** @throws PoolClosedException пока шли проверка или коннект, другая корутина начала close() */
    private function handOut(PhysicalConnection $connection, float $startedAt, bool $fromIdle): PhysicalConnection
    {
        if ($this->isClosing()) {
            $this->destroy($connection, CloseReason::PoolClosed);

            throw PoolClosedException::forPool($this->key->label);
        }

        $connection->uses++;
        $this->inUse++;
        $this->acquiredTotal++;
        // lastReleasedAt переиспользуется как «взято в», чтобы LeaseReleased знал время удержания.
        $connection->lastReleasedAt = $this->clock->now();

        if (!$this->events->enabled()) {
            return $connection;
        }

        $cid = $this->api->cid();
        $this->enterHeld($cid);
        $this->events->emit(fn(): LeaseAcquired => new LeaseAcquired(
            $this->key->label,
            $cid,
            $connection->id,
            $connection->lastReleasedAt - $startedAt,
            $fromIdle,
        ));
        $this->leaveHeld($cid);

        // Слушатель закрыл пул: close() этого токена не ждал, и выдавать соединение закрытого пула нельзя.
        if ($this->closing) {
            $connection->uses--;
            $this->inUse--;
            $this->acquiredTotal--;
            $this->destroy($connection, CloseReason::PoolClosed);

            throw PoolClosedException::forPool($this->key->label);
        }

        return $connection;
    }

    /**
     * @throws PdoDriverException проверку прервало приложение
     *
     * @psalm-suppress InternalClass, InternalMethod Exception::new — то, чем пользуется сам DBAL
     */
    private function validate(PhysicalConnection $connection, float $now): bool
    {
        $threshold = $this->config->validateIdleAfter;

        if ($threshold === null || $connection->idleFor($now) < $threshold) {
            return true;
        }

        // Пока идёт SELECT 1, соединение уже не в idle, но ещё не выдано: учёт его как занятого держит
        // инварианты, а close() его дожидается.
        $cid = $this->api->cid();
        $this->inUse++;
        $this->enterHeld($cid);

        try {
            $connection->pdo()->query('SELECT 1');

            return true;
        } catch (PDOException $e) {
            // Прервало приложение (Coroutine::cancel()): замени пул соединение, отменённый запрос выполнился бы.
            if (LostConnectionClassifier::isCancelled($e)) {
                throw PdoDriverException::new($e);
            }

            $this->validationFailuresTotal++;

            return false;
        } finally {
            $this->leaveHeld($cid);
            $this->inUse--;
        }
    }

    private function warnDeadlineUnarmed(): void
    {
        if ($this->deadlineUnarmedWarned) {
            return;
        }

        $this->deadlineUnarmedWarned = true;
        $this->events->logger()->warning(
            'swoole_pool: таймер connect_timeout не взведён, подключение ждёт без срока',
            ['pool' => $this->key->label],
        );
    }

    /** Токен остаётся за этим acquire(): пока слушатели ConnectionClosed уступают управление, он числится занятым. */
    private function destroyHeld(PhysicalConnection $connection, CloseReason $reason): void
    {
        $cid = $this->api->cid();
        $this->inUse++;
        $this->enterHeld($cid);

        try {
            $this->destroy($connection, $reason, releaseSlot: false);
        } finally {
            $this->leaveHeld($cid);
            $this->inUse--;
        }
    }

    /**
     * @param bool $releaseSlot true — соединение было на руках (токен держится) и токен возвращается;
     *                          false — соединение из idle (токена нет) или токен остаётся у вызывающего
     */
    private function destroy(PhysicalConnection $connection, CloseReason $reason, bool $releaseSlot = true): void
    {
        $now = $this->clock->now();
        $age = $connection->age($now);
        $uses = $connection->uses;

        $connection->close();
        $this->closedTotal++;

        if ($releaseSlot) {
            $this->slots->release();
        }

        $this->events->emit(fn(): ConnectionClosed => new ConnectionClosed(
            $this->key->label,
            $connection->id,
            $reason,
            $age,
            $uses,
        ));
    }
}
