<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Pool;

use Closure;
use Swoole\Coroutine\Channel;

use function array_key_last;
use function count;
use function in_array;
use function max;
use function min;
use function str_starts_with;

use const INF;
use const STREAM_PF_INET;
use const STREAM_PF_INET6;

/**
 * Что DNS ответил об одном имени, отдельно по семействам адресов, и кто ждёт ответа.
 *
 * Запросы пронумерованы: libc держит потерянный запрос секундами, и завершается он уже после более нового. Ответ на
 * запрос старше того, что дал известные адреса, отбрасывается. Когда ответ пришёл, остальные запросы, которые к этому
 * времени уже ушли, больше никому не нужны: их не ждут, и отказ их ничего не значит.
 *
 * Здесь только общее для всех. Дождался ли ответа и молчит ли DNS, каждое подключение решает само: у него свои начало
 * ожидания и срок.
 *
 * @internal
 */
final class HostAddresses
{
    public const int V4 = STREAM_PF_INET;
    public const int V6 = STREAM_PF_INET6;

    /** Сколько после последнего вопроса помнить, что DNS молчит: за время простоя он мог ожить, а адрес — смениться. */
    private const float SILENCE_LASTS = 10.0;

    /** Отказ быстрее этого — не застрявший запрос, а ответ DNS (SERVFAIL): спросить снова ничего не стоит. */
    private const float STUCK_AFTER = 0.5;

    /** Сколько хранить адрес, пока DNS недоступен: дольше он вероятнее чужой. Нижняя граница из RFC 8767. */
    private const float KEPT_FOR = 86_400.0;

    /**
     * Сколько не спрашивать про семейство, запрос о котором застрял, хотя DNS отвечает: он держит воркер на рецикле.
     * Один раз мог потеряться пакет, поэтому пауза растёт с каждым застрявшим подряд.
     */
    private const array STUCK_PAUSES = [1 => 10.0, 2 => 60.0, 3 => 300.0];

    /** Есть ли у воркера адрес IPv6: без него до адресов IPv6 не дошла бы и libpq. */
    public bool $ipv6 = true;
    /** @var array<int, list<string>> последний принятый ответ; отказ его не стирает */
    public array $known = [];
    /** @var array<int, int> номер запроса, давшего $known: растёт с каждым принятым ответом */
    public array $knownFrom = [self::V4 => 0, self::V6 => 0];
    /** С какого времени DNS не отвечает про единственное семейство. null — отвечает или ещё не известно. */
    public ?float $silentSince = null;
    /** Когда в последний раз предупреждали, что адрес прежний. */
    public float $warnedAt = -INF;
    /** Предел запросов в пути — наибольший из нужных пулам с этим сервером: сроки подключения у них свои. */
    public int $maxPending = 0;
    /** @var array<int, Channel> */
    public array $waiting = [];
    private int $lastRequest = 0;
    /** @var array<int, array<int, float>> незавершённые запросы: номер, по возрастанию, => когда спросили */
    private array $pending = [self::V4 => [], self::V6 => []];
    /** @var array<int, int> номер самого нового запроса */
    private array $newest = [self::V4 => 0, self::V6 => 0];
    /** @var array<int, int> номер самого нового запроса на время последнего принятого ответа */
    private array $answeredUpTo = [self::V4 => 0, self::V6 => 0];
    /** @var array<int, int> запросы до этого номера ждать незачем: они завершились или DNS уже ответил */
    private array $settled = [self::V4 => 0, self::V6 => 0];
    /** @var array<int, int> номер самого нового из отказавших запросов */
    private array $refused = [self::V4 => 0, self::V6 => 0];
    /** @var array<int, float> когда спрашивали в последний раз */
    private array $askedAt = [self::V4 => -INF, self::V6 => -INF];
    /** @var array<int, float> когда пришёл $known */
    private array $knownAt = [self::V4 => -INF, self::V6 => -INF];
    /** @var array<int, bool> последним завершился отказ */
    private array $failed = [self::V4 => false, self::V6 => false];
    /** @var array<int, int> сколько запросов подряд застряло, пока DNS отвечал про другое семейство */
    private array $stuckTimes = [self::V4 => 0, self::V6 => 0];
    /** @var array<int, float> когда отказал последний застрявший */
    private array $stuckAt = [self::V4 => -INF, self::V6 => -INF];

