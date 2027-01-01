# traderspost-php-relay

**A PHP package for the server of a trading app on [TradersPost](https://traderspost.io).** It stands between your app and TradersPost. To the app it looks like TradersPost, so the app uses a
[TradersPost SDK](https://docs.traderspost.io) as always, with your address as its base URL. Your server holds the tokens and the live connections, decides
which calls the app may make, and runs your own code. You do not need it for an app that talks to TradersPost by itself.

You need PHP 8.4 or newer and [Composer](https://getcomposer.org). The package is not on Packagist yet, so say where it is first:

```bash
composer config repositories.traderspost-relay vcs https://github.com/TradersPost/traderspost-php-relay
composer require traderspost/relay:dev-main
```

[`example/server.php`](example/server.php) is a whole server.

**To start an app, copy the template** [traderspost-php-server](https://github.com/TradersPost/traderspost-php-server): `tp new my-app --server php` of the
[TradersPost command line](https://github.com/TradersPost/traderspost-cli) does that.

**The public API is not open to everyone yet.** The [documentation](https://docs.traderspost.io) has the news.

- **It can sleep.** It connects to TradersPost when a device connects, and disconnects half a minute after the last one left. Then it holds nothing open, and
  the next device wakes it. With `alwaysOn` your own code runs for everybody who is signed in, with no device connected and again after a restart. That needs
  a host that never sleeps.
- **You decide where sign-ins are kept.** Without a `Store` they are in memory and end with the process. Write the five functions of
  [`Store`](src/Store.php) for your database, and set a `secret` of 32 characters or more: what the store gets is encrypted with it.
- **More than one process can run,** behind any load balancer, with the same store and secret. One of them renews a token at a time, and your own code runs for a
  person in one of them. When that process dies, another goes on with it within two minutes.
- **`before` sees every change before it is sent,** and can change it or refuse it. `after` gets the answer. A call is never sent twice.
- **`happened` can hear a thing twice, and miss one.** After an interruption there is a new snapshot: compare it with what you knew, and look at the open orders
  before you send one.
- The devices of a person share one connection for each kind of data in a process, and with it the
  [limits of a connection](https://docs.traderspost.io/docs/developer-resources/public-api-streaming).

Everybody trades only in accounts of their own: never use the sign-in of one person for another.

## It is one program that keeps running

It is not a page that PHP-FPM starts for each request. It is made with [Amp](https://amphp.org), and one process serves everybody at the same time. So:

- **Your own code must not block.** While `sleep()`, PDO, Eloquent, Guzzle or `file_get_contents()` of an address waits, nobody else is served. Use `Amp\delay()` and the
  libraries of Amp, such as `amphp/http-client`, `amphp/postgres` and `amphp/mysql`. `$who->client`, the TradersPost SDK for the person, does not block here. When your
  code blocks for a minute, another process can take it over while it still runs.
- **On a real server install the extension `ev`, `uv` or `event`.** PHP alone holds about 1000 connections, and ends with an error when there are more. So without an
  extension `listen()` takes 300 from devices at a time and lets the next ones wait. The rest is for those to TradersPost: with `alwaysOn` one or more for each
  person who is signed in, so there a few hundred people are too many without it.
- **Xdebug makes it slow.** Turn it off where the server runs.
- To use it next to Laravel or Symfony, run it as a program of its own, and let the two talk over HTTP, a queue or the database.

`listen()` starts a web server. To put the relay into an Amp server of your own, give it there as the request handler, and call `stop()` at the end.

## Work on it

```bash
composer install
composer check
```

The tests need no account and no network: they start a pretend TradersPost on this computer.

| File | What is in it |
| ---- | ------------- |
| `src/Relay.php`, `Config.php`, `Person.php`, `Change.php`, `Refused.php` | What you call |
| `src/Store.php`, `MemoryStore.php`, `Internal/Vault.php` | What is kept, and its encryption |
| `src/Internal/SignIn.php`, `Sessions.php`, `Session.php` | The sign-in, and the renewal of tokens |
| `src/Internal/Calls.php`, `Api.php` | The calls |
| `src/Internal/People.php`, `Member.php`, `Line.php`, `Tap.php` | The live data, shared by the devices of a person |
| `src/Internal/Devices.php`, `Device.php` | The connections of the devices |
| `src/Internal/OwnCode.php` | Runs your own code, in one process at a time |

What is in `Internal` can change at any time.

## License

[Apache 2.0](LICENSE)
