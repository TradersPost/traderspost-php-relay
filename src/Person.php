<?php

declare(strict_types=1);

namespace TradersPost\Relay;

use Closure;
use TradersPost\Client;
use TradersPost\Streaming\Subscription;

/** A TradersPost account that is signed in, with the permissions it gave, on one or more devices. */
final readonly class Person
{
    /**
     * @internal
     *
     * @param Client                      $client    the SDK for this person, for your own calls
     * @param Closure(Subscription): void $subscribe
     */
    public function __construct(public string $accountId, public string $name, public Client $client, private Closure $subscribe)
    {
    }

    /** Gets your own code live data, which `Config::$happened` is told. Call it in `Config::$start`, or later while your own code runs. */
    public function subscribe(Subscription $subscription): void
    {
        ($this->subscribe)($subscription);
    }
}
