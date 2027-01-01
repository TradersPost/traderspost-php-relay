<?php

declare(strict_types=1);

namespace TradersPost\Relay\Tests;

use Amp\TimeoutCancellation;
use Amp\Websocket\Client\WebsocketConnection;
use PHPUnit\Framework\Assert;

/** The live connection of a device. */
final readonly class Phone
{
    public function __construct(private WebsocketConnection $socket)
    {
    }

    /** @return array<string, mixed> */
    public function next(): array
    {
        /** @var array<string, mixed> */
        return json_decode($this->text(), true);
    }

    public function text(): string
    {
        $message = $this->socket->receive(new TimeoutCancellation(5, 'The device got no message'));
        Assert::assertNotNull($message, 'The device was disconnected.');

        return $message->buffer();
    }

    /** @param array<string, mixed> $command */
    public function ask(array $command): void
    {
        $this->socket->sendText((string) json_encode($command));
    }

    /**
     * @param list<string>         $channels
     * @param array<string, mixed> $more
     */
    public function subscribe(array $channels, array $more = []): string
    {
        $this->ask(['op' => 'subscribe', 'id' => 'mine', 'channels' => $channels] + $more);
        $got = $this->next();
        Assert::assertSame(['subscribed', 'mine'], [$got['type'], $got['id']]);
        Assert::assertIsString($got['subscription_id']);

        return $got['subscription_id'];
    }

    /** Reads until the end, and says with which code. */
    public function closed(): int
    {
        while ($this->socket->receive(new TimeoutCancellation(5, 'The device is still connected')) !== null) {
            // what came before the end
        }

        return $this->socket->getCloseInfo()->getCode();
    }

    public function close(): void
    {
        $this->socket->close();
    }
}
