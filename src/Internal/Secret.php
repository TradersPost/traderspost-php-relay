<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

/** @internal */
final class Secret
{
    public static function make(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** What stands for a secret in the store, so that a look in the store gives nobody the secret. */
    public static function hash(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }
}
