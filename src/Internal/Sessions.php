<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\Http\Server\Request;
use Closure;
use Psr\Log\LoggerInterface;
use TradersPost\Relay\Refused;

/**
 * Knows the sign-ins. They are in the store, and those that this process used are here too.
 *
 * @internal
 */
final class Sessions
{
    /** @var array<string, Session> */
    private array $known = [];

    /** @param Closure(Session): void $left told when a sign-in is over, or not wanted here any more */
    public function __construct(
        private readonly Api $api,
        private readonly Vault $vault,
        private readonly Times $times,
        private readonly LoggerInterface $log,
        private readonly Closure $left,
    ) {
    }

    /** Who sent the request. It is a 401 when nobody is signed in. */
    public function of(Request $request): Session
    {
        $who = preg_match('~\ABearer +(\S+)\z~i', $request->getHeader('Authorization') ?? '', $found) === 1 ? $this->find(Secret::hash($found[1])) : null;

        return $who ?? throw new Refused(401, 'unauthorized', 'Sign in first.');
    }

    /** A sign-in by its key, or null when there is none. What this process knows is compared with the store once a minute, or `$now`. */
    public function find(string $key, bool $now = false): ?Session
    {
        $who = $this->known[$key] ?? null;

        if ($who !== null && $who->ends <= $this->times->now()) {
            $this->drop($who);

            return null;
        }

        if ($who !== null && ! $now && $this->times->now() - $who->checked < $this->times->checkEvery) {
            return $who;
        }

        try {
            $is = $this->vault->load('session/' . $key);
        } catch (StoreFailed $failed) {
            if ($who === null) {
                throw $failed;
            }

            $this->log->warning('The store did not say whether a sign-in still counts, so it does: ' . $failed->getPrevious()?->getMessage());

            return $who;
        }

        if ($is === null) {
            if ($who !== null) {
                $this->drop($who);
            }

            return null;
        }

        return $this->remember($key, $is);
    }

    /**
     * Makes the one session of this process for a sign-in. Two would renew the same token.
     *
     * @param array<string, mixed> $is as the store has it
     */
    public function remember(string $key, #[\SensitiveParameter] array $is): Session
    {
        foreach ($this->known as $one) {
            if ($one->ends <= $this->times->now()) {
                $this->drop($one);
            }
        }

        if (isset($this->known[$key])) {
            $this->known[$key]->checked = $this->times->now();

            return $this->known[$key];
        }

        /** @var array{app: array<string, string>, tokens: array{access: string, refresh: ?string, scopes: list<string>, ends: ?int}, scopes: list<string>, ends: int} $is */
        $app = Registered::fromArray($is['app']);
        $tokens = Tokens::fromArray($is['tokens']);

        return $this->known[$key] = new Session($key, $app, $tokens, $is['scopes'], $is['ends'], $this->api, $this->vault, $this->times, $this->log);
    }

    /** Ends a sign-in, here and in the store. The other processes find out within a minute. */
    public function forget(Session $who): void
    {
        foreach ([$who->at(), $who->personAt()] as $key) {
            try {
                $this->vault->delete($key);
            } catch (StoreFailed $failed) {
                $this->log->warning('A sign-in that is over is still in the store: ' . $failed->getPrevious()?->getMessage());
            }
        }

        $this->drop($who);
    }

    /** Ends a sign-in in this process. */
    public function drop(Session $who): void
    {
        if (($this->known[$who->key] ?? null) === $who) {
            unset($this->known[$who->key]);
        }

        ($this->left)($who);
    }

    /** @return array<string, Session> those that this process knows, by their key in the store */
    public function known(): array
    {
        $all = [];

        foreach ($this->known as $who) {
            $all[$who->at()] = $who;
        }

        return $all;
    }
}
