<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Writes what goes wrong: on the error output, or in the log of the app. The HTTP server has much to say that is not wrong, and is heard only then.
 *
 * @internal
 */
final class ErrorLog extends AbstractLogger
{
    private const array WRONG = [LogLevel::ERROR, LogLevel::CRITICAL, LogLevel::ALERT, LogLevel::EMERGENCY];

    public function __construct(private readonly ?LoggerInterface $to = null)
    {
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if ($this->to === null) {
            error_log((string) $message);
        } elseif (in_array($level, self::WRONG, true)) {
            $this->to->log($level, $message, $context);
        }
    }

    public static function describe(\Throwable $error): string
    {
        return sprintf('%s: %s (%s:%d)', $error::class, $error->getMessage(), $error->getFile(), $error->getLine());
    }
}
