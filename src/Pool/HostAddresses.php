<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Pool;

use Swoole\Coroutine\Channel;

use function array_unique;
use function array_values;

use const STREAM_PF_INET;
use const STREAM_PF_INET6;

/**
 * Что DNS ответил об одном имени, отдельно по семействам адресов, и кто ждёт ответа.
 *
 * @internal
 */
final class HostAddresses
{
    public const int V4 = STREAM_PF_INET;
    public const int V6 = STREAM_PF_INET6;

    /** @var array<int, list<string>> последний ответ; отказ его не стирает */
    public array $known = [];
    /** @var array<int, int> запросы, которые ещё не завершены */
    public array $pending = [self::V4 => 0, self::V6 => 0];
    /** @var array<int, int> счётчик завершений: по нему ждущий отличает новый ответ от прежнего */
    public array $answered = [self::V4 => 0, self::V6 => 0];
    /** DNS не ответил тому, кто ждал последним: с тех пор ни один запрос не завершился */
    public bool $silent = false;
    /** @var array<int, bool> */
    private array $failed = [self::V4 => false, self::V6 => false];
    /** @var array<int, Channel> */
    public array $waiting = [];

    /** @param list<string>|null $addresses null — отказ */
    public function answer(int $family, ?array $addresses): void
    {
        $this->pending[$family]--;

        // Отказал один запрос из нескольких: ответить могут остальные.
        if ($addresses === null && $this->pending[$family] > 0) {
            return;
        }

        $this->failed[$family] = $addresses === null;

        if ($addresses !== null) {
            $this->known[$family] = array_values(array_unique($addresses));
        }

        $this->answered[$family]++;
        $this->silent = false;

        foreach ($this->waiting as $inbox) {
            if (!$inbox->isFull()) {
                $inbox->push(true);
            }
        }
    }

    /**
     * Единственное семейство с адресами: про второе DNS ответил, что адресов нет. null — это не так или неизвестно.
     */
    public function onlyFamily(): ?int
    {
        $v4 = $this->known[self::V4] ?? null;
        $v6 = $this->known[self::V6] ?? null;

        if ($v4 === null || $v6 === null || ($v4 === []) === ($v6 === [])) {
            return null;
        }

        return $v4 !== [] ? self::V4 : self::V6;
    }

    /** @param array<int, int> $since значение $answered до ожидания */
    public function completeSince(array $since): bool
    {
        return $this->answered[self::V4] > $since[self::V4] && $this->answered[self::V6] > $since[self::V6];
    }

    /**
     * Пришли ли после $since адреса хотя бы одного семейства.
     *
     * @param array<int, int> $since значение $answered до ожидания
     */
    public function foundSince(array $since): bool
    {
        foreach ([self::V4, self::V6] as $family) {
            if (
                $this->answered[$family] > $since[$family]
                && !$this->failed[$family]
                && ($this->known[$family] ?? []) !== []
            ) {
                return true;
            }
        }

        return false;
    }

    public function anyFailed(): bool
    {
        return $this->failed[self::V4] || $this->failed[self::V6];
    }
}
