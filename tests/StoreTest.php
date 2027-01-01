<?php

declare(strict_types=1);

namespace TradersPost\Relay\Tests;

use Amp\DeferredFuture;
use Amp\Future;
use DateTimeImmutable;
use Psr\Log\NullLogger;
use TradersPost\Relay\Internal\Times;
use TradersPost\Relay\Internal\Vault;
use TradersPost\Relay\MemoryStore;
use TradersPost\Relay\Person;
use TradersPost\Streaming\Subscription;

use function Amp\async;
use function Amp\delay;

/** What is shared between the processes of an app, and what is left after a restart. */
final class StoreTest extends RelayTestCase
{
    public function testASignInIsStillThereAfterARestart(): void
    {
        $store = new OpenStore();
        $token = $this->app(store: $store)->signIn();
        $again = $this->app(store: $store);
        self::assertSame(200, $again->call('GET', '/v1/account', $token)->status);
        $again->signIn();
        self::assertCount(1, $this->fake->to('/oauth/register'));
        // With another secret nobody is signed in, and people can sign in again.
        $other = $this->app(store: $store, secret: str_repeat('x', 32));
        self::assertSame(401, $other->call('GET', '/v1/account', $token)->status);
        self::assertSame(200, $other->call('GET', '/v1/account', $other->signIn())->status);
    }

    public function testASignInCanBeginInOneProcessAndEndInAnother(): void
    {
        $store = new OpenStore();
        [$one, $two] = [$this->app(store: $store), $this->app(store: $store)];
        $code = $two->comeBack(state: $one->ask()->told('state'))->told('code');
        // Of two that come together only one gets it.
        $answers = Future\await([async(fn (): int => $one->take($code)->status), async(fn (): int => $two->take($code)->status)]);
        sort($answers);
        self::assertSame([200, 400], $answers);
    }

    public function testProcessesShareOneRenewal(): void
    {
        $store = new OpenStore();
        [$one, $two] = [$this->app(store: $store), $this->app(store: $store)];
        $this->fake->lasts = 30;
        $token = $one->signIn();
        $this->fake->lasts = 3600;
        $answers = Future\await(array_map(
            static fn (App $app): Future => async(static fn (): int => $app->call('GET', '/v1/account', $token)->status),
            [$one, $two, $one, $two, $one, $two],
        ));
        self::assertSame([200, 200, 200, 200, 200, 200], array_values($answers));
        self::assertCount(2, $this->fake->to('/oauth/token'));
    }

    public function testSigningOutInOneProcessCountsInTheOther(): void
    {
        $store = new OpenStore();
        $one = $this->app(store: $store);
        $two = $this->app(store: $store, times: new Times(checkEvery: 0.05));
        $token = $one->signIn();
        $phone = $two->phone($token, 'trading');
        $one->signOut($token);
        self::assertSame(4403, $phone->closed());
        self::assertSame(401, $two->call('GET', '/v1/account', $token)->status);
    }

    public function testNobodyIsSignedOutWhenTheStoreFails(): void
    {
        $store = new OpenStore();
        $one = $this->app(store: $store);
        $token = $one->signIn();
        $store->broken = true;
        self::assertSame(200, $one->call('GET', '/v1/account', $token)->status);
        $two = $this->app(store: $store);
        $answer = $two->call('GET', '/v1/account', $token);
        self::assertSame(503, $answer->status);
        self::assertStringNotContainsString('gone', $answer->body);
        $store->broken = false;
        self::assertSame(200, $two->call('GET', '/v1/account', $token)->status);
    }

    public function testTheStoreNeverGetsATokenThatCanBeRead(): void
    {
        $store = new OpenStore();
        $app = $this->app(store: $store);
        $token = $app->signIn();
        $ticket = $app->ticket($token, 'trading');
        self::assertSame(200, $app->call('GET', '/hello', $token)->status);
        self::assertGreaterThanOrEqual(6, count($store->values));

        foreach ($store->values as $key => $value) {
            foreach ([$token, $ticket, 'access-', 'refresh-', 'Test account'] as $secret) {
                self::assertStringNotContainsString($secret, $key . $value);
            }
        }
    }

    public function testAValueOnlyOpensAtItsOwnKeyAndInItsTime(): void
    {
        $store = new OpenStore();
        $vault = new Vault($store, App::SECRET, new Times(), new NullLogger());
        $vault->save('session/one', ['is' => 'mine'], microtime(true) + 3600);
        self::assertSame(['is' => 'mine'], $vault->load('session/one'));
        $store->put('session/two', $store->values['session/one'], new DateTimeImmutable('+1 hour'));
        self::assertNull($vault->load('session/two'));
        // Also when the store gives it for too long.
        $vault->save('session/old', ['is' => 'mine'], microtime(true) - 1);
        $store->put('session/old', $store->values['session/old'], new DateTimeImmutable('+1 hour'));
        self::assertNull($vault->load('session/old'));
    }

    public function testAStoreNeedsALongSecret(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->app(store: new MemoryStore(), secret: 'short');
    }

    public function testAServerThatIsAlwaysOnGoesOnAfterARestart(): void
    {
        $store = new OpenStore();
        $quick = new Times(claimLasts: 5, claimEvery: 0.02, checkEvery: 0.05);
        $one = $this->withOwnCode(store: $store, times: $quick);
        $one->signIn();
        $this->fake->socket('trading', 1);
        // The second process waits while the first one runs the code, and takes over when that one ends.
        $this->withOwnCode(store: $store, times: $quick);
        delay(0.1);
        self::assertSame(1, $this->fake->connections('trading'));
        $one->relay->stop();
        $this->withOwnCode(store: $store, times: $quick);
        $trading = $this->fake->socket('trading', 2);
        $trading->say(self::order($trading->subscribed()));
        self::until(fn (): bool => $this->heard === ['order'], 'an order');
        delay(0.1);
        self::assertSame(2, $this->fake->connections('trading'));
        self::assertCount(1, $this->fake->to('/v1/account'));
    }

    public function testAnotherProcessWaitsForCodeThatIsSlowToStop(): void
    {
        $store = new OpenStore();
        $goOn = new DeferredFuture();
        $process = function (string $name) use ($store, $goOn): App {
            return $this->app(
                store: $store,
                times: new Times(claimLasts: 0.1, claimEvery: 0.02, checkEvery: 0.05),
                alwaysOn: true,
                start: function (Person $who) use ($name, $goOn): void {
                    $this->heard[] = $name;
                    $who->subscribe(Subscription::trade());
                    $name === 'one' && $goOn->getFuture()->await();
                },
                happened: static fn () => null,
            );
        };
        $one = $process('one');
        $one->signIn();
        self::until(fn (): bool => $this->heard === ['one'], 'the code starts');
        $process('two');
        $stopping = async($one->relay->stop(...));
        delay(0.4);
        self::assertSame(['one'], $this->heard);
        $goOn->complete();
        $stopping->await();
        self::until(fn (): bool => $this->heard === ['one', 'two'], 'the other process goes on');
    }

    public function testAClientCanUseAnyProcess(): void
    {
        $store = new OpenStore();
        [$one, $two] = [$this->app(store: $store), $this->app(store: $store)];
        $phone = $two->dial($one->ticket($one->signIn(), 'market'), 'market');
        self::assertSame('hello', $phone->next()['type']);
        $phone->subscribe(['quotes'], ['symbols' => ['AAPL']]);
        self::assertSame(1, $this->fake->connections('market'));
    }
}
