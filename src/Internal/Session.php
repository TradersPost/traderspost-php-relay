<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Psr\Log\LoggerInterface;
use TradersPost\Exception\TradersPostException;
use TradersPost\OAuth\OAuthException;
use TradersPost\Relay\Refused;

use function Amp\delay;

/**
 * A device that is signed in, as this process knows it. The store has the truth.
 *
 * @internal
 */
final class Session
{
    public float $checked;
    public ?Member $member = null;
    /** One that is over joins nobody. */
    public bool $over = false;
    /** @var Together<Member>|null looks up the person */
    public ?Together $joining = null;
    /** @var Together<string> */
    private readonly Together $renewing;

    /** @param list<string> $scopes */
    public function __construct(
        public readonly string $key,
        public readonly Registered $app,
        private Tokens $tokens,
        public readonly array $scopes,
        public readonly float $ends,
        private readonly Api $api,
        private readonly Vault $vault,
        private readonly Times $times,
        private readonly LoggerInterface $log,
    ) {
        $this->checked = $times->now();
        $this->renewing = new Together(fn (): string => $vault->alone('renew/' . $key, Times::RENEWAL, $this->renew(...)));
    }

    public function at(): string
    {
        return 'session/' . $this->key;
    }

    public function personAt(): string
    {
        return 'person/' . $this->key;
    }

    public static function ended(): Refused
    {
        return new Refused(401, 'unauthorized', 'The sign-in has ended. Sign in again.');
    }

    /**
     * The token for TradersPost, renewed when it is about to end. After a renewal the access token from before works until its own end, so
     * another process can go on with it.
     */
    public function accessToken(): string
    {
        return $this->tokens->expired($this->times->now()) ? $this->renewing->run() : $this->tokens->access;
    }

    /** Only with the claim, as a refresh token works once. */
    private function renew(): string
    {
        /** @var array{app: array<string, string>, tokens: array{access: string, refresh: ?string, scopes: list<string>, ends: ?int}, scopes: list<string>, ends: int}|null $now */
        $now = $this->vault->load($this->at());

        if ($now === null) {
            throw self::ended();
        }

        $this->tokens = Tokens::fromArray($now['tokens']);

        if (! $this->tokens->expired($this->times->now())) {
            return $this->tokens->access; // another process renewed it
        }

        if ($this->tokens->refresh === null) {
            throw self::ended();
        }

        try {
            $this->tokens = Tokens::of($this->api->oauth($this->app)->refresh($this->tokens->refresh));
        } catch (TradersPostException $no) {
            if ($no instanceof OAuthException && $no->status >= 400 && $no->status < 500 && $no->status !== 429) {
                $this->vault->delete($this->at());

                throw self::ended();
            }

            // It is tried again at the next call. When TradersPost did renew it and only the answer was lost, that ends the sign-in, which nobody
            // could have used any more. When it did not, such as while it was down, nobody is signed out.
            throw new Refused(503, 'not_ready', 'Nothing was sent. Try again in a moment.', $no);
        }

        $now['tokens'] = $this->tokens->toArray();
        $this->save($now);

        return $this->tokens->access;
    }

    /**
     * Keeps the new tokens. Without it the sign-in ends with this process, so it tries more than once.
     *
     * @param array{app: array<string, string>, tokens: array<string, mixed>, scopes: list<string>, ends: int} $now
     */
    private function save(#[\SensitiveParameter] array $now): void
    {
        for ($left = 2; ; $left--) {
            try {
                $this->vault->save($this->at(), $now, $now['ends']);

                return;
            } catch (StoreFailed $failed) {
                if ($left === 0) {
                    $this->log->error('New tokens were not saved, so somebody has to sign in again later: ' . $failed->getPrevious()?->getMessage());

                    return;
                }

                delay(0.5);
            }
        }
    }
}
