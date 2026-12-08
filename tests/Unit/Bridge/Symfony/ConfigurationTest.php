<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Bridge\Symfony;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleDoctrinePool\Bridge\Symfony\DependencyInjection\Configuration;
use SwooleDoctrinePool\Config\PoolConfig;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

use function sprintf;

#[CoversClass(Configuration::class)]
final class ConfigurationTest extends TestCase
{
    public function testAConnectionListedWithNullGetsEveryDefaultFromPoolConfig(): void
    {
        $config = $this->process(['connections' => ['default' => null]]);

        self::assertSame([
            'enabled' => true,
            'size' => PoolConfig::DEFAULT_SIZE,
            'min_idle' => PoolConfig::DEFAULT_MIN_IDLE,
            'acquire_timeout' => PoolConfig::DEFAULT_ACQUIRE_TIMEOUT,
            'connect_timeout' => PoolConfig::DEFAULT_CONNECT_TIMEOUT,
            'max_lifetime' => PoolConfig::DEFAULT_MAX_LIFETIME,
            'idle_timeout' => PoolConfig::DEFAULT_IDLE_TIMEOUT,
            'max_uses' => PoolConfig::DEFAULT_MAX_USES,
            'validate_idle_after' => PoolConfig::DEFAULT_VALIDATE_IDLE_AFTER,
            'reset_on_release' => PoolConfig::DEFAULT_RESET_ON_RELEASE,
            'maintenance_interval' => PoolConfig::DEFAULT_MAINTENANCE_INTERVAL,
        ], $config['connections']['default']);
    }

    public function testEveryDefaultRoundTripsThroughPoolConfig(): void
    {
        $config = $this->process(['connections' => ['default' => []]]);
        $options = $config['connections']['default'];
        unset($options['enabled']);

        self::assertSame(PoolConfig::fromArray([])->toArray(), PoolConfig::fromArray($options)->toArray());
    }

    public function testTrueAndAnEmptyArrayAlsoEnableAConnection(): void
    {
        $config = $this->process(['connections' => ['a' => true, 'b' => []]]);

        self::assertTrue($config['connections']['a']['enabled']);
        self::assertTrue($config['connections']['b']['enabled']);
    }

    public function testFalseDisablesAConnection(): void
    {
        $config = $this->process(['connections' => ['legacy' => false]]);

        self::assertFalse($config['connections']['legacy']['enabled']);
    }

    public function testConnectionNamesAreKeptVerbatim(): void
    {
        $config = $this->process(['connections' => ['my-db_2' => null]]);

        self::assertArrayHasKey('my-db_2', $config['connections']);
    }

    public function testNoConnectionsIsValid(): void
    {
        self::assertSame([], $this->process([])['connections']);
    }

    public function testMinIdleAboveSizeIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('min_idle');

