<?php

declare(strict_types=1);

namespace TradersPost\Relay\Tests;

use Amp\Future;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use TradersPost\Relay\Allow;
use TradersPost\Relay\Change;
use TradersPost\Relay\Internal\Api;
use TradersPost\Relay\Refused;

use function Amp\async;
use function Amp\delay;

final class CallsTest extends RelayTestCase
{
    public function testOnlyAllowedCallsArePassedOn(): void
    {
        $app = $this->app();
        self::assertSame(401, $app->call('GET', '/v1/account')->status);
        self::assertSame(401, $app->call('GET', '/hello', 'invented')->status);
        $token = $app->signIn();
        $path = '/v1/connection-accounts/abc/positions/BTC%2FUSD?cursor=a%2Fb&limit=5';
        self::assertSame('{"asked":"' . $path . '"}', $app->call('GET', $path, $token)->body);
        $before = count($this->fake->calls);

        foreach ([['POST', '/v1/connection-accounts/abc/orders'], ['DELETE', '/v1/strategies/abc'], ['GET', '/v1/%2e%2e/oauth/token'], ['GET', '/v1//evil'], ['GET', '/v1/../oauth/token'], ['GET', '/v1/a/../account']] as [$method, $path]) {
            self::assertSame(403, $app->call($method, $path, $token)->status, $path);
        }

        self::assertSame(404, $app->call('GET', '/oauth/../v1/account', $token)->status);
        self::assertCount($before, $this->fake->calls);
    }

    public function testNoPatternLetsACallLeadElsewhere(): void
    {
        $app = $this->app(more: [new Allow('POST', '/v1/connection-accounts/[^/]+/orders')]);
        $token = $app->signIn();
        self::assertSame(201, $app->call('POST', '/v1/connection-accounts/a..b%2Fc/orders', $token)->status);
        $sent = count($this->fake->calls);

        foreach (['..', '.', '%2E%2e', 'a%2F..', '..%2fa', 'a%5C..'] as $part) {
            self::assertSame(403, $app->call('POST', "/v1/connection-accounts/{$part}/orders", $token)->status, $part);
        }

        self::assertCount($sent, $this->fake->calls);
    }

    public function testACallOfYourOwnCanHaveAPartThatChanges(): void
    {
        $app = $this->app();
        self::assertSame('{"id":"a/b"}', $app->call('GET', '/notes/a%2Fb', $app->signIn())->body);
        self::assertSame(404, $app->call('GET', '/notes/a/b', $app->signIn())->status);
    }

    public function testACallIsSentOnceEvenWithoutAnAnswer(): void
    {
        $app = $this->app(more: [new Allow('POST', '/v1/orders')]);
        $token = $app->signIn();
        $this->fake->silent = true;
        $answer = $app->call('POST', '/v1/orders', $token, '{"symbol": "AAPL"}');
        self::assertSame(504, $answer->status);
        self::assertStringContainsString('"code":"no_answer"', $answer->body);
        $calls = $this->fake->to('/v1/orders');
        self::assertCount(1, $calls);
        self::assertSame(['one', '{"symbol": "AAPL"}'], [$calls[0]['key'], $calls[0]['body']]);
    }

    /** The HTTP client of Amp would send a GET again when the connection was used before. */
    public function testTheHttpClientNeverSendsACallAgain(): void
    {
        $web = new Web();
        $count = 0;
        $web->answer = static function (Request $request) use (&$count): Response {
            if ($request->getUri()->getPath() !== '/first') {
                $count++;
                $request->getClient()->close();
            }

            return new Response(200);
        };

        foreach (['GET', 'POST', 'PUT', 'DELETE'] as $method) {
            $count = 0;
            $api = new Api($web->address, null);
            self::assertSame(200, $api->send('GET', '/first', [], '')[0]);

            try {
                $api->send($method, '/', ['Idempotency-Key' => 'one'], '');
                self::fail("{$method} got an answer");
            } catch (Refused $no) {
                self::assertSame(504, $no->status);
            }

            self::assertSame(1, $count, $method);
        }

        $web->stop();
    }

    public function testCallsThatComeTogetherShareOneRenewal(): void
    {
        $app = $this->app();
        $this->fake->lasts = 30;
        $token = $app->signIn();
        $this->fake->lasts = 3600;
        $answers = Future\await(array_map(static fn (): Future => async(static fn (): int => $app->call('GET', '/v1/account', $token)->status), range(1, 5)));
        self::assertSame([200, 200, 200, 200, 200], array_values($answers));
        self::assertCount(2, $this->fake->to('/oauth/token'));
        self::assertSame(['access-2'], array_unique(array_column($this->fake->to('/v1/account'), 'token')));
    }

