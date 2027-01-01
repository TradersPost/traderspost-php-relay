<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Future;
use Amp\Pipeline\Queue;
use Amp\TimeoutCancellation;
use Closure;
use TradersPost\Streaming\Message\Message;

use function Amp\async;
use function Amp\delay;

/**
 * Your own code runs for a person while it is wanted, and in one process at a time.
 *
 * @internal
 */
final class OwnCode
{
    /** What it may be behind. */
    private const int BEHIND = 8192;

    /** Whether somebody here sees to it that it runs, in this process or another. */
    private bool $working = false;
    /** @var Future<void>|null while it runs here */
    private ?Future $running = null;
    private ?DeferredCancellation $stop = null;
    private DeferredCancellation $waiting;
    /** @var Queue<Message>|null it has a queue of its own, so slow code holds up no device */
    private ?Queue $heard = null;
    private int $behind = 0;

    public function __construct(private readonly Member $member)
    {
        $this->waiting = new DeferredCancellation();
    }

    public function runs(): bool
    {
        return $this->stop !== null;
    }

    /** Sees to it that it runs somewhere. */
    public function need(): void
    {
        $config = $this->member->people->config;

        if ($config->start !== null && $config->happened !== null && ! $this->working && ! $this->member->over()->isRequested()) {
            $this->working = true;
            $this->member->people->work($this->work(...));
        }
    }

    /** Looks at once whether it is still wanted. */
    public function look(): void
    {
        $this->waiting->cancel();
    }

    public function hear(Message $message): void
    {
        if ($this->heard === null) {
            return;
        }

        if ($this->behind >= self::BEHIND) {
            $this->member->people->log->error("Your own code is too slow: a message of type {$message->type()} was dropped");

            return;
        }

        $this->behind++;
        $this->heard->pushAsync($message)->ignore();
    }

    /**
     * Goes on for as long as it is wanted. This process needs the claim. The others ask for the claim too, and get it when this one gives it back
     * or dies.
     */
    private function work(): void
    {
        $vault = $this->member->people->vault;
        $times = $this->member->people->times;
        $log = $this->member->people->log;
        $key = 'own/' . Secret::hash($this->member->key);
        $holder = Secret::make();
        $claimed = 0.0;

        while (true) {
            $this->waiting = new DeferredCancellation();

            if (! $this->member->wanted()) {
                if ($this->stop === null) {
                    $this->working = false;

                    return;
                }

                $this->end($key, $holder);

                continue;
            }

            $asked = $times->now();

            try {
                $mine = $vault->claim($key, $holder, $times->claimLasts);
                $claimed = $mine ? $asked : $claimed;
            } catch (StoreFailed $failed) {
                $log->warning('The store did not say who runs your own code: ' . $failed->getPrevious()?->getMessage());
                // Nobody else gets the claim before it is over. It stops while there is time to ask once more.
                $mine = $this->stop !== null && $times->now() - $claimed < $times->claimLasts - $times->claimEvery - Times::STORE;
            }

            if ($mine && $this->stop === null && $this->member->wanted()) {
                $this->begin();
            } elseif (! $mine && $this->stop !== null) {
                $this->end($key, $holder);
            }

            try {
                delay($times->claimEvery, cancellation: $this->waiting->getCancellation());
            } catch (CancelledException) {
                // something changed
            }
        }
    }

    private function begin(): void
    {
        $this->stop = new DeferredCancellation();
        $this->heard = new Queue(self::BEHIND);
        $this->behind = 0;
        $heard = $this->heard->iterate();
        $stop = $this->stop->getCancellation();
        $who = $this->member->person;
        $config = $this->member->people->config;

        $this->running = async(function () use ($heard, $stop, $who, $config): void {
            $this->guard($stop, static fn () => $config->start?->__invoke($who));

            try {
                while ($heard->continue($stop)) {
                    $this->behind--;
                    $message = $heard->getValue();
                    $this->guard($stop, static fn () => $config->happened?->__invoke($who, $message, $stop));
                    $stop->throwIfRequested();
                }
            } catch (CancelledException) {
                // it must stop
            }
        });
    }

    /** The claim stays until your own code has stopped. Otherwise two processes could do the same. */
    private function end(string $key, string $holder): void
    {
        $vault = $this->member->people->vault;
        $times = $this->member->people->times;
        $log = $this->member->people->log;
        $this->stop?->cancel();

        while ($this->running !== null && ! $this->running->isComplete()) {
            try {
                $this->running->await(new TimeoutCancellation($times->claimEvery));
            } catch (CancelledException) {
                try {
                    $slow = $vault->claim($key, $holder, $times->claimLasts) ? null : 'it has the claim';
                } catch (StoreFailed $failed) {
                    $slow = $failed->getPrevious()?->getMessage();
                }

                if ($slow !== null) {
                    $log->error('Your own code is slow to stop, and may run in another process by now: ' . $slow);
                }
            }
        }

        $this->stop = $this->running = $this->heard = null;
        $this->member->ownCodeEnded();
        $vault->giveBack($key, $holder);
    }

    /** Keeps the server up when your own code fails. */
    private function guard(Cancellation $stop, Closure $do): void
    {
        try {
            $do();
        } catch (\Throwable $error) {
            if (! ($error instanceof CancelledException && $stop->isRequested())) {
                $this->member->people->log->error('Your own code failed: ' . ErrorLog::describe($error));
            }
        }
    }
}
