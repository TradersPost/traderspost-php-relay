<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\TimeoutCancellation;
use Amp\Websocket\WebsocketClient;
use Amp\Websocket\WebsocketException;
use Revolt\EventLoop;
use TradersPost\Streaming\Endpoint;

use function Amp\async;

/**
 * The connection of a device.
 *
 * @internal
 */
final class Device
{
    // The close codes of the stream of TradersPost.
    public const int CLOSED = 1000;
    public const int PROTOCOL = 4400;
    public const int SESSION_ENDED = 4401;
    public const int REMOVED = 4403;
    public const int IDLE = 4410;
    public const int RESTART = 4503;
    public const int BEHIND = 4509;

    /** A device shows this often that it may still see the account: TradersPost is asked with the token of that device. */
    private const int LASTS = 15 * 60;
    /** A device pings every 20 seconds or so. */
    private const int SILENT = 75;
    /** How long a device waits for the connection to TradersPost. */
    private const int HELLO = 10;
    /** What a device may be behind before it is cut off. It then connects again and gets a snapshot. */
    private const int MOST_UNSENT = 1024;
    private const int SLOWEST_WRITE = 10;
    /** TradersPost answers a repeated resync within 5 seconds with a refusal, and so does this server. */
    private const int RESYNC_EVERY = 5;

    /** @var array<string, DeviceSubscription> by what the device calls them */
    public array $subscriptions = [];
    private Line $line;
    private int $count = 0;
    /** @var array<string, int> each device gets numbers of its own, without the gaps that the messages of others would leave */
    private array $numbers = [];
    /** @var \SplQueue<string> */
    private \SplQueue $unsent;
    /** Since when one message is written, or null. */
    private ?float $writing = null;
    private readonly DeferredCancellation $ended;
    private int $code = self::CLOSED;
    private string $reason = '';
    /** @var array<string, string> what comes later, by name */
    private array $timers = [];

    public function __construct(
        public readonly Session $who,
        private readonly Member $member,
        private readonly Endpoint $endpoint,
        private readonly WebsocketClient $socket,
        private readonly Devices $devices,
    ) {
        $this->unsent = new \SplQueue();
        $this->ended = new DeferredCancellation();
    }

    public function serve(): void
    {
        // It can have ended since the device asked.
        if (! in_array($this->who, $this->member->sessions, true)) {
            $this->end(self::REMOVED, 'access_removed');
            $this->part();

            return;
        }

        $this->member->arrived();
        $this->line = $this->member->line($this->endpoint);
        $ready = $this->line->join($this);
        // Ends the device when its person signed out in another process.
        $this->timers['check'] = EventLoop::repeat($this->member->people->times->checkEvery, $this->check(...));
        $this->timers['slow'] = EventLoop::repeat(self::SLOWEST_WRITE / 2, function (): void {
            if ($this->writing !== null && microtime(true) - $this->writing > self::SLOWEST_WRITE) {
                $this->end(self::BEHIND, 'slow_consumer');
            }
        });

        try {
            $ready->await(new CompositeCancellation($this->ended->getCancellation(), new TimeoutCancellation(self::HELLO)));
            $this->renew();
            $this->greet();
            $this->read($this->ended->getCancellation());
        } catch (CancelledException) {
            // It waited for too long, or was ended: then this changes nothing.
            $this->end(self::RESTART, 'going_away');
        } catch (WebsocketException) {
            // the device is gone
        } catch (\Throwable $error) {
            $this->member->people->log->error('A device was disconnected: ' . ErrorLog::describe($error));
        } finally {
            array_map(EventLoop::cancel(...), $this->timers);
            $this->end(self::CLOSED, '');
            $this->line->leave($this);
            $this->member->deviceLeft();
            $this->part();
        }
    }

    private function check(): void
    {
        try {
            $this->member->people->sessions->find($this->who->key);
        } catch (StoreFailed) {
            // it is asked again
        }
    }

    public function end(int $code, string $reason): void
    {
        if (! $this->ended->isCancelled()) {
            [$this->code, $this->reason] = [$code, $reason];
            $this->unsent = new \SplQueue();
            $this->ended->cancel();
        }
    }

    /** Says why before it closes, as TradersPost does. */
    private function part(): void
    {
        if ($this->code !== self::CLOSED && ! $this->socket->isClosed()) {
            $goodbye = self::frame('goodbye', '', ['reason' => $this->reason] + ($this->code === self::RESTART ? ['reconnect_after_ms' => 1000] : []));

            try {
                async($this->socket->sendText(...), Frame::encode($goodbye))->await(new TimeoutCancellation(1));
            } catch (CancelledException | WebsocketException) {
                // it does not listen any more
            }
        }

        $this->socket->close($this->code, $this->reason);
    }

    /** It may go on for a while, as it showed that it is still signed in. */
    private function renew(): void
    {
        if (isset($this->timers['renew'])) {
            EventLoop::cancel($this->timers['renew']);
        }

        $this->timers['renew'] = EventLoop::delay(self::LASTS, fn () => $this->end(self::SESSION_ENDED, 'session_expired'));
    }