    /** @return int номер запроса: с ним его результат приходит в answer() */
    public function ask(int $family, float $now): int
    {
        $request = ++$this->lastRequest;
        $this->pending[$family][$request] = $now;
        $this->askedAt[$family] = $now;
        $this->newest[$family] = $request;

        return $request;
    }

    /** Запрос не отправлен: для DNS это не отказ. */
    public function forget(int $family, int $request): void
    {
        unset($this->pending[$family][$request]);
    }

    /**
     * @param list<string>|null $addresses null — отказ
     *
     * @return bool false — DNS уже ответил, результат отброшен
     */
    public function answer(int $family, int $request, ?array $addresses, float $now): bool
    {
        $took = $now - ($this->pending[$family][$request] ?? $now);
        unset($this->pending[$family][$request]);

        if ($addresses === null ? $request <= $this->answeredUpTo[$family] : $request < $this->knownFrom[$family]) {
            return false;
        }

        if ($addresses === null) {
            $this->refused[$family] = max($this->refused[$family], $request);

            // Более новый запрос уже сказал, как дела у DNS сейчас.
            if ($request >= $this->settled[$family]) {
                $this->failed[$family] = true;
                $isStuck = $took >= self::STUCK_AFTER && $this->isOvertaken($family);
                $this->stuckTimes[$family] = $isStuck ? $this->stuckTimes[$family] + 1 : 0;
                $this->stuckAt[$family] = $now;
            }

            $this->settled[$family] = max($this->settled[$family], $request);
        } else {
            $this->known[$family] = $addresses;
            $this->knownFrom[$family] = $request;
            $this->knownAt[$family] = $now;
            $this->failed[$family] = false;
            $this->stuckTimes[$family] = 0;
            $this->answeredUpTo[$family] = $this->newest[$family];
            $this->settled[$family] = $this->newest[$family];

            // Ответ про другое семейство не значит, что DNS заговорил и про это.
            if (in_array($this->onlyFamily(), [null, $family], true)) {
                $this->silentSince = null;
            }
        }

        foreach ($this->waiting as $inbox) {
            if (!$inbox->isFull()) {
                $inbox->push(true);
            }
        }

        return true;
    }

    /** Есть ли в пути запрос, которого стоит ждать: более старые, скорее всего, потеряны. */
    public function isAsked(int $family): bool
    {
        return (array_key_last($this->pending[$family]) ?? 0) > $this->settled[$family];
    }

    /** Сколько потоков заняты запросами, включая потерянные. */
    public function pendingCount(int $family): int
    {
        return count($this->pending[$family]);
    }

    public function sinceAsked(int $family, float $now): float
    {
        return $now - $this->askedAt[$family];
    }

    /**
     * Про другое семейство DNS дал адреса уже после последнего вопроса про это: DNS жив, а застрял сам этот запрос.
     * Так бывает, когда glibc в поисках IPv6 обходит все домены search и один из них не отвечает.
     */
    private function isOvertaken(int $family): bool
    {
        $other = $family === self::V4 ? self::V6 : self::V4;

        return ($this->known[$other] ?? []) !== [] && $this->knownAt[$other] >= $this->askedAt[$family];
    }

    /**
     * Изменит ли что-то повтор незавершённого запроса.
     *
     * @param int $since значение nextRequest() до ожидания
     */
    public function isWorthRetrying(int $family, int $since): bool
    {
        // Адресов этого семейства у имени нет: ответ про него ничего не решает, и потока он не стоит.
        if (!in_array($this->onlyFamily(), [null, $family], true)) {
            return false;
        }

        $other = $family === self::V4 ? self::V6 : self::V4;

        // Застрявший запрос застрянет снова, а адреса другого семейства есть — если только сейчас про них не отказ.
        return !$this->isOvertaken($family) || $this->refused[$other] >= $since;
    }

    /** Обойтись без вопроса про это семейство: недавний запрос застрял, а адреса другого есть. */
    private function isSkipped(int $family, float $now): bool
    {
        $times = $this->stuckTimes[$family];
        $other = $family === self::V4 ? self::V6 : self::V4;

        // Оба семейства разом пропустить нельзя: застрявшим одно делает ответ про другое, а он снимает отметку с того.
        return $times > 0
            && !$this->isAsked($family)
            && ($this->known[$other] ?? []) !== []
            && $now - $this->stuckAt[$family] < self::STUCK_PAUSES[min($times, count(self::STUCK_PAUSES))];
    }

