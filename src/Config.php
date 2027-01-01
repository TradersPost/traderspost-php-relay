<?php

declare(strict_types=1);

namespace TradersPost\Relay;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Closure;
use Psr\Log\LoggerInterface;
use TradersPost\OAuth\Scope;
use TradersPost\Streaming\Message\Message;

/** What an app decides. */
final readonly class Config
{
    /**
     * @param string       $name            what people see when they allow the app
     * @param string       $api             the address of TradersPost
     * @param string       $address         the public address of this server
     * @param list<string> $clientAddresses where a sign-in may go back to
     * @param list<Allow>  $allowed         the calls the client may make; anything else is refused
     * @param list<Scope>  $scopes          what the client may ask for
     * @param ?Store       $store           keeps the sign-ins, so that they are still there after this server slept or started again, and shares
     *                                      them between processes. Without one they are in memory, which is for your own computer.
     * @param string       $secret          encrypts what goes into the store: 32 characters or more, and the same in every process. With
     *                                      another one people sign in again.
     * @param bool         $alwaysOn        keeps your own code running for everybody who is signed in, with no client connected. It needs a host
     *                                      that does not sleep. Without it your own code runs while a client of the person is connected, and then
     *                                      this server holds nothing open and can sleep.
     * @param (Closure(Person): void)|null  $start
     *     Called when your own code begins for a person, before anything is heard: each time a client connects after there was none, and with
     *     `alwaysOn` at the sign-in and when a process starts. Call `$who->subscribe()` in it. With more than one process it runs in one of them.
     * @param (Closure(Person, Message, Cancellation): void)|null $happened
     *     Called with what `$who->subscribe()` asked for, one message after the other. For one person it is never called twice at a time. The
     *     cancellation comes when your own code must stop for the person, as another process may go on with it.
     * @param (Closure(Change): void)|null $before
     *     Called before the client changes something. It can change the body, or refuse the call: `throw new Refused(...)`.
     * @param (Closure(Change): void)|null $after      called when TradersPost answered
     * @param ?HttpClient                  $httpClient sends the calls. Leave it out: the one that is made here never sends a call twice.
     * @param ?LoggerInterface             $log        what goes wrong is written here; on the error output without it
     */
    public function __construct(
        public string $name,
        public string $api,
        public string $address,
        public array $clientAddresses,
        public array $allowed,
        public array $scopes,
        public ?Store $store = null,
        #[\SensitiveParameter] public string $secret = '',
        public bool $alwaysOn = false,
        public ?Closure $start = null,
        public ?Closure $happened = null,
        public ?Closure $before = null,
        public ?Closure $after = null,
        public ?HttpClient $httpClient = null,
        public ?LoggerInterface $log = null,
    ) {
    }

    /** Without the secret, so that a dump does not show it. */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'api' => $this->api, 'address' => $this->address];
    }
}
