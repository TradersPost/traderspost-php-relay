<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\Cancellation;
use Amp\DeferredCancellation;
use Revolt\EventLoop;
use TradersPost\Relay\Person;
use TradersPost\Relay\Refused;
use TradersPost\Streaming\Endpoint;
use TradersPost\Streaming\Subscription;

/**
 * A person, as this process knows them: their sign-ins, their live data and your own code for them.
 *
 * @internal
 */
final class Member
{
    public readonly Person $person;
    public readonly OwnCode $own;
    /** @var list<Session> */
    public array $sessions = [];
    /** How many devices are connected here, and since when there are none. */
    private int $devices = 0;
    private float $lastLeft = 0;
    /** @var array<string, Line> by endpoint */
    private array $lines = [];
    /** @var array<string, list<Subscription>> what your own code asked for, by endpoint */
    private array $owned = [];
    private readonly DeferredCancellation $over;

    public function __construct(public readonly People $people, public readonly string $key, string $accountId, string $name)
    {
        $this->over = new DeferredCancellation();
        $this->person = new Person($accountId, $name, $people->api->client(fn (): string => $this->token()[0]), $this->subscribe(...));
        $this->own = new OwnCode($this);
    }

    public function over(): Cancellation
    {
        return $this->over->getCancellation();
    }

    /** Ends everything for the person in this process. */
    public function end(int $code, string $reason): void
    {
        $this->disconnect($code, $reason);
        $this->over->cancel();
        $this->own->look();
    }

    /** Disconnects the devices, or those of one sign-in. */
    public function disconnect(int $code, string $reason, ?Session $of = null): void
    {
        foreach ($this->lines as $line) {
            $line->disconnect($code, $reason, $of);
        }
    }

    /**
     * A token of any sign-in of the person that is not over.
     *
     * @return array{string, Session}
     */
    public function token(): array
    {
        $last = Session::ended();

        foreach ($this->sessions as $who) {
            if ($who->ends <= $this->people->times->now()) {
                $this->people->sessions->drop($who);

                continue;
            }

            try {
                return [$who->accessToken(), $who];
            } catch (Refused $no) {
                $last = $no;

                if ($no->status === 401) {
                    $this->people->sessions->drop($who);
                }
            }
        }

        throw $last;
    }

    /** Puts a sign-in behind the others, so that another one is used first. */
    public function last(Session $who): void
    {
        $others = array_values(array_filter($this->sessions, static fn (Session $one): bool => $one !== $who));
        $this->sessions = count($others) < count($this->sessions) ? [...$others, $who] : $others;
    }

    // --- Its live data ----------------------------------------------------------------------------------------------------------------

    public function line(Endpoint $endpoint): Line
    {
        return $this->lines[$endpoint->value] ??= new Line($this, $endpoint);
    }

    public function arrived(): void
    {
        $this->devices++;
        $this->own->need();
    }

    /** What nobody needs any more ends a little later. */
    public function deviceLeft(): void
    {
        $this->devices--;
        $this->lastLeft = $this->people->times->now();
        EventLoop::unreference(EventLoop::delay($this->people->times->linger + 0.001, function (): void {
            $this->settle();
            $this->own->look();
        }));
    }

    /**
     * Whether your own code should run for the person.
     *
     * @phpstan-impure
     */
    public function wanted(): bool
    {
        return ! $this->over->isCancelled()
            && ($this->people->config->alwaysOn || $this->devices > 0 || $this->people->times->now() - $this->lastLeft < $this->people->times->linger);
    }

    /** Ends the connections to TradersPost that nobody needs. */
    private function settle(): void
    {
        foreach ($this->lines as $endpoint => $line) {
            if (($this->owned[$endpoint] ?? []) === [] && $line->unused()) {
                unset($this->lines[$endpoint]);
                $line->stop();
            }
        }
    }

    // --- What your own code asked for -------------------------------------------------------------------------------------------------

    private function subscribe(Subscription $subscription): void
    {
        if (! $this->own->runs()) {
            $this->people->log->warning('Nothing was subscribed: your own code does not run for this person here. Subscribe in start.');

            return;
        }

        $this->owned[$subscription->endpoint->value][] = $subscription;
        // A new line asks for all that is owned when it connects.
        $this->line($subscription->endpoint)->subscribe($subscription);
    }

    /** @return list<Subscription> */
    public function owned(Endpoint $endpoint): array
    {
        return $this->owned[$endpoint->value] ?? [];
    }

    public function ownCodeEnded(): void
    {
        $this->owned = [];

        foreach ($this->lines as $line) {
            $line->unsubscribeOwned();
        }

        $this->settle();
    }
}