    /**
     * Давнее молчание DNS ничего не говорит о нём сейчас, а давний адрес — о сервере. Запрос, который всё ещё в пути,
     * молчания не доказывает: libc держит потерянный десятки секунд. Но если новый не отправить, ждать нечего.
     *
     * @param Closure(int): bool $canRepeat можно ли отправить ещё один запрос про семейство
     */
    public function forgetOutdated(float $now, Closure $canRepeat): void
    {
        foreach ([self::V4, self::V6] as $family) {
            if ($now - $this->knownAt[$family] >= self::KEPT_FOR) {
                unset($this->known[$family]);
            }
        }

        $only = $this->onlyFamily();

        if (
            $only === null
            || (
                $this->sinceAsked($only, $now) >= self::SILENCE_LASTS
                && (!$this->isAsked($only) || $canRepeat($only))
            )
        ) {
            $this->silentSince = null;
        }
    }

    /**
     * Единственное семейство, адреса которого взяла бы libpq. null — их два, ни одного или ещё неизвестно.
     */
    public function onlyFamily(): ?int
    {
        $v4 = $this->known[self::V4] ?? null;

        if ($this->isV4Enough()) {
            return $v4 === null ? null : self::V4;
        }

        $v6 = $this->known[self::V6] ?? null;

        if ($v4 === null || $v6 === null || ($v4 === []) === ($v6 === [])) {
            return null;
        }

        return $v4 !== [] ? self::V4 : self::V6;
    }

    /**
     * Номер, с которого пойдут запросы, отправленные после начала ожидания. Отказ любого из них — отказ и для
     * подключения, как у libpq: libc на нём уже сдалась. Отказ более раннего ничего не решает: он мог застать конец
     * сбоя DNS.
     */
    public function nextRequest(): int
    {
        return $this->lastRequest + 1;
    }

    /**
     * Семейства, про которые с начала ожидания ни ответа, ни отказа, а без них адрес не выбрать.
     *
     * @param array<int, int> $knownFrom значение $knownFrom до ожидания
     * @param int $since значение nextRequest() до ожидания
     *
     * @return list<int>
     */
    public function unanswered(array $knownFrom, int $since, float $now): array
    {
        $unanswered = [];

        foreach ($this->isV4Enough() ? [self::V4] : [self::V4, self::V6] as $family) {
            if (
                $this->knownFrom[$family] <= $knownFrom[$family]
                && $this->refused[$family] < $since
                && !$this->isSkipped($family, $now)
            ) {
                $unanswered[] = $family;
            }
        }

        $only = $this->onlyFamily();

        // Адреса есть только у этого семейства: и ответ, и отказ про него решают всё, второго не ждут.
        return $only === null || in_array($only, $unanswered, true) ? $unanswered : [];
    }

    /**
     * Пришли ли адреса хотя бы одного семейства. Более поздний отказ найденного не отменяет.
     *
     * @param array<int, int> $knownFrom значение $knownFrom до ожидания
     */
    public function foundSince(array $knownFrom): bool
    {
        foreach ([self::V4, self::V6] as $family) {
            if ($this->knownFrom[$family] > $knownFrom[$family] && ($this->known[$family] ?? []) !== []) {
                return true;
            }
        }

        return false;
    }

    public function anyFailed(): bool
    {
        return $this->failed[self::V4] || $this->failed[self::V6];
    }

    /**
     * У воркера нет IPv6: libpq, получив адреса обоих семейств, подключилась бы по тем же IPv4. Кроме loopback — ::1
     * доступен и без сети. Нет адресов IPv4 — спрашивают и про IPv6.
     *
     * Расходятся они в одном: если в первом домене search у имени есть только IPv6, libpq на нём остановится и не
     * подключится, а здесь найдётся IPv4 из следующего домена — как у любой программы с AI_ADDRCONFIG. Проверить это
     * можно лишь запросом про IPv6, а он обходит весь search и с молчащим доменом держит воркер на рецикле.
     */
    private function isV4Enough(): bool
    {
        if ($this->ipv6) {
            return false;
        }

        $v4 = $this->known[self::V4] ?? null;

        if ($v4 === []) {
            return false;
        }

        foreach ($v4 ?? [] as $address) {
            if (str_starts_with($address, '127.')) {
                return false;
            }
        }

        return true;
    }
}
