<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Psr\Log\LoggerInterface;
use TradersPost\Exception\AuthenticationException;
use TradersPost\Exception\TradersPostException;
use TradersPost\Streaming\AmpConnector;
use TradersPost\Streaming\Endpoint;
use TradersPost\Streaming\Message\AccessChanged;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\Reconnecting;
use TradersPost\Streaming\Message\Subscribed;
use TradersPost\Streaming\StopReason;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamException;
use TradersPost\Streaming\Subscription;

use function Amp\async;
use function Amp\delay;

/**
 * One connection to TradersPost, for one kind of data of one person.
 *
 * All of their devices on this process and your own code share it. What a device subscribes to stays its own, so TradersPost sends each its own
 * snapshot. Your own code gets the messages of the SDK. The devices get the frames as they came, see `Tap`.
 *
 * @internal
 */
final class Line
{
    private const float LONGEST_WAIT = 30;
    /** What the SDK is told to subscribe to for a device. `Tap` puts what the device asked for in its place. */
    private const string STAND_IN = 'traderspost-relay-';

    private ?Stream $stream = null;
    /** The sign-in whose token this connection was opened with. */
    private ?Session $using = null;
    private ?\stdClass $hello = null;
    /** @var DeferredFuture<mixed> done when there is a hello */
    private DeferredFuture $ready;
    /** @var array<int, Device> */
    private array $devices = [];
    /** When the last device left. */
    private float $lastLeft = 0;
    private int $count = 0;
    /** @var array<string, DeviceSubscription> those of devices, by their stand-in */
    private array $asked = [];
    /** @var array<string, DeviceSubscription> by the id of the command that the SDK sent */
    private array $sent = [];
    /** @var array<string, DeviceSubscription> by the id that TradersPost gave them */
    private array $known = [];
    /** @var array<string, true> those of your own code, by the id of the command */
    private array $own = [];
    /** @var array<string, true> and by the id that TradersPost gave them */
    private array $ownKnown = [];
    private readonly DeferredCancellation $stop;
    private readonly LoggerInterface $log;
    private readonly Times $times;

    public function __construct(private readonly Member $member, private readonly Endpoint $endpoint)
    {
        $this->log = $member->people->log;
        $this->times = $member->people->times;
        $this->stop = new DeferredCancellation();
        $this->ready = new DeferredFuture();
        $member->over()->subscribe($this->stop(...));
        async($this->run(...))->ignore();
    }

    public function stop(): void
    {
        $this->stop->cancel();
    }

    /** Keeps the connection. The SDK connects again by itself, and this does when the SDK gives up, such as when the sign-in it used is over. */
    private function run(): void
    {
        $stopped = $this->stop->getCancellation();

        for ($failures = 0; ! $stopped->isRequested(); $failures++) {
            $started = $this->times->now();

            try {
                foreach ($this->open()->messages($stopped) as $message) {
                    $this->take($message);
                }
            } catch (TradersPostException $error) {
                $this->log->warning("The {$this->endpoint->value} connection to TradersPost ended: {$error->getMessage()}");
                $this->another($error);
            } catch (\Throwable $error) {
                $this->log->error("The {$this->endpoint->value} connection to TradersPost ended: " . ErrorLog::describe($error));
            }

            $this->stream = null;
            $this->disconnect(Device::RESTART, 'going_away');
            $failures = $this->times->now() - $started > self::LONGEST_WAIT ? 0 : $failures;

            try {
                delay(min(self::LONGEST_WAIT, 2 ** min($failures, 5)), cancellation: $stopped);
            } catch (CancelledException) {
                break;
            }
        }
    }

    private function open(): Stream
    {
        $people = $this->member->people;
        $client = $people->api->client(function (): string {
            [$token, $this->using] = $this->member->token();

            return $token;
        });
        // The SDK wants a subscription to open a stream, and ends it when the last one was refused. A device first connects and then subscribes, so
        // there is one that is never sent.
        $this->stream = Stream::open($client, [$this->standIn('nobody')], connector: new Tap(new AmpConnector(), $this), httpClient: $people->api->http);
        $this->own = $this->ownKnown = [];

        foreach ($this->member->owned($this->endpoint) as $one) {
            $this->own[$this->stream->subscribe($one)] = true;
        }

        return $this->stream;
    }