    public function testARenewalGoesOnWhenTheCallerGivesUp(): void
    {
        $app = $this->app();
        $this->fake->lasts = 30;
        $token = $app->signIn();
        $this->fake->lasts = 3600;
        $socket = \Amp\Socket\connect(str_replace('http://', '', $app->web->address));
        $socket->write("GET /v1/account HTTP/1.1\r\nHost: here\r\nAuthorization: Bearer {$token}\r\n\r\n");
        delay(0.005);
        $socket->close();
        self::assertSame(200, $app->call('GET', '/v1/account', $token)->status);
        self::assertCount(2, $this->fake->to('/oauth/token'));
    }

    public function testNobodyIsSignedOutWhileTradersPostIsDown(): void
    {
        $app = $this->app();
        $this->fake->lasts = 30;
        $token = $app->signIn();
        $this->fake->silent = true;
        self::assertSame(503, $app->call('GET', '/v1/account', $token)->status);
        self::assertSame(503, $app->call('GET', '/hello', $token)->status);
        self::assertCount(0, $this->fake->to('/v1/account'));
        $this->fake->silent = false;
        self::assertSame(200, $app->call('GET', '/v1/account', $token)->status);
    }

    public function testASignInEndsWhenTheNewTokensWereLost(): void
    {
        $app = $this->app();
        $this->fake->lasts = 30;
        $token = $app->signIn();
        $this->fake->lost = true;
        self::assertSame(503, $app->call('GET', '/v1/account', $token)->status);
        $this->fake->lost = false;
        self::assertSame(401, $app->call('GET', '/v1/account', $token)->status);
        self::assertSame(401, $app->call('GET', '/hello', $token)->status);
        self::assertCount(3, $this->fake->to('/oauth/token'));
    }

    public function testACallCanBeTooLarge(): void
    {
        $app = $this->app(more: [new Allow('POST', '/v1/orders')]);
        $token = $app->signIn();
        self::assertSame(201, $app->call('POST', '/v1/orders', $token, str_repeat('x', 1 << 20))->status);
        self::assertSame(413, $app->call('POST', '/v1/orders', $token, str_repeat('x', (1 << 20) + 1))->status);
        self::assertCount(1, $this->fake->to('/v1/orders'));
    }

    public function testARefusedRenewalIsA401(): void
    {
        foreach (['/hello', '/v1/account'] as $path) {
            $app = $this->app();
            $this->fake->lasts = 30;
            $token = $app->signIn();
            $this->fake->refreshTokens = [];
            self::assertSame(401, $app->call('GET', $path, $token)->status);
            self::assertCount(0, $this->fake->to('/v1/account'));
        }
    }

    public function testARefreshTokenThatWasNotSpentIsKept(): void
    {
        $app = $this->app();
        $this->fake->lasts = 30;
        $token = $app->signIn();
        $this->fake->busy = true;
        self::assertSame(503, $app->call('GET', '/v1/account', $token)->status);
        $this->fake->busy = false;
        self::assertSame(200, $app->call('GET', '/v1/account', $token)->status);
    }

    public function testWhatTradersPostRefusesIsRefusedHereToo(): void
    {
        $app = $this->app();
        $token = $app->signIn();
        $this->fake->closed = true;

        foreach (['/hello', '/v1/account'] as $path) {
            $answer = $app->call('GET', $path, $token);
            self::assertSame([401, 'application/problem+json'], [$answer->status, $answer->headers['content-type']]);
        }
    }

    public function testYourOwnCodeCanChangeOrRefuseAnOrder(): void
    {
        $after = [];
        $app = $this->app(
            more: [new Allow('POST', '/v1/connection-accounts/[^/]+/orders')],
            before: static function (Change $change): void {
                if (str_contains($change->body, 'GME')) {
                    throw new Refused(403, 'not_this_one', 'This app does not trade it.');
                }

                $change->body = str_replace('100', '10', $change->body);
            },
            after: static function (Change $change) use (&$after): void {
                $after[] = [$change->who->name, $change->status, $change->answer];

                throw new \LogicException('your code is wrong');
            },
        );
        $token = $app->signIn();
        $path = '/v1/connection-accounts/a/orders';
        self::assertSame(403, $app->call('POST', $path, $token, '{"symbol": "GME"}')->status);
        self::assertSame(201, $app->call('POST', $path, $token, '{"symbol": "AAPL", "quantity": "100"}')->status);
        self::assertSame(['{"symbol": "AAPL", "quantity": "10"}'], array_column($this->fake->to($path), 'body'));
        self::assertSame([['Test account', 201, '{"order": {"id": "o1"}}']], $after);
    }
}
