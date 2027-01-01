<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use TradersPost\Relay\Refused;

/**
 * The store did not answer. Not a 401, as the client would sign out.
 *
 * @internal
 */
final class StoreFailed extends Refused
{
    public function __construct(\Throwable $why)
    {
        parent::__construct(503, 'not_ready', 'Nothing was sent. Try again in a moment.', $why);
    }
}
