<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Coroutine;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleDoctrinePool\Coroutine\SwooleCoroutineApi;

use const INF;
use const NAN;

#[CoversClass(SwooleCoroutineApi::class)]
final class SwooleCoroutineApiTest extends TestCase
{
    /** @return iterable<string, array{float, int}> */
    public static function intervals(): iterable
    {
        yield 'обычный срок' => [0.5, 500];
        yield 'доли миллисекунды — не меньше 1' => [0.0001, 1];
        yield 'отрицательный — 1' => [-3.0, 1];
        yield 'отрицательный за пределами int' => [-1e300, 1];
        yield '-INF' => [-INF, 1];
        yield 'за пределами int' => [1e300, 10 ** 18];
        yield 'INF' => [INF, 10 ** 18];
        yield 'NAN' => [NAN, 10 ** 18];
        yield 'чуть выше предела' => [1.1e15, 10 ** 18];
        yield 'ровно под пределом' => [9.99e14, 999_000_000_000_000_000];
    }

    /** Срок за пределами int не должен превращаться через приведение к int в мусор с предупреждением. */
    #[DataProvider('intervals')]
    public function testMillisecondsNeverOverflowIntoATinyInterval(float $seconds, int $expected): void
    {
        self::assertSame($expected, SwooleCoroutineApi::milliseconds($seconds));
    }
}
