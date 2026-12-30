<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Pool;

use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleDoctrinePool\Pool\HostAddresses;

/** Порядок ответов DNS: потерянный запрос libc держит секундами, и завершается он позже более нового. */
#[CoversClass(HostAddresses::class)]
final class HostAddressesTest extends TestCase
{
    private const int V4 = HostAddresses::V4;
    private const int V6 = HostAddresses::V6;

    private HostAddresses $name;

    #[Override]
    protected function setUp(): void
    {
        $this->name = new HostAddresses();
    }

    public function testALateAnswerToAnOldRequestDoesNotReplaceANewerOne(): void
    {
        $old = $this->name->ask(self::V4, 0.0);
        $new = $this->name->ask(self::V4, 1.0);

        self::assertTrue($this->name->answer(self::V4, $new, ['10.0.0.2'], 1.0));
        self::assertFalse($this->name->answer(self::V4, $old, ['10.0.0.1'], 2.0));
        self::assertSame(['10.0.0.2'], $this->name->known[self::V4]);
    }

    public function testALateFailureOfAnOldRequestIsNotAFailure(): void
    {
        $old = $this->name->ask(self::V4, 0.0);
        $this->answered(self::V4, ['10.0.0.2'], 1.0);

        self::assertFalse($this->name->answer(self::V4, $old, null, 2.0));
        self::assertFalse($this->name->anyFailed());
    }

    /** Новый запрос отказал, пока другое подключение ещё ждёт второе семейство: найденное остаётся найденным. */
    public function testALaterFailureDoesNotCancelWhatWasFound(): void
    {
        $before = $this->name->knownFrom;
        $this->answered(self::V4, ['10.0.0.1'], 0.0);
        $this->answered(self::V4, null, 1.0);

        self::assertTrue($this->name->foundSince($before));
    }

    /** libc сдалась на запросе, отправленном уже при этом подключении: это отказ, даже если повтор ещё в пути. */
    public function testAWaiterFailsWithARequestSentSinceItStarted(): void
    {
        $since = $this->name->nextRequest();
        $first = $this->name->ask(self::V4, 0.0);
        $this->name->ask(self::V4, 0.5);
        self::assertContains(self::V4, $this->unanswered($since));

        $this->name->answer(self::V4, $first, null, 5.0);

        self::assertNotContains(self::V4, $this->unanswered($since));
    }

    /** Чужой запрос, начатый до подключения, мог застать конец сбоя DNS: нужен ещё один. */
    public function testTheFailureOfAnEarlierRequestDoesNotEndTheWait(): void
    {
        $earlier = $this->name->ask(self::V4, 0.0);
        $since = $this->name->nextRequest();

        $this->name->answer(self::V4, $earlier, null, 5.0);

        self::assertContains(self::V4, $this->unanswered($since));
        self::assertFalse($this->name->isAsked(self::V4), 'Пора спросить самому');
    }

    /** DNS уже отвечает отказом, а первый запрос потерян: ждать его незачем, но ответ от него ещё пригодится. */
    public function testTheFailureOfTheNewestRequestEndsTheWaitForOlderOnes(): void
    {
        $since = $this->name->nextRequest();
        $lost = $this->name->ask(self::V4, 0.0);
        $this->answered(self::V4, null, 1.0);

        self::assertNotContains(self::V4, $this->unanswered($since));
        self::assertTrue($this->name->anyFailed());
        self::assertFalse($this->name->isAsked(self::V4), 'Следующее подключение спрашивает заново');

        self::assertTrue($this->name->answer(self::V4, $lost, ['10.0.0.1'], 5.0));
        self::assertSame(['10.0.0.1'], $this->name->known[self::V4]);
        self::assertFalse($this->name->anyFailed());
    }

    /** Ждать устаревший запрос незачем — его ответ отбросят, — но поток он всё ещё занимает. */
    public function testAnOutdatedRequestTakesAThreadButIsNotWaitedFor(): void
    {
        $this->name->ask(self::V4, 0.0);
        self::assertTrue($this->name->isAsked(self::V4));

        $this->answered(self::V4, ['10.0.0.1'], 1.0);

        self::assertFalse($this->name->isAsked(self::V4));
        self::assertSame(1, $this->name->pendingCount(self::V4));
    }

