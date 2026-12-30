<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Coroutine;

use ArrayAccess;
use Closure;
use Override;
use Swoole\Coroutine;
use Swoole\Coroutine\System;
use Swoole\Runtime;
use Swoole\Timer;
use SwooleDoctrinePool\Exception\UnsupportedRuntimeException;
use Throwable;

use function array_values;
use function defined;
use function extension_loaded;
use function in_array;
use function is_array;
use function is_string;
use function net_get_interfaces;
use function preg_match;
use function round;
use function str_contains;
use function swoole_last_error;
use function usleep;

use const PHP_OS_FAMILY;
use const STREAM_SOCK_STREAM;

final class SwooleCoroutineApi implements CancellableCoroutineApi, ResolvingCoroutineApi
{
    private const int MAX_TIMER_MS = 1_000_000_000_000_000_000;

    /** EAI_NONAME, EAI_NODATA, EAI_ADDRFAMILY: DNS ответил, что адреса нет. */
    private const array NO_ADDRESS_LINUX = [-2, -5, -9];
    /** Они же в macOS и FreeBSD. */
    private const array NO_ADDRESS_BSD = [8, 7, 1];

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
     * Не gethostbyname(): тот не читает search из resolv.conf, и короткие имена (сервисы Kubernetes) не нашлись бы.
     * Без срока: поток с getaddrinfo() всё равно занят, пока libc не сдастся по настройкам resolv.conf.
     */
    #[Override]
    public function resolveHost(string $host, int $family): ?array
    {
        $addresses = System::getaddrinfo($host, $family, STREAM_SOCK_STREAM);

        if ($addresses !== false) {
            /** @var list<string> */
            return array_values($addresses);
        }

        $noAddress = PHP_OS_FAMILY === 'Linux' ? self::NO_ADDRESS_LINUX : self::NO_ADDRESS_BSD;

        return in_array(swoole_last_error(), $noAddress, true) ? [] : null;
    }

    #[Override]
    public function hasIpv6(): bool
    {
        // seccomp может не дать списка, а предупреждение об этом обработчик ошибок вправе превратить в исключение.
        try {
            $interfaces = @net_get_interfaces();
        } catch (Throwable) {
            $interfaces = false;
        }

        return $interfaces === false || self::hasIpv6Address($interfaces);
    }

    /**
     * @internal
     *
     * @param array<array-key, mixed> $interfaces результат net_get_interfaces()
     */
    public static function hasIpv6Address(array $interfaces): bool
    {
        foreach ($interfaces as $interface) {
            $unicast = is_array($interface) ? $interface['unicast'] ?? [] : [];

            foreach (is_array($unicast) ? $unicast : [] as $entry) {
                $address = is_array($entry) ? $entry['address'] ?? '' : '';

                if (
                    is_string($address)
                    && str_contains($address, ':')
                    && preg_match('/^(::1$|fe[89ab])/i', $address) !== 1
                ) {
                    return true;
                }
            }
        }

        return false;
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
