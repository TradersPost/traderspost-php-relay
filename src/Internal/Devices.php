<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Websocket\Parser\Rfc6455ParserFactory;
use Amp\Websocket\Server\Rfc6455Acceptor;
use Amp\Websocket\Server\Rfc6455ClientFactory;
use Amp\Http\Server\Driver\UpgradedSocket;
use TradersPost\Relay\Refused;
use TradersPost\Streaming\Endpoint;

use function Amp\async;

/**
 * Where the devices of people connect for live data. To them it looks like the stream of TradersPost.
 *
 * @internal
 */
final readonly class Devices
{
    private const string PROTOCOL = 'traderspost.v1';
    /** A ticket opens one connection, soon after it was given. */
    private const int TICKET = 60;
    private const int LARGEST_COMMAND = 1 << 15;

    private string $address;
    private Rfc6455Acceptor $acceptor;
    private Rfc6455ClientFactory $sockets;

    public function __construct(private People $people, string $address)
    {
        $this->address = preg_replace('~\Ahttp~', 'ws', rtrim($address, '/')) ?? '';
        $this->acceptor = new Rfc6455Acceptor();
        $this->sockets = new Rfc6455ClientFactory(heartbeatQueue: null, parserFactory: new Rfc6455ParserFactory(messageSizeLimit: self::LARGEST_COMMAND));
    }

    /**
     * Answers the call that opens the live data. It went to TradersPost with the token of the device, so somebody who lost access gets no further.
     * Here the addresses and the tickets of TradersPost are replaced by those of this server. A ticket is in the store, as the connection can go
     * to another process than the question.
     */
    public function session(Session $who, #[\SensitiveParameter] string $content): Response
    {
        $body = json_decode($content);

        if (! $body instanceof \stdClass || ! ($body->endpoints ?? null) instanceof \stdClass) {
            throw new Refused(502, 'traderspost_failed', 'TradersPost did not do this.');
        }

        $ends = $this->people->times->now() + self::TICKET;

        foreach (get_object_vars($body->endpoints) as $name => $endpoint) {
            if (! $endpoint instanceof \stdClass) {
                unset($body->endpoints->{$name});

                continue;
            }

            $secret = Secret::make();
            $this->people->vault->save('ticket/' . Secret::hash($secret), ['session' => $who->key, 'endpoint' => $name], $ends);
            $endpoint->url = $this->address . '/stream/' . $name;
            $endpoint->ticket = $secret;
            $endpoint->expires_at = Frame::time($ends);
        }

        return new Response(201, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], Frame::encode($body));
    }

    /** The sign-in of a ticket, once, or null when it is not for this endpoint or too old, or the person signed out. */
    public function take(#[\SensitiveParameter] string $ticket, string $endpoint): ?Session
    {
        /** @var array{session: string, endpoint: string}|null $one */
        $one = $this->people->vault->take('ticket/' . Secret::hash($ticket));

        return $one === null || $one['endpoint'] !== $endpoint ? null : $this->people->sessions->find($one['session'], now: true);
    }

    /**
     * Where a device connects. A browser can send the ticket only as a protocol, and others send a header. It is not a cookie, so any page may ask.
     */
    public function connect(Request $request, string $name): Response
    {
        $endpoint = Endpoint::tryFrom($name) ?? throw new Refused(404, 'not_found', 'There is nothing here.');
        $protocols = array_map(trim(...), explode(',', implode(',', $request->getHeaderArray('Sec-WebSocket-Protocol'))));
        $ticket = explode(' ', $request->getHeader('Authorization') ?? '', 2)[1] ?? '';

        foreach ($protocols as $protocol) {
            $ticket = str_starts_with($protocol, 'ticket.') ? substr($protocol, strlen('ticket.')) : $ticket;
        }

        $who = $this->take($ticket, $name) ?? throw new Refused(401, 'unauthorized', 'Open a new streaming session.');
        $member = $this->people->joined($who);
        $response = $this->acceptor->handleHandshake($request);

        if ($response->getStatus() !== 101) {
            return $response;
        }

        if (in_array(self::PROTOCOL, $protocols, true)) {
            $response->setHeader('Sec-WebSocket-Protocol', self::PROTOCOL);
        }

        $response->upgrade(function (UpgradedSocket $socket) use ($request, $response, $who, $member, $endpoint): void {
            $client = $this->sockets->createClient($request, $response, $socket, null);
            async((new Device($who, $member, $endpoint, $client, $this))->serve(...));
        });

        return $response;
    }
}
