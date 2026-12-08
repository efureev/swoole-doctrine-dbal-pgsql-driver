<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Fake;

use Closure;
use Override;
use SwooleDoctrinePool\Pool\CountingSlots;
use SwooleDoctrinePool\Pool\SlotResult;
use SwooleDoctrinePool\Pool\Slots;

/** Слоты, чей release() зовёт колбэк: в Swoole возврат слота переключает на ждущую его корутину. */
final class CallbackSlots implements Slots
{
    public ?Closure $onRelease = null;

    public function __construct(private readonly CountingSlots $inner)
    {
    }

    #[Override]
    public function acquire(float $timeout): SlotResult
    {
        return $this->inner->acquire($timeout);
    }

    #[Override]
    public function tryAcquire(): bool
    {
        return $this->inner->tryAcquire();
    }

    #[Override]
    public function release(): void
    {
        $this->inner->release();

        if ($this->onRelease !== null) {
            ($this->onRelease)();
        }
    }

    #[Override]
    public function available(): int
    {
        return $this->inner->available();
    }

    #[Override]
    public function waiting(): int
    {
        return $this->inner->waiting();
    }

    #[Override]
    public function close(): void
    {
        $this->inner->close();
    }
}