    private function standIn(string $name): Subscription
    {
        $name = self::STAND_IN . $name;

        return match ($this->endpoint) {
            Endpoint::Market => Subscription::quotes([$name]),
            Endpoint::Trading => Subscription::trade([$name]),
            Endpoint::Events => Subscription::appEvents([$name]),
        };
    }

    /** Moves on to another device of the person when TradersPost does not take the sign-in of this one any more. */
    private function another(TradersPostException $error): void
    {
        if ($this->using !== null && $error instanceof AuthenticationException) {
            $this->member->people->sessions->forget($this->using);
        } elseif ($this->using !== null && $error instanceof StreamException && $error->reason === StopReason::AccessRemoved) {
            $this->member->last($this->using);
        }
    }

    // --- For your own code ------------------------------------------------------------------------------------------------------------

    public function subscribe(Subscription $one): void
    {
        try {
            // Without a stream it is asked for when there is one.
            if ($this->stream !== null) {
                $this->own[$this->stream->subscribe($one)] = true;
            }
        } catch (\LogicException) {
            // The stream has just ended, and the next one asks for it.
        }
    }

    public function unsubscribeOwned(): void
    {
        foreach (array_keys($this->own) as $id) {
            $this->stream?->unsubscribe($id);
        }

        $this->own = $this->ownKnown = [];
    }

    private function take(Message $message): void
    {
        if ($message instanceof Reconnecting) {
            $this->log->warning("The {$this->endpoint->value} connection to TradersPost was lost, and is made again: {$message->reason()}");
            $this->ownKnown = [];
            // The devices would think that they are connected, with prices that are old. They connect again, and get a snapshot.
            $message->closeCode() === Device::IDLE ? $this->disconnect(Device::IDLE, 'idle') : $this->disconnect(Device::RESTART, 'going_away');
        } elseif ($message instanceof Subscribed) {
            if (isset($this->own[$message->requestId() ?? ''])) {
                $this->ownKnown[$message->subscriptionId() ?? ''] = true;
            }
        } elseif ($this->ownKnown !== []) {
            $ids = $message->raw['subscriptions'] ?? [];

            if ($message instanceof AccessChanged || (is_array($ids) && array_any($ids, fn (mixed $id): bool => is_string($id) && isset($this->ownKnown[$id])))) {
                $this->member->own->hear($message);
            }
        }
    }

    // --- For the devices --------------------------------------------------------------------------------------------------------------

    /** @return Future<mixed> done when the device can be greeted */
    public function join(Device $device): Future
    {
        $this->devices[spl_object_id($device)] = $device;

        return $this->ready->getFuture();
    }

    /** What TradersPost said when it greeted this server, or null when the connection was lost again. */
    public function hello(): ?\stdClass
    {
        return $this->hello === null ? null : clone $this->hello;
    }

    public function leave(Device $device): void
    {
        unset($this->devices[spl_object_id($device)]);

        foreach ($device->subscriptions as $one) {
            $this->unsubscribe($one);
        }

        $this->lastLeft = $this->times->now();
    }

    public function unused(): bool
    {
        return $this->devices === [] && $this->times->now() - $this->lastLeft >= $this->times->linger;
    }

    /** Disconnects the devices, or those of one sign-in. */
    public function disconnect(int $code, string $reason, ?Session $of = null): void
    {
        foreach ($this->devices as $device) {
            if ($of === null || $device->who === $of) {
                $device->end($code, $reason);
            }
        }

        if ($of === null) {
            // What TradersPost called them ends with the connection.
            $this->known = $this->sent = [];
            $this->hello = null;
            $this->ready = $this->ready->isComplete() ? new DeferredFuture() : $this->ready;
        }
    }

