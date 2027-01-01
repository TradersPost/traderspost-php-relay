<?php

declare(strict_types=1);

namespace TradersPost\Relay;

/** A call that the client may make. */
final readonly class Allow
{
    /** @param string $path a regular expression for the whole path, such as `/v1/connection-accounts/[^/]+/orders` */
    public function __construct(public string $method, public string $path)
    {
        if (@preg_match($this->pattern(), '') === false) {
            throw new \InvalidArgumentException("This is not a regular expression: {$path}");
        }
    }

    public function matches(string $method, string $path): bool
    {
        return $method === $this->method && preg_match($this->pattern(), $path) === 1;
    }

    private function pattern(): string
    {
        return '{\A(?:' . $this->path . ')\z}';
    }
}
