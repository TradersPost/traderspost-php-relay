<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

/**
 * How long things last, in seconds. Shorter in the tests, which can also put the clock ahead.
 *
 * @internal
 */
final class Times
{
    public const int SIGN_IN = 600;
    public const int SESSION = 30 * 24 * 3600;
    /** TradersPost deletes an app that nobody signed in to for 30 days. */
    public const int REGISTERED = 29 * 24 * 3600;
    /** A token that ends this soon is renewed first. */
    public const int RENEW_BEFORE = 60;
    /** A call to TradersPost. */
    public const int CALL = 30;
    /** A question to the store. */
    public const int STORE = 10;
    /** A renewal is one call, a look in the store and a few tries to save, and no other process renews meanwhile. */
    public const int RENEWAL = self::CALL + 4 * self::STORE;

    public function __construct(
        /** How long a connection to TradersPost stays when the last device left. A page that is loaded again, or a short loss, then costs nothing. */
        public readonly float $linger = 30,
        /** A process that dies without a word keeps its people this long. Then another process goes on. */
        public readonly float $claimLasts = 60,
        public readonly float $claimEvery = 15,
        /** How long a process goes on with a sign-in that ended in another one. */
        public readonly float $checkEvery = 60,
        public float $ahead = 0,
    ) {
    }

    public function now(): float
    {
        return microtime(true) + $this->ahead;
    }
}