    /** Subscribes for a device, or once more for a resync. It says false when the connection was lost. */
    public function ask(DeviceSubscription $one): bool
    {
        if ($this->stream === null || $this->hello === null) {
            return false;
        }

        $one->standIn = self::STAND_IN . ++$this->count;
        $one->device->subscriptions[$one->id] = $this->asked[$one->standIn] = $one;

        try {
            $one->sent = $this->stream->subscribe($this->standIn((string) $this->count));
        } catch (\LogicException) {
            return false;
        }

        return true;
    }

    public function unsubscribe(DeviceSubscription $one): void
    {
        $this->stream?->unsubscribe($one->sent);
        $this->forget($one);
    }

    private function forget(DeviceSubscription $one): void
    {
        unset($this->asked[$one->standIn], $this->sent[$one->sent], $this->known[$one->known], $one->device->subscriptions[$one->id]);
    }

    /** What is sent to TradersPost in place of a command of the SDK, or null for nothing. */
    public function command(string $text): ?string
    {
        if (preg_match('~"(' . self::STAND_IN . '[a-z0-9]+)"~', $text, $found) !== 1) {
            return $text;
        }

        $one = $this->asked[$found[1]] ?? null;
        $command = json_decode($text);

        if ($one === null || ! $command instanceof \stdClass || ! is_string($command->id ?? null)) {
            return null;
        }

        $this->sent[$command->id] = $one;
        $asked = clone $one->command;
        $asked->id = $command->id;

        return Frame::encode($asked);
    }

    /** Gives a frame of TradersPost to the devices it is for. */
    public function heard(string $text): void
    {
        $frame = json_decode($text);

        if (! $frame instanceof \stdClass) {
            return;
        }

        switch ($frame->type ?? null) {
            case 'hello':
                $this->hello = $frame;

                if (! $this->ready->isComplete()) {
                    $this->ready->complete();
                }

                return;
            case 'subscribed':
                $this->subscribed($frame);

                return;
            case 'error':
                $this->refused($frame);

                return;
            case 'unsubscribed':
                $one = $this->known[Frame::string($frame, 'subscription_id')] ?? null;

                // Only one that ended by itself is news: the others were asked for, and are answered already.
                if ($one !== null) {
                    $this->forget($one);
                    $frame->subscription_id = $one->id;
                    unset($frame->id);
                    $one->device->write($frame);
                }

                return;
            case 'pong':
            case 'reauthorized':
            case 'goodbye':
                return;
            case 'access.changed':
                foreach ($this->devices as $device) {
                    $device->write($frame);
                }

                return;
            default:
                $this->event($frame);
        }
    }

    private function subscribed(\stdClass $frame): void
    {
        $one = $this->sent[Frame::string($frame, 'id')] ?? null;

        if ($one === null) {
            return;
        }

        $one->known = Frame::string($frame, 'subscription_id');
        $this->known[$one->known] = $one;

        // After a resync the device has its answer from the first time.
        if (! $one->again) {
            $frame->id = $one->asked;
            $frame->subscription_id = $one->id;
            $one->device->write($frame);
        }
    }

    private function refused(\stdClass $frame): void
    {
        $one = $this->sent[Frame::string($frame, 'id')] ?? null;

        if ($one === null) {
            $this->log->warning('TradersPost refused something: ' . Frame::string($frame, 'message'));

            return;
        }

        $this->forget($one);
        $frame->id = $one->asked;
        $one->device->write($frame);
    }

    private function event(\stdClass $frame): void
    {
        $theirs = [];
        $ids = [];

        foreach (is_array($frame->subscriptions ?? null) ? $frame->subscriptions : [] as $id) {
            $one = is_string($id) ? $this->known[$id] ?? null : null;

            if ($one !== null) {
                $theirs[spl_object_id($one->device)] = $one->device;
                $ids[spl_object_id($one->device)][] = $one->id;

                if ($one->again && ($frame->type ?? null) === 'snapshot') {
                    $frame->reason = 'client_requested';
                }
            }
        }

        foreach ($theirs as $key => $device) {
            $mine = clone $frame;
            $mine->subscriptions = $ids[$key];
            $device->number($mine);
            $device->write($mine);
        }
    }
}
