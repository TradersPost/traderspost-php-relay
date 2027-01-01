<?php

declare(strict_types=1);

namespace TradersPost\Relay\Tests;

use Amp\Http\Client\HttpException;
use Amp\Websocket\Client\WebsocketConnectException;
use TradersPost\Relay\Internal\Times;
use TradersPost\Relay\Person;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Subscription;

use function Amp\delay;

final class LiveTest extends RelayTestCase
{
    public function testDevicesShareOneConnectionAndEachGetsOnlyItsOwn(): void
    {
        $app = $this->app();
        $token = $app->signIn();
        $one = $app->phone($token, 'market');
        $two = $app->phone($token, 'market');
        $theirs = $this->fake->socket('market', 1);
        $mine = $one->subscribe(['quotes'], ['symbols' => ['AAPL'], 'unheard' => ['of' => 1.0]]);
        $asked = $theirs->next('subscribe');
        self::assertSame([['AAPL'], ['of' => 1]], [$asked['symbols'], $asked['unheard']]);
        $other = $two->subscribe(['quotes', 'bars'], ['symbols' => ['MSFT']]);
        $second = $theirs->subscribed();
        $first = $asked['given'];
        $theirs->say(['type' => 'quote', 'subscriptions' => [$second], 'symbol' => 'MSFT']);
        $theirs->say(['type' => 'quote', 'subscriptions' => [$first, $second], 'symbol' => 'AAPL']);
        self::assertSame(['type' => 'quote', 'subscriptions' => [$mine], 'symbol' => 'AAPL'], $one->next());
        self::assertSame(['MSFT', [$other]], [($got = $two->next())['symbol'], $got['subscriptions']]);
        self::assertSame(['AAPL', [$other]], [($got = $two->next())['symbol'], $got['subscriptions']]);
        self::assertSame(1, $this->fake->connections('market'));
        // What nobody asks for any more ends at TradersPost too.
        $two->ask(['op' => 'unsubscribe', 'id' => 'u', 'subscription_id' => $other]);
        self::assertSame(['unsubscribed', 'u', $other], [($got = $two->next())['type'], $got['id'], $got['subscription_id']]);
        self::assertSame($second, $theirs->next('unsubscribe')['subscription_id']);
        $one->close();
        self::assertSame($first, $theirs->next('unsubscribe')['subscription_id']);
    }

    public function testWhatThisServerDoesNotKnowGoesOnAsItCame(): void
    {
        $app = $this->app();
        $phone = $app->phone($app->signIn(), 'market');
        $mine = $phone->subscribe(['quotes'], ['symbols' => ['AAPL']]);
        $theirs = $this->fake->socket('market', 1);
        $id = $theirs->subscribed();
        $theirs->say('{"type":"new.thing","subscriptions":["' . $id . '"],"price":101.0,"more":{},"none":[],"text":"é/x"}');
        self::assertSame('{"type":"new.thing","subscriptions":["' . $mine . '"],"price":101.0,"more":{},"none":[],"text":"é/x"}', $phone->text());
    }

    public function testNumbersHaveNoGapsForADevice(): void
    {
        $app = $this->app();
        $token = $app->signIn();
        $one = $app->phone($token, 'trading');
        $theirs = $this->fake->socket('trading', 1);
        $one->subscribe(['orders']);
        $first = $theirs->subscribed();
        $two = $app->phone($token, 'trading');
        $two->subscribe(['orders']);
        $second = $theirs->subscribed();

        $theirs->say(['type' => 'snapshot', 'part' => 1] + self::order($first));
        $theirs->say(['type' => 'snapshot', 'part' => 2] + self::order($first));
        $theirs->say(['type' => 'snapshot', 'part' => 1] + self::order($second));
        $theirs->say(self::order($first, $second));

        self::assertSame([1, 1, 2], [$one->next()['seq'], $one->next()['seq'], $one->next()['seq']]);
        self::assertSame([1, 2], [$two->next()['seq'], $two->next()['seq']]);
    }

    public function testAResyncBringsASnapshotToThatDeviceAlone(): void
    {
        $app = $this->app();
        $token = $app->signIn();
        $one = $app->phone($token, 'trading');
        $theirs = $this->fake->socket('trading', 1);
        $mine = $one->subscribe(['orders']);
        $first = $theirs->subscribed();
        $one->ask(['op' => 'resync', 'id' => 'r', 'subscription_id' => $mine]);
        self::assertSame($first, $theirs->next('unsubscribe')['subscription_id']);
        $again = $theirs->subscribed();
        self::assertNotSame($first, $again);
        $theirs->say(['type' => 'snapshot', 'reason' => 'subscribed'] + self::order($again));
        $got = $one->next();
        self::assertSame(['snapshot', 'client_requested', [$mine]], [$got['type'], $got['reason'], $got['subscriptions']]);
        $one->ask(['op' => 'resync', 'id' => 'r2', 'subscription_id' => $mine]);
        self::assertSame(['r2', 'rate_limited'], [($got = $one->next())['id'], $got['code']]);
        $one->ask(['op' => 'resync', 'id' => 'r3', 'subscription_id' => 'invented']);
        self::assertSame('not_found', $one->next()['code']);
    }

