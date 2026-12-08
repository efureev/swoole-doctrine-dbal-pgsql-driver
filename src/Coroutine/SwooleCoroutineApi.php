<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Coroutine;

use ArrayAccess;
use Closure;
use Override;
use Swoole\Coroutine;
use Swoole\Runtime;
use Swoole\Timer;
use SwooleDoctrinePool\Exception\UnsupportedRuntimeException;

use function defined;
use function extension_loaded;
use function round;
use function usleep;

final class SwooleCoroutineApi implements CancellableCoroutineApi
{
    private const int MAX_TIMER_MS = 1_000_000_000_000_000_000;

    public static function create(): CoroutineApi
    {
        return extension_loaded('swoole') ? new self() : new NoCoroutineApi();
    }

    #[Override]
    public function cid(): int
    {
        return Coroutine::getCid();
    }

    #[Override]
    public function inCoroutine(): bool
    {
        return Coroutine::getCid() > 0;
    }

    #[Override]
    public function context(): ArrayAccess
    {
        $context = Coroutine::getContext();

        if ($context === null) {
            throw UnsupportedRuntimeException::notInCoroutine('Контекст корутины');
        }

        /** @var ArrayAccess<string, mixed> $context */
        return $context;
    }

    #[Override]
    public function defer(Closure $callback): void
    {
        if (Coroutine::getCid() <= 0) {
            throw UnsupportedRuntimeException::notInCoroutine('Coroutine::defer()');
        }

        Coroutine::defer($callback);
    }

    #[Override]
    public function sleep(float $seconds): void
    {
        if (Coroutine::getCid() > 0) {
            Coroutine::sleep($seconds);

            return;
        }

        usleep((int)round($seconds * 1_000_000.0));
    }

    #[Override]
    public function tick(float $seconds, Closure $callback): ?int
    {
        $id = Timer::tick(self::milliseconds($seconds), static fn(): mixed => $callback());

        return $id === false ? null : $id;
    }

    #[Override]
    public function clearTimer(int $timerId): void
    {
        Timer::clear($timerId);
    }

    #[Override]
    public function cancel(int $cid): bool
    {
        return Coroutine::cancel($cid);
    }

    /**
     * Интервал таймера в мс, от 1 до 1e18 (~31 млн лет, «никогда»): больше (в том числе INF и NaN) — 1e18, меньше
     * (в том числе -INF) — 1. Приведение float за пределами int к int даёт мусор и предупреждение. Предел — с запасом
     * до PHP_INT_MAX: Swoole складывает интервал с текущим временем таймера; тот же предел у ChannelSlots.
     *
     * @internal
     */
    public static function milliseconds(float $seconds): int
    {
        $milliseconds = round($seconds * 1000.0);

        if (!($milliseconds < (float)self::MAX_TIMER_MS)) {
            return self::MAX_TIMER_MS;
        }

        if ($milliseconds < 1.0) {
            return 1;
        }

        return (int)$milliseconds;
    }

    #[Override]
    public function pdoHookEnabled(): bool
    {
        if (!defined('SWOOLE_HOOK_PDO_PGSQL')) {
            return false;
        }

        $flags = Runtime::getHookFlags();

        return ($flags & SWOOLE_HOOK_PDO_PGSQL) > 0;
    }
}
