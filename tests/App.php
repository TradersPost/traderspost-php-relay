<?php

declare(strict_types=1);

namespace TradersPost\Relay\Tests;

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\Http\Server\Request as Asked;
use Amp\Http\Server\Response;
use Amp\Websocket\Client\WebsocketHandshake;
use Closure;
use PHPUnit\Framework\Assert;
use Psr\Log\NullLogger;
use TradersPost\OAuth\OAuth;
use TradersPost\OAuth\Scope;
use TradersPost\Relay\Allow;
use TradersPost\Relay\Change;
use TradersPost\Relay\Config;
use TradersPost\Relay\Internal\Times;
use TradersPost\Relay\Person;
use TradersPost\Relay\Relay;
use TradersPost\Relay\Store;
use TradersPost\Streaming\Message\Message;

use function Amp\Websocket\Client\connect;

/** One process of the app, and the client that calls it. Those with the same store and secret share the sign-ins. */
final class App
{
    public const string CLIENT = 'com.example.app://signed-in';
    public const string SECRET = '0123456789abcdef0123456789abcdef';

    public readonly Relay $relay;
    public readonly Web $web;
    public readonly string $verifier;
    private readonly HttpClient $http;

    /**
     * @param list<Allow>                                              $more
     * @param (Closure(Person): void)|null                             $start
     * @param (Closure(Person, Message, \Amp\Cancellation): void)|null $happened
     * @param (Closure(Change): void)|null                             $before
     * @param (Closure(Change): void)|null                             $after
     */
    public function __construct(
        public readonly FakeTradersPost $fake,
        ?Store $store = null,
        string $secret = self::SECRET,
        public readonly Times $times = new Times(),
        array $more = [],
        bool $alwaysOn = false,
        ?Closure $start = null,
        ?Closure $happened = null,
        ?Closure $before = null,
        ?Closure $after = null,
    ) {
        $this->verifier = str_repeat('v', 43);
        $this->http = (new HttpClientBuilder())->followRedirects(0)->retry(0)->build();
        $this->web = new Web();
        $this->relay = new Relay(new Config(
            name: 'test',
            api: $fake->web->address,
            // All processes of an app have one address.
            address: $store === null ? $this->web->address : 'http://server.test',
            clientAddresses: [self::CLIENT, 'http://localhost/'],
            allowed: [new Allow('GET', '/v1(/[A-Za-z0-9%][A-Za-z0-9._~:=!%-]*)+'), new Allow('POST', '/v1/streaming/sessions'), ...$more],
            scopes: [Scope::READ_ACCOUNT, Scope::READ_TRADING, Scope::WRITE_TRADING_PAPER, Scope::STREAM_MARKET, Scope::STREAM_TRADING],
            store: $store,
            secret: $secret,
            alwaysOn: $alwaysOn,
            start: $start,
            happened: $happened,
            before: $before,
            after: $after,
            log: new NullLogger(),
        ), $times);
        $this->relay->handle('GET /hello', static fn (Asked $request, Person $who): Response => Relay::json(['hello' => $who->client->account()->get()->getName()]));
        $this->relay->handle('GET /notes/{id}', static fn (Asked $request): Response => Relay::json(['id' => $request->getAttribute('id')]));
        $this->web->serve($this->relay);
    }

    public function stop(): void
    {
        $this->relay->stop();
        $this->web->stop();
    }

    /** @param non-empty-string $method */
    public function call(string $method, string $path, string $token = '', string $body = ''): Answer
    {
        $request = new Request($this->web->address . $path, $method, $body);
        $request->setHeader('Authorization', 'Bearer ' . $token);
        $request->setHeader('Idempotency-Key', 'one');
        $request->setHeader('Content-Type', str_starts_with($path, '/oauth/') ? 'application/x-www-form-urlencoded' : 'application/json');
        $response = $this->http->request($request);

        return new Answer($response->getStatus(), array_map(static fn (array $values): string => implode(', ', $values), $response->getHeaders()), $response->getBody()->buffer());
    }

    // --- The sign-in ------------------------------------------------------------------------------------------------------------------

    public function ask(string $address = self::CLIENT, string $scope = 'read:account'): Answer
    {
        return $this->call('GET', '/oauth/authorize?' . http_build_query([
            'redirect_uri' => $address,
            'state' => 'mine',
            'scope' => $scope,
            'code_challenge' => OAuth::codeChallenge($this->verifier),
            'code_challenge_method' => 'S256',
        ]));
    }

    /** TradersPost sends the person back. */
    public function comeBack(string $name = 'code', string $value = 'tp-code', ?string $state = null): Answer
    {
        $state ??= $this->ask()->told('state');

        return $this->call('GET', '/oauth/back?' . http_build_query(['state' => $state, 'iss' => $this->fake->web->address, $name => $value]));
    }

    public function take(string $code, ?string $verifier = null): Answer
    {
        return $this->call('POST', '/oauth/token', '', http_build_query(['code' => $code, 'redirect_uri' => self::CLIENT, 'code_verifier' => $verifier ?? $this->verifier]));
    }

    public function signIn(): string
    {
        $taken = json_decode($this->take($this->comeBack()->told('code'))->body, true);
        Assert::assertIsArray($taken);
        Assert::assertIsString($taken['access_token'] ?? null);

        return $taken['access_token'];
    }

    public function signOut(string $token): Answer
    {
        return $this->call('POST', '/oauth/revoke', '', http_build_query(['token' => $token]));
    }

    // --- The live data ----------------------------------------------------------------------------------------------------------------

    /** The ticket for an endpoint. */
    public function ticket(string $token, string $endpoint): string
    {
        $answer = $this->call('POST', '/v1/streaming/sessions', $token, '{}');
        Assert::assertSame(201, $answer->status, $answer->body);
        /** @var array{endpoints: array<string, array{ticket: string}>} $session */
        $session = json_decode($answer->body, true);

        return $session['endpoints'][$endpoint]['ticket'];
    }

    /** A device connects, as a browser does. */
    public function dial(string $ticket, string $endpoint): Phone
    {
        $handshake = new WebsocketHandshake(str_replace('http:', 'ws:', $this->web->address) . '/stream/' . $endpoint);

        return new Phone(connect($handshake->withHeader('Sec-WebSocket-Protocol', "traderspost.v1, ticket.{$ticket}")));
    }

    public function phone(string $token, string $endpoint): Phone
    {
        $phone = $this->dial($this->ticket($token, $endpoint), $endpoint);
        Assert::assertSame('hello', $phone->next()['type']);

        return $phone;
    }
}
