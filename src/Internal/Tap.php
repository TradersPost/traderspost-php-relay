<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\Cancellation;
use TradersPost\Streaming\Connection;
use TradersPost\Streaming\Connector;

/**
 * Sits between the SDK and the connection to TradersPost. The SDK keeps the connection: sessions, tickets, pings, renewals, and how fast commands
 * may come. Here the devices get the frames as they came, and their subscriptions go out as they asked for them.
 *
 * @internal
 */
final readonly class Tap implements Connector
{
    public function __construct(private Connector $inner, private Line $line)
    {
    }

    public function connect(string $url, #[\SensitiveParameter] string $ticket, string $subprotocol, ?Cancellation $cancellation = null): Connection
    {
        return new class ($this->inner->connect($url, $ticket, $subprotocol, $cancellation), $this->line) implements Connection {
            public function __construct(private readonly Connection $inner, private readonly Line $line)
            {
            }

            public function receive(?Cancellation $cancellation = null): ?string
            {
                $text = $this->inner->receive($cancellation);

                if ($text !== null) {
                    $this->line->heard($text);
                }

                return $text;
            }

            public function send(string $text): void
            {
                $text = $this->line->command($text);

                if ($text !== null) {
                    $this->inner->send($text);
                }
            }

            public function close(int $code = 1000): void
            {
                $this->inner->close($code);
            }

            public function isClosed(): bool
            {
                return $this->inner->isClosed();
            }

            public function closeCode(): ?int
            {
                return $this->inner->closeCode();
            }
        };
    }
}
