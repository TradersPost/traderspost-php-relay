<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\Future;
use Closure;

use function Amp\async;

/**
 * Does something once for all who ask for it at the same time.
 *
 * @internal
 *
 * @template T
 */
final class Together
{
    /** @var Future<T>|null */
    private ?Future $running = null;

    /** @param Closure(): T $do */
    public function __construct(private readonly Closure $do)
    {
    }

    /** @return T */
    public function run(): mixed
    {
        /** @var Future<T> $running */
        $running = $this->running ??= async(function (): mixed {
            try {
                return ($this->do)();
            } finally {
                $this->running = null;
            }
        });

        return $running->await();
    }
}
