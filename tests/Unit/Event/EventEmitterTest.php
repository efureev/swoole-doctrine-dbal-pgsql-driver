<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Tests\Unit\Event;

use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use SwooleDoctrinePool\Config\PoolConfig;
use SwooleDoctrinePool\Event\EventEmitter;
use SwooleDoctrinePool\Event\NeverThrowingLogger;
use SwooleDoctrinePool\Event\PoolCreated;
use SwooleDoctrinePool\Tests\Unit\Fake\RecordingDispatcher;
use SwooleDoctrinePool\Tests\Unit\Fake\RecordingLogger;

use function file_get_contents;
use function ini_set;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

#[CoversClass(EventEmitter::class)]
#[CoversClass(NeverThrowingLogger::class)]
final class EventEmitterTest extends TestCase
{
    private string $errorLog = '';

    #[Override]
    protected function setUp(): void
    {
        $this->errorLog = (string)ini_set('error_log', '/dev/null');
    }

    #[Override]
    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog);
    }

    /** Пул пишет в лог из веток ошибок и из defer: сломанный логгер приложения не должен ронять ни то, ни другое. */
    public function testABrokenLoggerNeverThrowsIntoThePool(): void
    {
        $emitter = new EventEmitter(logger: self::brokenLogger());

        $emitter->logger()->error('swoole_pool: что-то пошло не так');
        $emitter->logger()->warning('swoole_pool: предупреждение');

        $this->addToAssertionCount(1);
    }

    /** Запись, которую логгер не принял, — чаще всего ветка ошибки: в error_log нужна и её причина. */
    public function testARecordTheLoggerRejectedReachesErrorLogWithItsLevelAndCause(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'swoole-pool-log');
        self::assertIsString($file);
        ini_set('error_log', $file);

        try {
            (new EventEmitter(logger: self::brokenLogger()))->logger()->error(
                'swoole_pool: ROLLBACK при возврате соединения не удался',
                ['exception' => new RuntimeException('SQLSTATE[08006] server closed the connection')],
            );
            $written = (string)file_get_contents($file);
        } finally {
            unlink($file);
        }

        self::assertStringContainsString('лог недоступен', $written);
        self::assertStringContainsString('error «swoole_pool: ROLLBACK', $written);
        self::assertStringContainsString('RuntimeException: SQLSTATE[08006] server closed the connection', $written);
    }

    public function testAMessageWhoseConversionToStringFailsStillDoesNotEscape(): void
    {
        $message = new class implements Stringable {
            #[Override]
            public function __toString(): string
            {
                throw new RuntimeException('сообщение не строится');
            }
        };
        $logger = new class extends AbstractLogger {
            #[Override]
            public function log($level, string|Stringable $message, array $context = []): void
            {
                echo $message;
            }
        };

        (new EventEmitter(logger: $logger))->logger()->error($message);

        $this->addToAssertionCount(1);
    }

    public function testAListenerFailureIsLoggedEvenWhenTheLoggerItselfIsBroken(): void
    {
        $dispatcher = new RecordingDispatcher();
        $dispatcher->throw = new RuntimeException('слушатель упал');
        $emitter = new EventEmitter($dispatcher, self::brokenLogger());

        $emitter->emit(static fn(): PoolCreated => self::poolCreated());

        self::assertCount(1, $dispatcher->events);
    }

    public function testAWorkingLoggerReceivesEveryRecord(): void
    {
        $logger = new RecordingLogger();
        $emitter = new EventEmitter(logger: $logger);

        $emitter->logger()->warning('swoole_pool: предупреждение', ['pool' => 'p']);

        self::assertSame(
            [['level' => 'warning', 'message' => 'swoole_pool: предупреждение', 'context' => ['pool' => 'p']]],
            $logger->records,
        );
    }

    private static function brokenLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            #[Override]
            public function log($level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('лог недоступен');
            }
        };
    }

    private static function poolCreated(): PoolCreated
    {
        return new PoolCreated('p', new PoolConfig());
    }
}
