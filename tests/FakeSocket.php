<?php

declare(strict_types=1);

namespace TradersPost\Relay\Tests;

use Amp\DeferredFuture;
use Amp\Pipeline\ConcurrentIterator;
use Amp\Pipeline\Queue;
use Amp\TimeoutCancellation;
use Amp\Websocket\WebsocketClient;

/** TradersPost's end of a live connection. */
final class FakeSocket
{
    /** @var Queue<array<string, mixed>> */
    private Queue $queue;
    /** @var ConcurrentIterator<array<string, mixed>> */
    private ConcurrentIterator $asked;
    /** @var DeferredFuture<mixed> */
    private DeferredFuture $ended;
    private int $count = 0;
    /** What it refuses, by channel. */
    public string $refuses = '';

    public function __construct(private readonly WebsocketClient $socket, public readonly string $endpoint, public readonly string $token)
    {
        $this->queue = new Queue(100);
        $this->asked = $this->queue->iterate();
        $this->ended = new DeferredFuture();
    }

    public function serve(): void
    {
        $this->say(['type' => 'hello', 'protocol' => 'traderspost.stream.v1', 'session_id' => 'theirs', 'expires_at' => '2099-01-01T00:00:00Z', 'accounts' => [], 'sources' => []]);

        while (($message = $this->socket->receive()) !== null) {
            /** @var array<string, mixed> $asked */
            $asked = json_decode($message->buffer(), true);

            if ($asked['op'] === 'subscribe' && $asked['channels'] === [$this->refuses]) {
                $this->say(['type' => 'error', 'id' => $asked['id'], 'code' => 'not_found', 'message' => 'No such thing.']);
            } elseif ($asked['op'] === 'subscribe') {
                $asked['given'] = 'theirs-' . ++$this->count;
                $this->say(['type' => 'subscribed', 'id' => $asked['id'], 'subscription_id' => $asked['given'], 'channels' => $asked['channels'], 'accounts' => [], 'sources' => []]);
            }

            $this->queue->pushAsync($asked)->ignore();
        }

        $this->ended->complete();
    }

    /** @param array<string, mixed>|string $message */
    public function say(array|string $message): void
    {
        $this->socket->sendText(is_string($message) ? $message : (string) json_encode($message));
    }

    /**
     * The next command of this kind that the server sent.
     *
     * @return array<string, mixed>
     */
    public function next(string $op): array
    {
        while ($this->asked->continue(new TimeoutCancellation(5, "The server did not send {$op}"))) {
            if ($this->asked->getValue()['op'] === $op) {
                return $this->asked->getValue();
            }
        }

        throw new \RuntimeException('The connection is over.');
    }

    /** The id of the next subscription. */
    public function subscribed(): string
    {
        $given = $this->next('subscribe')['given'];

        return is_string($given) ? $given : '';
    }

    public function close(int $code = 1011, string $reason = ''): void
    {
        $this->socket->close($code, $reason);
    }

    /** Waits until the server has closed it. */
    public function over(): void
    {
        $this->ended->getFuture()->await(new TimeoutCancellation(5, "The {$this->endpoint} connection to TradersPost is still open"));
    }
}
