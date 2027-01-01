<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Future;
use Closure;
use Psr\Log\LoggerInterface;
use TradersPost\Exception\AuthenticationException;
use TradersPost\Relay\Config;
use TradersPost\Relay\Refused;

use function Amp\async;
use function Amp\delay;

/**
 * Who is there. Two sign-ins share only when they are for the same account and with the same permissions.
 *
 * @internal
 */
final class People
{
    public readonly Sessions $sessions;
    /** @var array<string, Member> */
    private array $members = [];
    private readonly DeferredCancellation $stopping;
    /** @var array<int, Future<void>> what must end before the process does */
    private array $working = [];

    public function __construct(
        public readonly Config $config,
        public readonly Api $api,
        public readonly Vault $vault,
        public readonly Times $times,
        public readonly LoggerInterface $log,
    ) {
        $this->sessions = new Sessions($api, $vault, $times, $log, $this->left(...));
        $this->stopping = new DeferredCancellation();

        if ($config->alwaysOn) {
            $this->work($this->watch(...));
        }
    }

    public function stopped(): bool
    {
        return $this->stopping->isCancelled();
    }

    /** Ends all live data, and waits until your own code has stopped. */
    public function stop(): void
    {
        $this->stopping->cancel();

        foreach ($this->members as $member) {
            $member->end(Device::RESTART, 'going_away');
        }

        Future\awaitAll($this->working);
    }

    /** @param Closure(): void $do */
    public function work(Closure $do): void
    {
        $work = async(function () use ($do): void {
            try {
                $do();
            } catch (\Throwable $error) {
                $this->log->critical('This server has a fault, and does not run your own code for somebody: ' . ErrorLog::describe($error));
            }
        });
        $this->working[spl_object_id($work)] = $work;
        $work->finally(function () use ($work): void {
            unset($this->working[spl_object_id($work)]);
        })->ignore();
    }

    /** The person of a sign-in. */
    public function joined(Session $who): Member
    {
        if ($who->over || $this->stopped()) {
            throw $who->over ? Session::ended() : new Refused(503, 'not_ready', 'Nothing was sent. Try again in a moment.');
        }

        if ($who->member !== null) {
            return $who->member;
        }

        $who->joining ??= new Together(fn (): Member => $this->join($who));

        return $who->joining->run();
    }

    /** For a server that is always on, which has nobody that waits for it. */
    public function joinSoon(Session $who): void
    {
        async(function () use ($who): void {
            try {
                $this->joined($who);
            } catch (\Throwable $error) {
                if ($error instanceof AuthenticationException || $error->getPrevious() instanceof AuthenticationException) {
                    $this->sessions->forget($who);
                } elseif (! $this->stopped()) {
                    $this->log->warning('Your own code does not run yet for somebody, and is tried again: ' . ErrorLog::describe($error));
                }
            }
        });
    }

    private function join(Session $who): Member
    {
        /** @var array{id: string, name: string}|null $account */
        $account = $this->vault->load($who->personAt());

        // Asked once for a sign-in, and then in the store.
        if ($account === null) {
            $asked = $this->api->client($who->accessToken(...))->account()->get();
            $account = ['id' => $asked->getId() ?? '', 'name' => $asked->getName() ?? ''];
            $this->vault->save($who->personAt(), $account, $who->ends);
        }

        // It may have ended meanwhile.
        if ($who->over || $this->stopped()) {
            throw Session::ended();
        }

        $may = $who->scopes;
        sort($may);
        $key = $account['id'] . ' ' . implode(' ', $may);
        $member = $this->members[$key] ??= new Member($this, $key, $account['id'], $account['name']);
        $member->sessions[] = $who;
        $who->member = $member;

        if ($this->config->alwaysOn) {
            $member->own->need();
        }

        return $member;
    }

    /** Ends the live data of a sign-in. The other devices of the person go on, and nothing is left when there are none. */
    private function left(Session $who): void
    {
        $who->over = true;
        $member = $who->member;
        $who->member = null;

        if ($member === null) {
            return;
        }

        $member->sessions = array_values(array_filter($member->sessions, static fn (Session $one): bool => $one !== $who));
        $member->disconnect(Device::REMOVED, 'access_removed', $who);

        if ($member->sessions === []) {
            unset($this->members[$member->key]);
            $member->end(Device::REMOVED, 'access_removed');
        }
    }

    /**
     * For a server that is always on: it finds everybody who is signed in, when it starts and then once a minute, as they may have signed in or
     * out in another process.
     */
    private function watch(): void
    {
        while (! $this->stopped()) {
            try {
                $this->look();
            } catch (StoreFailed $failed) {
                $this->log->warning('The store did not say who is signed in: ' . $failed->getPrevious()?->getMessage());
            }

            try {
                delay($this->times->checkEvery, cancellation: $this->stopping->getCancellation());
            } catch (CancelledException) {
                return;
            }
        }
    }

    private function look(): void
    {
        // Those that are known before the store is asked: one that comes meanwhile is not gone.
        $gone = $this->sessions->known();

        foreach ($this->vault->keys('session/') as $key) {
            unset($gone[$key]);

            if ($this->stopped()) {
                return;
            }

            $who = $this->sessions->find(substr($key, strlen('session/')));

            if ($who !== null) {
                $this->joinSoon($who);
            }
        }

        foreach ($gone as $who) {
            $this->sessions->drop($who);
        }
    }
}
