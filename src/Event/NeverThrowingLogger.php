<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Event;

use Override;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;

use function error_log;
use function get_debug_type;
use function is_string;
use function sprintf;

/**
 * Пул пишет в лог и из веток ошибок, и из возврата соединения в defer: сбой логгера приложения не должен
 * сорвать учёт соединений или уронить воркер. Сам сбой уходит в error_log.
 *
 * Поглощается и Swoole\Coroutine\CanceledException, если Coroutine::cancel($cid, true) застал корутину в логгере:
 * пул пишет в лог посреди учёта токенов, и исключение оттуда оставило бы слот занятым навсегда. Так же пул
 * поглощает отмену во время ROLLBACK и DISCARD ALL при возврате.
 *
 * @internal
 */
final class NeverThrowingLogger extends AbstractLogger
{
    public function __construct(private readonly LoggerInterface $inner)
    {
    }

    #[Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        try {
            $this->inner->log($level, $message, $context);
        } catch (Throwable $e) {
            self::fallback($e, $level, $message, $context['exception'] ?? null);
        }
    }

    /** Сбоить может и сама запись: например, Stringable-сообщение, чей __toString() и уронил логгер. */
    private static function fallback(Throwable $failure, mixed $level, string|Stringable $message, mixed $cause): void
    {
        try {
            $text = (string)$message;
        } catch (Throwable) {
            $text = get_debug_type($message);
        }

        error_log(sprintf(
            'swoole_pool: логгер бросил %s (%s) на записи %s «%s»%s',
            $failure::class,
            $failure->getMessage(),
            is_string($level) ? $level : get_debug_type($level),
            $text,
            $cause instanceof Throwable ? sprintf(': %s: %s', $cause::class, $cause->getMessage()) : '',
        ));
    }
}
