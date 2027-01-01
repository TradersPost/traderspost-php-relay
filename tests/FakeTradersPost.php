<?php

declare(strict_types=1);

namespace TradersPost\Relay\Tests;

use Amp\Http\Server\Driver\UpgradedSocket;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Websocket\Server\Rfc6455Acceptor;
use Amp\Websocket\Server\Rfc6455ClientFactory;

use function Amp\async;
use function Amp\delay;

/**
 * Answers as TradersPost does, on a port of this computer. Each sign-in and each renewal gives new tokens, and a refresh token works once. It writes
 * down what it was asked, and does what the test says.
 */
final class FakeTradersPost
{
    public const string ACCOUNT = '{"id": "00000000-0000-4000-b000-000000000001", "name": "Test account", "status": "paid", "timezone": "America/New_York", "is_active": true}';

    public readonly Web $web;
    /** @var list<array{method: string, path: string, target: string, token: string, key: ?string, body: string}> */
    public array $calls = [];
    /** @var array<string, true> */
    public array $refreshTokens = [];
    public int $lasts = 3600;
    /** It hangs up, is too busy to renew, or refuses every token. */
    public bool $silent = false;
    public bool $busy = false;
    public bool $closed = false;
    /** It takes a renewal, and the answer is lost. */
    public bool $lost = false;
    /** @var array<string, true> tokens that open no live data any more */
    public array $refused = [];
    /** @var list<FakeSocket> */
    private array $sockets = [];
    private int $count = 0;

    public function __construct()
    {
        $this->web = new Web();
        $this->web->answer = $this->answer(...);
    }

    public function answer(Request $request): Response
    {
        $path = $request->getUri()->getPath();
        $token = str_replace('Bearer ', '', $request->getHeader('Authorization') ?? '');

        if (str_starts_with($path, '/socket/')) {
            return $this->connect($request, substr($path, strlen('/socket/')), $token);
        }

        $query = $request->getUri()->getQuery();
        $request->getBody()->increaseSizeLimit(1 << 24);
        $body = $request->getBody()->buffer();
        $this->calls[] = [
            'method' => $request->getMethod(),
            'path' => $path,
            'target' => $path . ($query === '' ? '' : '?' . $query),
            'token' => $token,
            'key' => $request->getHeader('Idempotency-Key'),
            'body' => $body,
        ];
        parse_str($body, $form);
        $renewal = ($form['grant_type'] ?? '') === 'refresh_token';
        $refresh = is_string($form['refresh_token'] ?? null) ? $form['refresh_token'] : '';
        $at = $this->web->address;

        return match (true) {
            $path === '/.well-known/oauth-authorization-server' => self::json(200, (string) json_encode([
                'issuer' => $at,
                'authorization_endpoint' => $at . '/oauth/authorize',
                'token_endpoint' => $at . '/oauth/token',
                'registration_endpoint' => $at . '/oauth/register',
                'revocation_endpoint' => $at . '/oauth/revoke',
            ])),
            $path === '/oauth/register' => self::json(201, '{"client_id": "tp-app"}'),
            $path === '/oauth/revoke' => self::json(200, ''),
            $this->silent && ($renewal || $path !== '/oauth/token') => self::hangUp($request),
            $renewal && $this->busy => self::json(429, '{"error": "temporarily_unavailable"}'),
            $renewal && ! isset($this->refreshTokens[$refresh]) => self::json(400, '{"error": "invalid_grant"}'),
            $path === '/oauth/token' => $this->tokens($request, $refresh),
            $this->closed => new Response(401, ['Content-Type' => 'application/problem+json'], '{"type": "about:blank", "title": "Unauthorized", "status": 401, "code": "unauthorized", "detail": "Over."}'),
            $path === '/v1/account' => self::json(200, self::ACCOUNT),
            $path === '/v1/streaming/sessions' && isset($this->refused[$token]) => self::json(401, '{"status": 401, "code": "invalid_token", "detail": "Over."}'),
            $path === '/v1/streaming/sessions' => $this->session($token),
            str_ends_with($path, '/orders') => self::json(201, '{"order": {"id": "o1"}}'),
            default => self::json(200, (string) json_encode(['asked' => end($this->calls)['target']], JSON_UNESCAPED_SLASHES)),
        };
    }

    private function tokens(Request $request, string $refresh): Response
    {
        unset($this->refreshTokens[$refresh]);
        $this->count++;
        $this->refreshTokens["refresh-{$this->count}"] = true;

        return $this->lost ? self::hangUp($request) : self::json(200, (string) json_encode([
            'access_token' => "access-{$this->count}",
            'refresh_token' => "refresh-{$this->count}",
            'expires_in' => $this->lasts,
            'scope' => 'read:account',
        ]));
    }

    private function session(string $token): Response
    {
        $at = fn (string $name): array => [
            'url' => str_replace('http:', 'ws:', $this->web->address) . '/socket/' . $name,
            'ticket' => $token,
            'expires_at' => '2099-01-01T00:00:00Z',
        ];

        return self::json(201, (string) json_encode([
            'subprotocol' => 'traderspost.v1',
            'endpoints' => ['market' => $at('market'), 'trading' => $at('trading')],
            'accounts' => [],
            'extra' => new \stdClass(),
            'limits' => ['max_connections' => 2, 'max_subscriptions' => 25, 'max_symbols' => 100, 'max_message_bytes' => 16384],
        ]));
    }

    private function connect(Request $request, string $endpoint, string $token): Response
    {
        $response = (new Rfc6455Acceptor())->handleHandshake($request);
        $response->setHeader('Sec-WebSocket-Protocol', 'traderspost.v1');
        $response->upgrade(function (UpgradedSocket $socket) use ($request, $response, $endpoint, $token): void {
            $one = new FakeSocket((new Rfc6455ClientFactory(null, null))->createClient($request, $response, $socket, null), $endpoint, $token);
            $this->sockets[] = $one;
            async($one->serve(...))->ignore();
        });

        return $response;
    }

    private static function json(int $status, string $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], $body);
    }

    private static function hangUp(Request $request): Response
    {
        $request->getClient()->close();

        return new Response(500);
    }

    /** @return list<array{method: string, path: string, target: string, token: string, key: ?string, body: string}> */
    public function to(string $path): array
    {
        return array_values(array_filter($this->calls, static fn (array $one): bool => $one['path'] === $path));
    }

    public function connections(string $endpoint): int
    {
        return count($this->of($endpoint));
    }

    /** The connection to an endpoint that came as number `$n`, from 1. */
    public function socket(string $endpoint, int $n): FakeSocket
    {
        for ($i = 0; $i < 500; $i++) {
            $found = $this->of($endpoint)[$n - 1] ?? null;

            if ($found !== null) {
                return $found;
            }

            delay(0.01);
        }

        throw new \RuntimeException("There is no connection {$n} to {$endpoint}.");
    }

    /** @return list<FakeSocket> */
    private function of(string $endpoint): array
    {
        return array_values(array_filter($this->sockets, static fn (FakeSocket $one): bool => $one->endpoint === $endpoint));
    }
}
