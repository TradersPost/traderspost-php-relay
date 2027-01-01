<?php

declare(strict_types=1);

namespace TradersPost\Relay\Tests;

use Closure;
use PHPUnit\Framework\TestCase;
use TradersPost\Relay\Internal\Times;
use TradersPost\Relay\Person;
use TradersPost\Relay\Store;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Subscription;

use function Amp\delay;

abstract class RelayTestCase extends TestCase
{
    protected FakeTradersPost $fake;
    /** @var list<App> */
    private array $apps = [];
    /** @var list<string> the messages that your own code heard */
    protected array $heard = [];

    protected function setUp(): void
    {
        $this->fake = new FakeTradersPost();
    }

    protected function tearDown(): void
    {
        foreach ($this->apps as $app) {
            $app->stop();
        }

        $this->fake->web->stop();
    }

    protected function app(mixed ...$with): App
    {
        /** @phpstan-ignore argument.type (the named arguments of App) */
        return $this->apps[] = new App($this->fake, ...$with);
    }

    /** An app with code of its own, which hears orders and prices. */
    protected function withOwnCode(bool $alwaysOn = true, ?Store $store = null, Times $times = new Times(), ?Closure $happened = null): App
    {
        return $this->app(
            store: $store,
            times: $times,
            alwaysOn: $alwaysOn,
            start: static function (Person $who): void {
                $who->subscribe(Subscription::trade());
                $who->subscribe(Subscription::quotes(['AAPL']));
            },
            happened: $happened ?? function (Person $who, Message $message): void {
                $this->heard[] = $message->type();
            },
        );
    }

    /** @param Closure(): bool $is */
    protected static function until(Closure $is, string $what): void
    {
        for ($i = 0; $i < 500; $i++) {
            if ($is()) {
                return;
            }

            delay(0.01);
        }

        self::fail("It did not happen: {$what}");
    }

    /** @return array<string, mixed> */
    protected static function order(string ...$subscriptions): array
    {
        return [
            'type' => 'order',
            'subscriptions' => $subscriptions,
            'context' => ['connection_account_id' => 'a', 'mode' => 'paper'],
            'channel' => 'orders',
            'event' => 'filled',
            'seq' => 70,
            'data' => new \stdClass(),
        ];
    }
}