        $this->process(['connections' => ['default' => ['size' => 2, 'min_idle' => 3]]]);
    }

    public function testSizeBelowOneIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['connections' => ['default' => ['size' => 0]]]);
    }

    public function testConnectTimeoutAcceptsSubSecondValuesAndRejectsZero(): void
    {
        self::assertSame(0.5, $this->process(['connections' => ['default' => ['connect_timeout' => 0.5]]])['connections']['default']['connect_timeout']);

        $this->expectException(InvalidConfigurationException::class);
        $this->process(['connections' => ['default' => ['connect_timeout' => 0]]]);
    }

    /** @return iterable<string, array{string, float|string, string}> */
    public static function nonFiniteSeconds(): iterable
    {
        yield 'connect_timeout NAN' => ['connect_timeout', NAN, 'NAN'];
        yield 'connect_timeout -INF' => ['connect_timeout', -INF, '-INF'];
        yield 'acquire_timeout NAN' => ['acquire_timeout', NAN, 'NAN'];
        yield 'validate_idle_after NAN' => ['validate_idle_after', NAN, 'NAN'];
        yield 'validate_idle_after -INF' => ['validate_idle_after', -INF, '-INF'];
        yield 'max_lifetime NAN' => ['max_lifetime', NAN, 'NAN'];
        yield 'idle_timeout NAN' => ['idle_timeout', NAN, 'NAN'];
        yield 'maintenance_interval NAN' => ['maintenance_interval', NAN, 'NAN'];
        yield 'size NAN' => ['size', NAN, 'NAN'];
        yield 'min_idle NAN' => ['min_idle', NAN, 'NAN'];
        yield 'max_uses NAN' => ['max_uses', NAN, 'NAN'];
    }

    public function testInfinityMeansNeverOrNoDeadline(): void
    {
        $keys = [
            'validate_idle_after' => 'validate_idle_after',
            'validate-idle-after' => 'validate_idle_after',
            'acquire_timeout' => 'acquire_timeout',
            'connect_timeout' => 'connect_timeout',
        ];

        foreach ($keys as $key => $normalized) {
            $processed = $this->process(['connections' => ['default' => [$key => INF]]]);

            self::assertSame(INF, $processed['connections']['default'][$normalized] ?? null, $key);
        }

        $processed = $this->process(['connections' => ['default' => ['validate_idle_after' => '1e400']]]);
        self::assertSame('1e400', $processed['connections']['default']['validate_idle_after'] ?? null);
    }

    /** NaN Symfony принимает за env-плейсхолдер и validate() к нему не применяет — проверяем отдельно. */
    #[DataProvider('nonFiniteSeconds')]
    public function testNonFiniteSecondsAreRejectedAtCompileTimeWithTheValueInTheMessage(
        string $key,
        float|string $value,
        string $printed,
    ): void {
        try {
            $this->process(['connections' => ['default' => [$key => $value]]]);
            self::fail(sprintf('%s = %s должен быть отвергнут', $key, $printed));
        } catch (InvalidConfigurationException $e) {
            self::assertStringContainsString('swoole_doctrine_pool.connections.default.' . $key, $e->getMessage());
            self::assertStringContainsString($printed, $e->getMessage());
        }
    }

    public function testMaintenanceIntervalZeroMeansNoTimerAndNegativeIsRejected(): void
    {
        self::assertSame(0, $this->process(['connections' => ['default' => ['maintenance_interval' => 0]]])['connections']['default']['maintenance_interval']);

        $this->expectException(InvalidConfigurationException::class);
        $this->process(['connections' => ['default' => ['maintenance_interval' => -1]]]);
    }

    /** Дальше предела таймера Swoole — тот же бесконечный таймер, что держал бы event loop: ошибка при сборке. */
    public function testMaintenanceIntervalBeyondTheTimerLimitIsRejectedAtCompileTime(): void
    {
        try {
            $this->process(['connections' => ['default' => ['maintenance_interval' => 1_000_000_000_000_001]]]);
            self::fail('Интервал дальше предела таймера принят');
        } catch (InvalidConfigurationException $e) {
            self::assertStringContainsString('maintenance_interval', $e->getMessage());
        }
    }

    public function testAnUnknownResetPolicyIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['connections' => ['default' => ['reset_on_release' => 'truncate']]]);
    }

    public function testValidateIdleAfterAcceptsNullZeroFloatsAndPlaceholders(): void
    {
        foreach ([null, 0, 2.5, '%env(float:X)%'] as $value) {
            $config = $this->process(['connections' => ['default' => ['validate_idle_after' => $value]]]);
            self::assertSame($value, $config['connections']['default']['validate_idle_after']);
        }
    }

    public function testValidateIdleAfterRejectsNegativeValues(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['connections' => ['default' => ['validate_idle_after' => -1]]]);
    }

    public function testAnUnknownKeyIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['connections' => ['default' => ['poolSize' => 5]]]);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{connections: array<string, array<string, mixed>>}
     */
    private function process(array $config): array
    {
        /** @var array{connections: array<string, array<string, mixed>>} $processed */
        $processed = (new Processor())->processConfiguration(new Configuration(), [$config]);

        return $processed;
    }
}
