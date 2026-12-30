<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Integration\Support;

use Override;
use SwooleDoctrinePool\Pool\Clock;
use SwooleDoctrinePool\Pool\MonotonicClock;

/** Настоящие часы, которые тест переводит вперёд: простой в десятки секунд проверяется сразу. */
final class ShiftedClock implements Clock
{
    public float $ahead = 0.0;
    private readonly MonotonicClock $clock;

    public function __construct()
    {
        $this->clock = new MonotonicClock();
    }

    #[Override]
    public function now(): float
    {
        return $this->clock->now() + $this->ahead;
    }
}