    /** Запрос не ушёл — отказом DNS это не считается, и потока он не занимает. */
    public function testARequestThatWasNotSentIsNotAFailure(): void
    {
        $this->name->forget(self::V4, $this->name->ask(self::V4, 0.0));

        self::assertFalse($this->name->isAsked(self::V4));
        self::assertFalse($this->name->anyFailed());
        self::assertSame(0, $this->name->pendingCount(self::V4));
    }

    /** DNS молчит, пока не ответит про то самое семейство: ни отказ libc, ни ответ про другое его не оживляют. */
    public function testOnlyAnAnswerAboutTheOnlyFamilyEndsTheSilence(): void
    {
        $this->silentWithIpv4Only();
        $this->answered(self::V6, [], 1.0);
        self::assertSame(0.5, $this->name->silentSince);

        $this->answered(self::V4, null, 1.0);
        self::assertSame(0.5, $this->name->silentSince);

        $this->answered(self::V4, ['10.0.0.2'], 1.0);
        self::assertNull($this->name->silentSince);
    }

    /** За время простоя DNS мог ожить, а адрес — смениться: ждать нужно заново. */
    #[DataProvider('silences')]
    public function testTheSilenceIsForgottenWhenNobodyHasAskedForAWhile(
        bool $isRefused,
        bool $canRepeat,
        bool $isForgotten,
    ): void {
        $this->silentWithIpv4Only();
        $request = $this->name->ask(self::V4, 1.0);

        if ($isRefused) {
            $this->name->answer(self::V4, $request, null, 5.0);
        }

        $this->forgetOutdated(10.9, $canRepeat);
        self::assertSame(0.5, $this->name->silentSince, 'Спрашивали недавно');

        $this->forgetOutdated(11.1, $canRepeat);
        self::assertSame($isForgotten ? null : 0.5, $this->name->silentSince);
    }

    /** @return iterable<string, array{bool, bool, bool}> */
    public static function silences(): iterable
    {
        yield 'libc сдалась' => [true, true, true];
        yield 'libc ещё держит потерянный запрос' => [false, true, true];
        yield 'новый запрос не отправить, ждать нечего' => [false, false, false];
    }

    /** Адрес, который DNS не подтверждал больше суток, мог достаться другому серверу. */
    public function testAnAddressIsNotKeptForever(): void
    {
        $this->answered(self::V4, ['10.0.0.1'], 0.0);
        $this->answered(self::V6, [], 0.0);

        $this->forgetOutdated(86_399.0);
        self::assertSame(self::V4, $this->name->onlyFamily());

        $this->forgetOutdated(86_400.0);
        self::assertNull($this->name->onlyFamily());
    }

    /** Один раз мог потеряться пакет, поэтому первая пауза короткая, а следующие растут. */
    public function testTheFamilyThatKeepsGettingStuckIsAskedForMoreAndMoreRarely(): void
    {
        $now = 0.0;

        foreach ([10.0, 60.0, 300.0, 300.0] as $pause) {
            $now = $this->stuckIpv6($now);

            self::assertNotContains(self::V6, $this->unanswered($this->name->nextRequest(), $now + $pause - 1.0));
            self::assertContains(self::V6, $this->unanswered($this->name->nextRequest(), $now + $pause + 1.0));
            $now += $pause + 1.0;
        }

        $this->answered(self::V6, [], $now);
        $now = $this->stuckIpv6($now);
        self::assertContains(self::V6, $this->unanswered($this->name->nextRequest(), $now + 11.0), 'Счёт — заново');
    }

    /** Пока застрял запрос про IPv6, адреса IPv4 из DNS убрали: имя живёт только на IPv6, и спросить нужно сразу. */
    public function testAStuckFamilyIsAskedForWhenTheOtherOneIsGone(): void
    {
        $now = $this->stuckIpv6(0.0);
        $this->answered(self::V4, [], $now);

        self::assertContains(self::V6, $this->unanswered($this->name->nextRequest(), $now));
    }

