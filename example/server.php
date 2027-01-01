<?php

declare(strict_types=1);

// The server of an app: the app signs in and trades through it, and it hears what happens to their orders. Start it with `php example/server.php`.

use TradersPost\OAuth\Scope;
use TradersPost\Relay\Allow;
use TradersPost\Relay\Config;
use TradersPost\Relay\Person;
use TradersPost\Relay\Relay;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\OrderEvent;
use TradersPost\Streaming\Subscription;

require __DIR__ . '/../vendor/autoload.php';

$relay = new Relay(new Config(
    name: 'Example app',
    api: 'https://api.traderspost.io',
    address: 'http://localhost:8010',
    clientAddresses: ['http://localhost/'],
    allowed: [
        new Allow('GET', '/v1/(account|connections|connection-accounts)'),
        new Allow('POST', '/v1/streaming/sessions'),
    ],
    scopes: [Scope::READ_ACCOUNT, Scope::READ_TRADING, Scope::STREAM_TRADING],
    // Your own code. It runs while the app is open, or with alwaysOn for as long as somebody is signed in.
    start: static function (Person $who): void {
        $who->subscribe(Subscription::trade());
    },
    happened: static function (Person $who, Message $message): void {
        if ($message instanceof OrderEvent) {
            error_log("An order of {$who->name}: " . $message->event());
        }
    },
));
$relay->listen('127.0.0.1:8010');
