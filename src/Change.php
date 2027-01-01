<?php

declare(strict_types=1);

namespace TradersPost\Relay;

/** A call of the client that changes something. */
final class Change
{
    /**
     * @param string $body   what is sent: `Config::$before` may change it
     * @param int    $status what TradersPost answered, for `Config::$after`
     */
    public function __construct(
        public readonly Person $who,
        public readonly string $method,
        public readonly string $path,
        public string $body,
        public int $status = 0,
        public string $answer = '',
    ) {
    }
}
