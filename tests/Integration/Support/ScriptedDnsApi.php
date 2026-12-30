<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Integration\Support;

use ArrayAccess;
use Closure;
use Override;
use Swoole\Coroutine;
use SwooleDoctrinePool\Coroutine\CancellableCoroutineApi;
use SwooleDoctrinePool\Coroutine\ResolvingCoroutineApi;
use SwooleDoctrinePool\Coroutine\SwooleCoroutineApi;

use function array_keys;

use const STREAM_PF_INET;
use const STREAM_PF_INET6;

/** Настоящий рантайм Swoole, но ответы DNS и их задержки задаёт тест. */
final class ScriptedDnsApi implements CancellableCoroutineApi, ResolvingCoroutineApi
{
    /** @var array<int, array{float, list<string>|null}> семейство => задержка ответа и ответ */
    private array $answers = [];
    private int $asked = 0;
    /** Есть ли у воркера IPv6: по умолчанию есть, чтобы тесты не зависели от сети контейнера. */
    public bool $ipv6 = true;
    /** @var array<int, true> корутины, которые сейчас ждут ответа DNS */
    private array $asking = [];
    /** @var array<string, true> */
    private array $names = [];
    private readonly SwooleCoroutineApi $api;

    public function __construct()
    {
        $this->api = new SwooleCoroutineApi();
        $this->answers();
    }

    /**
     * @param array{float, list<string>|null} $v4
     * @param array{float, list<string>|null} $v6
     */
    public function answers(array $v4 = [0.0, []], array $v6 = [0.0, []]): void
    {
        $this->answers = [STREAM_PF_INET => $v4, STREAM_PF_INET6 => $v6];
    }

    /** Сколько раз спрашивали DNS с прошлого вызова. */
    public function takeAsked(): int
    {
        $asked = $this->asked;
        $this->asked = 0;

        return $asked;
    }

    /** @return list<string> имена, про которые спрашивали DNS */
    public function askedNames(): array
    {
        return array_keys($this->names);
    }

    #[Override]
    public function resolveHost(string $host, int $family): ?array
    {
        $this->asked++;
        $this->names[$host] = true;
        [$delay, $addresses] = $this->answers[$family] ?? [0.0, null];

        if ($delay > 0.0) {
            $cid = Coroutine::getCid();
            $this->asking[$cid] = true;

            try {
                Coroutine::sleep($delay);
            } finally {
                unset($this->asking[$cid]);
            }
        }

        return $addresses;
    }

    /** @return list<int> корутины, которые сейчас ждут ответа DNS */
    public function asking(): array
    {
        return array_keys($this->asking);
    }

    #[Override]
    public function hasIpv6(): bool
    {
        return $this->ipv6;
    }

    #[Override]
    public function cancel(int $cid): bool
    {
        return $this->api->cancel($cid);
    }

    #[Override]
    public function cid(): int
    {
        return $this->api->cid();
    }

    #[Override]
    public function inCoroutine(): bool
    {
        return $this->api->inCoroutine();
    }

    #[Override]
    public function context(): ArrayAccess
    {
        return $this->api->context();
    }

    #[Override]
    public function defer(Closure $callback): void
    {
        $this->api->defer($callback);
    }

    #[Override]
    public function sleep(float $seconds): void
    {
        $this->api->sleep($seconds);
    }

    #[Override]
    public function tick(float $seconds, Closure $callback): ?int
    {
        return $this->api->tick($seconds, $callback);
    }

    #[Override]
    public function clearTimer(int $timerId): void
    {
        $this->api->clearTimer($timerId);
    }

    #[Override]
    public function pdoHookEnabled(): bool
    {
        return $this->api->pdoHookEnabled();
    }
}
