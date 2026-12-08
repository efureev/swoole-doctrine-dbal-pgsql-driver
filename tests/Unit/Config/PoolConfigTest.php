<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleDoctrinePool\Config\PoolConfig;
use SwooleDoctrinePool\Config\ResetPolicy;
use SwooleDoctrinePool\Exception\InvalidConfigurationException;

#[CoversClass(PoolConfig::class)]
final class PoolConfigTest extends TestCase
{
    public function testAnEmptyArrayGivesEveryDefault(): void
    {
        $config = PoolConfig::fromArray([]);

        self::assertSame(PoolConfig::DEFAULT_SIZE, $config->size);
        self::assertSame(PoolConfig::DEFAULT_MIN_IDLE, $config->minIdle);
        self::assertSame(PoolConfig::DEFAULT_ACQUIRE_TIMEOUT, $config->acquireTimeout);
        self::assertSame(PoolConfig::DEFAULT_CONNECT_TIMEOUT, $config->connectTimeout);
        self::assertSame((float)PoolConfig::DEFAULT_MAX_LIFETIME, $config->maxLifetime);
        self::assertSame((float)PoolConfig::DEFAULT_IDLE_TIMEOUT, $config->idleTimeout);
        self::assertSame(PoolConfig::DEFAULT_MAX_USES, $config->maxUses);
        self::assertSame(PoolConfig::DEFAULT_VALIDATE_IDLE_AFTER, $config->validateIdleAfter);
        self::assertSame(ResetPolicy::Discard, $config->resetOnRelease);
        self::assertSame((float)PoolConfig::DEFAULT_MAINTENANCE_INTERVAL, $config->maintenanceInterval);
        self::assertSame(ResetPolicy::Discard->value, PoolConfig::DEFAULT_RESET_ON_RELEASE);
    }

    public function testStringValuesFromEnvAreCoerced(): void
    {
        $config = PoolConfig::fromArray([
            'size' => '12',
            'min_idle' => '2',
            'acquire_timeout' => '2.5',
            'connect_timeout' => '0.5',
            'max_lifetime' => '0',
            'idle_timeout' => '',
            'max_uses' => '100',
            'validate_idle_after' => '0',
            'reset_on_release' => 'ROLLBACK_ONLY',
            'maintenance_interval' => '3',
        ]);

        self::assertSame(12, $config->size);
        self::assertSame(2, $config->minIdle);
        self::assertSame(2.5, $config->acquireTimeout);
        self::assertSame(0.5, $config->connectTimeout);
        self::assertNull($config->maxLifetime, '0 для max_lifetime означает «без ограничения»');
        self::assertNull($config->idleTimeout, 'Пустая строка из env — null');
        self::assertSame(100, $config->maxUses);
        self::assertSame(0.0, $config->validateIdleAfter, '0 для validate_idle_after означает «всегда», не null');
        self::assertSame(ResetPolicy::RollbackOnly, $config->resetOnRelease);
        self::assertSame(3.0, $config->maintenanceInterval);
    }

    public function testNullDisablesValidation(): void
    {
        self::assertNull(PoolConfig::fromArray(['validate_idle_after' => null])->validateIdleAfter);
        self::assertNull(PoolConfig::fromArray(['validate_idle_after' => '~'])->validateIdleAfter);
    }

    public function testAnUnknownKeyIsRejectedToCatchTypos(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('poolSize');

        PoolConfig::fromArray(['poolSize' => 5]);
    }

    public function testMinIdleAboveSizeIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        PoolConfig::fromArray(['size' => 2, 'min_idle' => 3]);
    }

    public function testSizeBelowOneIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        PoolConfig::fromArray(['size' => 0]);
    }

    public function testConnectTimeoutMustBePositiveBecauseAHangingConnectMustAlwaysEnd(): void
    {
        try {
            PoolConfig::fromArray(['connect_timeout' => 0]);
            self::fail('connect_timeout 0 должен быть отвергнут');
        } catch (InvalidConfigurationException $e) {
            self::assertStringContainsString('connect_timeout', $e->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function nonFiniteSeconds(): iterable
    {
        yield 'maintenance_interval INF' => [['maintenance_interval' => INF], 'конечным'];
        yield 'maintenance_interval из env за пределами float' => [['maintenance_interval' => '1e400'], 'конечным'];
        yield 'maintenance_interval дальше предела таймера' => [['maintenance_interval' => 1.1e15], 'конечным'];
        yield 'acquire_timeout NAN' => [['acquire_timeout' => NAN], 'NAN'];
        yield 'connect_timeout -INF' => [['connect_timeout' => -INF], 'connect_timeout'];
        yield 'max_lifetime NAN' => [['max_lifetime' => NAN], 'NAN'];
        yield 'validate_idle_after NAN' => [['validate_idle_after' => NAN], 'NAN'];
        yield 'size INF' => [['size' => INF], 'size'];
        yield 'max_uses за пределами int' => [['max_uses' => 1e300], 'max_uses'];
        yield 'max_uses = 2^63, сразу за PHP_INT_MAX' => [['max_uses' => (float)PHP_INT_MAX], 'max_uses'];
    }

    public function testAWholeFloatWithinIntRangeIsAnInteger(): void
    {
        self::assertSame(10 ** 16, PoolConfig::fromArray(['max_uses' => 1e16])->maxUses);
    }

    /**
     * Бесконечный интервал таймера при приведении к int вырождается в 1 мс: каждый коннект обрывался бы сразу,
     * обслуживание крутилось бы без пауз. NaN не значит ничего ни у одного ключа.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('nonFiniteSeconds')]
    public function testNonFiniteTimerIntervalsAndNanAreRejected(array $options, string $mentions): void
    {
        try {
            PoolConfig::fromArray($options);
            self::fail('Значение должно быть отвергнуто');
        } catch (InvalidConfigurationException $e) {
            self::assertStringContainsString($mentions, $e->getMessage());
        }
    }

    /** Сроки-сравнения принимают бесконечность как «никогда». */
    /**
     * Ожидание слота и подключения без срока: таймеры Swoole ограничиваются сверху (ChannelSlots::popTimeout(),
     * SwooleCoroutineApi::milliseconds()), так что бесконечность не вырождается в 1 мс.
     */
    public function testInfinityMeansNeverOrNoDeadline(): void
    {
        $config = PoolConfig::fromArray([
            'max_lifetime' => INF,
            'idle_timeout' => INF,
            'validate_idle_after' => INF,
            'acquire_timeout' => INF,
            'connect_timeout' => '1e400',
        ]);

        self::assertSame(INF, $config->maxLifetime);
        self::assertSame(INF, $config->idleTimeout);
        self::assertSame(INF, $config->validateIdleAfter);
        self::assertSame(INF, $config->acquireTimeout);
        self::assertSame(INF, $config->connectTimeout);
    }

    public function testAConnectTimeoutBelowAMillisecondIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        PoolConfig::fromArray(['connect_timeout' => '0.0005']);
    }

    public function testANonNumericStringIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        PoolConfig::fromArray(['size' => 'ten']);
    }

    public function testAnUnknownResetPolicyIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        PoolConfig::fromArray(['reset_on_release' => 'truncate']);
    }

    public function testDbalParamsWithoutPoolKeyGiveDefaults(): void
    {
        $config = PoolConfig::fromDbalParams(['host' => 'db', 'driverOptions' => [\PDO::ATTR_TIMEOUT => 3]]);

        self::assertSame(PoolConfig::DEFAULT_SIZE, $config->size);
    }

    public function testDbalParamsWithPoolKeyAreRead(): void
    {
        $config = PoolConfig::fromDbalParams(['driverOptions' => ['pool' => ['size' => 4]]]);

        self::assertSame(4, $config->size);
    }

    public function testToArrayRoundTrips(): void
    {
        $config = PoolConfig::fromArray(['size' => 3, 'reset_on_release' => 'rollback_only']);

        self::assertSame($config->toArray(), PoolConfig::fromArray($config->toArray())->toArray());
        self::assertSame(PoolConfig::KEYS, array_keys($config->toArray()));
    }
}