    public function testARefusedSubscriptionIsToldAndTheConnectionStays(): void
    {
        $app = $this->app();
        $phone = $app->phone($app->signIn(), 'market');
        $theirs = $this->fake->socket('market', 1);
        $theirs->refuses = 'nonsense';
        $phone->ask(['op' => 'subscribe', 'id' => 'bad', 'channels' => ['nonsense']]);
        self::assertSame(['error', 'bad', 'not_found'], [($got = $phone->next())['type'], $got['id'], $got['code']]);
        $phone->subscribe(['quotes'], ['symbols' => ['AAPL']]);
        $phone->ask(['op' => 'dance', 'id' => 'd']);
        self::assertSame(['d', 'invalid_command'], [($got = $phone->next())['id'], $got['code']]);
        $phone->ask(['op' => 'ping', 'id' => 'p']);
        self::assertSame(['pong', 'p'], [($got = $phone->next())['type'], $got['id']]);
        self::assertSame(1, $this->fake->connections('market'));
    }

    public function testYourOwnCodeHearsWithNoDeviceConnected(): void
    {
        $app = $this->withOwnCode();
        $app->signIn();
        $trading = $this->fake->socket('trading', 1);
        $trading->say(self::order($trading->subscribed()));
        self::until(fn (): bool => $this->heard === ['order'], 'an order');
        $market = $this->fake->socket('market', 1);
        $market->say(['type' => 'quote', 'subscriptions' => [$market->subscribed()], 'symbol' => 'AAPL', 'ts' => '2026-01-01T00:00:00Z']);
        self::until(fn (): bool => $this->heard === ['order', 'quote'], 'a price');
        self::assertCount(1, $this->fake->to('/v1/account'));
    }

    public function testAnErrorInYourOwnCodeDoesNotStopTheServer(): void
    {
        $app = $this->withOwnCode(happened: function (Person $who, Message $message): void {
            $this->heard[] = $message->type();

            throw new \LogicException('your code is wrong');
        });
        $token = $app->signIn();
        $trading = $this->fake->socket('trading', 1);
        $id = $trading->subscribed();
        $trading->say(self::order($id));
        $trading->say(self::order($id));
        self::until(fn (): bool => count($this->heard) === 2, 'two orders');
        self::assertSame(200, $app->call('GET', '/hello', $token)->status);
    }

    public function testALostConnectionDisconnectsTheDevicesAndComesBack(): void
    {
        $app = $this->withOwnCode();
        $token = $app->signIn();
        $phone = $app->phone($token, 'trading');
        $phone->subscribe(['orders']);
        $this->fake->socket('trading', 1)->close();
        self::assertSame('goodbye', $phone->next()['type']);
        self::assertSame(4503, $phone->closed());
        $again = $this->fake->socket('trading', 2);
        $again->say(self::order($again->subscribed()));
        self::until(fn (): bool => $this->heard === ['order'], 'an order after the connection was lost');
        $app->phone($token, 'trading')->subscribe(['orders']);
        self::assertSame(2, $this->fake->connections('trading'));
    }

    public function testSigningOutEndsTheLiveDataOfThatDeviceAlone(): void
    {
        $app = $this->app();
        [$mine, $other] = [$app->signIn(), $app->signIn()];
        $one = $app->phone($mine, 'trading');
        $two = $app->phone($other, 'trading');
        self::assertSame(1, $this->fake->connections('trading'));
        $app->signOut($mine);
        self::assertSame(4403, $one->closed());
        $two->subscribe(['orders']);
        $app->signOut($other);
        self::assertSame(4403, $two->closed());
        $this->fake->socket('trading', 1)->over();
    }

    public function testTheOthersGoOnWithATokenThatStillWorks(): void
    {
        $app = $this->app();
        $first = $app->signIn();
        $app->phone($first, 'trading');
        $second = $app->signIn();
        $two = $app->phone($second, 'trading');
        $connection = $this->fake->socket('trading', 1);
        self::assertSame('access-1', $connection->token);
        $this->fake->refused = ['access-1' => true];
        $connection->close();
        self::assertSame(4503, $two->closed());
        // The first sign-in is over at TradersPost, so the connection is made with the second.
        self::assertSame('access-2', $this->fake->socket('trading', 2)->token);
        $app->phone($second, 'trading')->subscribe(['orders']);
        self::assertSame(401, $app->call('GET', '/v1/account', $first)->status);
    }