    private static function lasts(): string
    {
        return Frame::time(microtime(true) + self::LASTS);
    }

    private function greet(): void
    {
        $hello = $this->line->hello();

        if ($hello === null) {
            $this->end(self::RESTART, 'going_away'); // it was lost in the meantime

            return;
        }

        $hello->session_id = Secret::make();
        $hello->expires_at = self::lasts();
        $this->write($hello);
    }

    // --- What the device asks ---------------------------------------------------------------------------------------------------------

    private function read(Cancellation $ended): void
    {
        while (true) {
            $message = $this->socket->receive(new CompositeCancellation($ended, new TimeoutCancellation(self::SILENT)));

            if ($message === null) {
                return;
            }

            $asked = json_decode($message->buffer($ended));

            if (! $asked instanceof \stdClass) {
                $this->end(self::PROTOCOL, 'protocol_error');

                return;
            }

            $this->do($asked);
        }
    }

    private function do(\stdClass $asked): void
    {
        $id = $asked->id ?? null;
        $one = $this->subscriptions[Frame::string($asked, 'subscription_id')] ?? null;

        switch ($asked->op ?? null) {
            case 'visibility':
                return;
            case 'ping':
                $this->write(self::frame('pong', $id));

                return;
            case 'reauthorize':
                $this->reauthorize($id, Frame::string($asked, 'ticket'));

                return;
            case 'subscribe':
                if (! $this->line->ask(new DeviceSubscription($this, 'sub-' . ++$this->count, $id, $asked))) {
                    $this->end(self::RESTART, 'going_away');
                }

                return;
            case 'unsubscribe':
            case 'resync':
                if ($one === null) {
                    $this->refuse($id, 'not_found', 'There is no such subscription.');
                } elseif ($asked->op === 'unsubscribe') {
                    $this->line->unsubscribe($one);
                    $this->write(self::frame('unsubscribed', $id, ['subscription_id' => $one->id]));
                } elseif (microtime(true) - $one->resynced < self::RESYNC_EVERY) {
                    $this->refuse($id, 'rate_limited', 'Wait 5 seconds between two of these.');
                } else {
                    // Subscribed once more, which brings a snapshot for this device alone.
                    $this->line->unsubscribe($one);
                    $one->again = true;
                    $one->resynced = microtime(true);
                    $this->line->ask($one) || $this->end(self::RESTART, 'going_away');
                }

                return;
            default:
                $this->refuse($id, 'invalid_command', 'This server does not know this command.');
        }
    }

    private function reauthorize(mixed $id, #[\SensitiveParameter] string $ticket): void
    {
        try {
            $who = $this->devices->take($ticket, $this->endpoint->value);
        } catch (StoreFailed $failed) {
            $this->member->people->log->warning('A device could not show that it is still signed in: ' . $failed->getPrevious()?->getMessage());
            $who = null;
        }

        if ($who !== $this->who) {
            $this->refuse($id, 'invalid_ticket', 'Open a new streaming session.');

            return;
        }

        $this->renew();
        $this->write(self::frame('reauthorized', $id, ['expires_at' => self::lasts()]));
    }

    // --- What the device gets ---------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $more */
    private static function frame(string $type, mixed $id, array $more = []): \stdClass
    {
        return (object) (['type' => $type, 'ts' => Frame::time(microtime(true))] + ($id === null || $id === '' ? [] : ['id' => $id]) + $more);
    }

    private function refuse(mixed $id, string $code, string $message): void
    {
        $this->write(self::frame('error', $id, ['code' => $code, 'message' => $message]));
    }

    /** Gives orders and positions the next number of their account. The parts of a snapshot share one. */
    public function number(\stdClass $frame): void
    {
        if (! isset($frame->seq)) {
            return;
        }

        $context = ($frame->context ?? null) instanceof \stdClass ? $frame->context : new \stdClass();
        $key = Frame::string($context, 'connection_account_id') . ' ' . Frame::string($context, 'mode') . ' ' . Frame::string($frame, 'channel');

        if (! is_int($frame->part ?? null) || $frame->part < 2) {
            $this->numbers[$key] = ($this->numbers[$key] ?? 0) + 1;
        }

        $frame->seq = $this->numbers[$key] ?? 0;
    }

    /** It never waits: one slow device must not hold up the others. */
    public function write(\stdClass $frame): void
    {
        if ($this->ended->isCancelled()) {
            return;
        }

        if (count($this->unsent) >= self::MOST_UNSENT) {
            $this->end(self::BEHIND, 'slow_consumer');

            return;
        }

        $this->unsent->enqueue(Frame::encode($frame));

        if ($this->writing === null) {
            $this->writing = microtime(true);
            EventLoop::queue($this->writeAll(...));
        }
    }

    private function writeAll(): void
    {
        try {
            while (! $this->unsent->isEmpty()) {
                $this->writing = microtime(true);
                $this->socket->sendText($this->unsent->dequeue());
            }
        } catch (WebsocketException) {
            $this->end(self::CLOSED, ''); // the device is gone
        } finally {
            $this->writing = null;
        }
    }
}
