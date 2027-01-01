<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

/** @internal */
final class DeviceSubscription
{
    public string $standIn = '';
    /** The id of the command that the SDK sent for it, and the id that TradersPost gave it. A resync gives it others. */
    public string $sent = '';
    public string $known = '';
    public bool $again = false;
    public float $resynced = 0;

    /**
     * @param string $id    what the device calls it
     * @param mixed  $asked the id of the command of the device
     */
    public function __construct(
        public readonly Device $device,
        public readonly string $id,
        public readonly mixed $asked,
        public readonly \stdClass $command,
    ) {
    }
}
