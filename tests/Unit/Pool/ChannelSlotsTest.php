<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Pool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleDoctrinePool\Pool\ChannelSlots;

#[CoversClass(ChannelSlots::class)]
final class ChannelSlotsTest extends TestCase
{
    /** @return iterable<string, array{float, float}> */
    public static function timeouts(): iterable
    {
        yield 'обычный срок как есть' => [5.0, 5.0];
        yield 'ноль — не «ждать вечно»' => [0.0, 0.001];
        yield 'отрицательный — тоже' => [-1.0, 0.001];
        yield 'меньше миллисекунды — миллисекунда' => [0.0005, 0.001];
        yield 'в пределах long миллисекунд' => [1e15, 1e15];
        yield 'за пределами long миллисекунд' => [1e300, 1e15];
    }

    /** Больше 9.2e15 с миллисекунды таймера Swoole в long не помещаются: 6.2.2 пишет warning на каждом ожидании. */
    #[DataProvider('timeouts')]
    public function testThePopTimeoutStaysWithinWhatTheSwooleTimerAccepts(float $timeout, float $expected): void
    {
        self::assertSame($expected, ChannelSlots::popTimeout($timeout));
    }
}