    public function testATicketOpensOneConnectionToItsOwnEndpoint(): void
    {
        $app = $this->app();
        $token = $app->signIn();
        $ticket = $app->ticket($token, 'trading');

        foreach ([[$ticket, 'market'], [$ticket, 'trading'], ['invented', 'trading'], [$token, 'trading']] as [$with, $endpoint]) {
            try {
                $app->dial($with, $endpoint);
                self::fail('It was let in.');
            } catch (WebsocketConnectException | HttpException $no) {
                self::assertStringContainsString('401', $no->getMessage());
            }
        }

        $app->dial($app->ticket($token, 'trading'), 'trading');
    }

    public function testADeviceGoesOnWithATicketOfItsOwn(): void
    {
        $app = $this->app();
        [$mine, $other] = [$app->signIn(), $app->signIn()];
        $phone = $app->phone($mine, 'market');
        $phone->ask(['op' => 'reauthorize', 'id' => 'a', 'ticket' => $app->ticket($mine, 'market')]);
        self::assertSame(['reauthorized', 'a'], [($got = $phone->next())['type'], $got['id']]);

        foreach (['invented', $app->ticket($other, 'market'), $app->ticket($mine, 'trading')] as $ticket) {
            $phone->ask(['op' => 'reauthorize', 'id' => 'b', 'ticket' => $ticket]);
            self::assertSame('invalid_ticket', $phone->next()['code']);
        }
    }

    public function testTheClientNeverGetsATicketOrAnAddressOfTradersPost(): void
    {
        $app = $this->app();
        $answer = $app->call('POST', '/v1/streaming/sessions', $app->signIn(), '{}')->body;
        self::assertStringNotContainsString('access-1', $answer);
        self::assertStringNotContainsString('/socket/', $answer);
        self::assertStringContainsString(str_replace('http:', 'ws:', $app->web->address) . '/stream/market', $answer);
        self::assertStringContainsString('"extra":{}', $answer);
        self::assertStringContainsString('"limits":{"max_connections":2', $answer);
    }

    public function testADeviceThatDoesNotReadIsDropped(): void
    {
        $app = $this->app();
        $token = $app->signIn();
        $slow = $app->phone($token, 'market');
        $quick = $app->phone($token, 'market');
        $theirs = $this->fake->socket('market', 1);
        $slow->subscribe(['quotes'], ['symbols' => ['AAPL']]);
        $quickId = $quick->subscribe(['quotes'], ['symbols' => ['MSFT']]);
        $first = $theirs->subscribed();
        $second = $theirs->subscribed();
        // `$slow` is not read, so its messages stay with this server once the buffers of the computer are full.
        $text = str_repeat('x', 20000);

        for ($i = 0; $i < 3000; $i++) {
            $theirs->say(['type' => 'quote', 'subscriptions' => [$first], 'text' => $text]);
        }

        $theirs->say(['type' => 'quote', 'subscriptions' => [$second], 'symbol' => 'MSFT']);
        self::assertSame([$quickId], $quick->next()['subscriptions']);
        // What it had asked for is over, so it was cut off.
        self::assertSame($first, $theirs->next('unsubscribe')['subscription_id']);
    }

    // --- Asleep or always on ----------------------------------------------------------------------------------------------------------

    public function testItSleepsWhenNoClientIsConnected(): void
    {
        $app = $this->withOwnCode(alwaysOn: false, times: new Times(linger: 0.2));
        $token = $app->signIn();
        self::assertSame(200, $app->call('GET', '/hello', $token)->status);
        delay(0.1);
        self::assertSame(0, $this->fake->connections('trading'));

        foreach ([1, 2] as $time) {
            $phone = $app->phone($token, 'trading');
            $trading = $this->fake->socket('trading', $time);
            $market = $this->fake->socket('market', $time);
            $trading->say(self::order($trading->subscribed()));
            self::until(fn (): bool => count($this->heard) === $time, 'an order');
            $phone->close();
            $trading->over();
            $market->over();
        }
    }

    public function testAClientThatComesBackSoonFindsTheSameConnection(): void
    {
        $app = $this->app(times: new Times(linger: 0.3));
        $token = $app->signIn();
        $app->phone($token, 'trading')->close();
        delay(0.15);
        $phone = $app->phone($token, 'trading');
        delay(0.3);
        $phone->subscribe(['orders']);
        self::assertSame(1, $this->fake->connections('trading'));
    }

    public function testSubscribingOutsideYourOwnCodeDoesNothing(): void
    {
        $app = $this->app(before: static fn (\TradersPost\Relay\Change $change) => $change->who->subscribe(Subscription::trade()), more: [new \TradersPost\Relay\Allow('POST', '/v1/orders')]);
        $app->call('POST', '/v1/orders', $app->signIn(), '{}');
        delay(0.05);
        self::assertSame(0, $this->fake->connections('trading'));
    }
}