    /** Повторы потеряны, но ответы на первые запросы уже есть: их отказ через секунды ничего не значит. */
    public function testALostRetryDoesNotMatterOnceTheFirstRequestIsAnswered(): void
    {
        $requests = [];

        foreach ([0.0, 0.5] as $now) {
            foreach ([self::V4, self::V6] as $family) {
                $requests[$family][] = $this->name->ask($family, $now);
            }
        }

        $this->name->answer(self::V4, $requests[self::V4][0], ['10.0.0.1'], 0.6);
        $this->name->answer(self::V6, $requests[self::V6][0], ['fd00::1'], 0.6);

        self::assertFalse($this->name->isAsked(self::V4), 'Следующее подключение спрашивает само');
        self::assertFalse($this->name->answer(self::V4, $requests[self::V4][1], null, 5.5));
        self::assertFalse($this->name->answer(self::V6, $requests[self::V6][1], null, 5.5));
        self::assertFalse($this->name->anyFailed());
        self::assertSame([self::V4, self::V6], $this->unanswered($this->name->nextRequest(), 6.0));
    }

    /** Не отвечал весь DNS: про семейства это ничего не говорит, и после него спрашивают оба. */
    public function testAnOutageOfTheWholeDnsDoesNotMarkAFamilyAsStuck(): void
    {
        $v4 = $this->name->ask(self::V4, 0.0);
        $v6 = $this->name->ask(self::V6, 0.0);
        $this->name->answer(self::V4, $v4, null, 5.0);
        $this->name->answer(self::V6, $v6, null, 5.0);
        $this->answered(self::V4, ['10.0.0.1'], 6.0);

        self::assertContains(self::V6, $this->unanswered($this->name->nextRequest(), 6.0));
    }

    /** @return iterable<string, array{list<string>|null, ?int}> */
    public static function ipv4AnswersWithoutIpv6OnTheWorker(): iterable
    {
        yield 'адреса есть — их и взяла бы libpq' => [['10.0.0.1'], self::V4];
        yield 'ещё неизвестно' => [null, null];
        yield 'адресов нет — нужен ответ про IPv6' => [[], null];
        yield 'loopback — ::1 доступен и без сети' => [['127.0.0.1'], null];
    }

    /** @param list<string>|null $addresses */
    #[DataProvider('ipv4AnswersWithoutIpv6OnTheWorker')]
    public function testWithoutIpv6OnTheWorkerIpv4AddressesAreEnough(?array $addresses, ?int $only): void
    {
        $this->name->ipv6 = false;

        if ($addresses !== null) {
            $this->answered(self::V4, $addresses, 0.0);
        }

        self::assertSame($only, $this->name->onlyFamily());
    }

    private function forgetOutdated(float $now, bool $canRepeat = true): void
    {
        $this->name->forgetOutdated($now, static fn(): bool => $canRepeat);
    }

    private function silentWithIpv4Only(): void
    {
        $this->answered(self::V4, ['10.0.0.1'], 0.0);
        $this->answered(self::V6, [], 0.0);
        $this->name->silentSince = 0.5;
    }

    /** Про IPv4 DNS отвечает сразу, а запрос про IPv6 отказывает через секунду. @return float когда отказал */
    private function stuckIpv6(float $now): float
    {
        $request = $this->name->ask(self::V6, $now);
        $this->answered(self::V4, ['10.0.0.1'], $now);
        $this->name->answer(self::V6, $request, null, $now + 1.0);

        return $now + 1.0;
    }

    /** @return list<int> */
    private function unanswered(int $since, float $now = 0.0): array
    {
        return $this->name->unanswered($this->name->knownFrom, $since, $now);
    }

    /** @param list<string>|null $addresses */
    private function answered(int $family, ?array $addresses, float $now): void
    {
        self::assertTrue($this->name->answer($family, $this->name->ask($family, $now), $addresses, $now));
    }
}
