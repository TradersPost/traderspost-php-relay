<?php

declare(strict_types=1);

namespace TradersPost\Relay;

use Amp\CancelledException;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\ConnectionLimitingServerSocketFactory;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\ResourceServerSocketFactory;
use Amp\Sync\LocalSemaphore;
use Amp\TimeoutCancellation;
use Closure;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Revolt\EventLoop\Driver\StreamSelectDriver;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\TradersPostException;
use TradersPost\Relay\Internal\Api;
use TradersPost\Relay\Internal\Calls;
use TradersPost\Relay\Internal\Devices;
use TradersPost\Relay\Internal\ErrorLog;
use TradersPost\Relay\Internal\People;
use TradersPost\Relay\Internal\SignIn;
use TradersPost\Relay\Internal\Times;
use TradersPost\Relay\Internal\Vault;

use function Amp\async;
use function Amp\Future\awaitAll;
use function Amp\trapSignal;

/**
 * What stands between the client of an app and TradersPost, in the server of that app.
 *
 * To the client it looks like TradersPost, so the client uses the TradersPost SDK as always, with another address. The sign-in, the calls and the
 * live data all go through it, and code of yours can stand in the way of a call, hear what happens and act on it, also when no client is there.
 *
 * It is one program that keeps running, and not a page that PHP starts for each request. All of it shares one thread: code of yours that waits must
 * let the others go on, as the libraries of Amp do. It connects to nothing before it is needed.
 */
final class Relay implements RequestHandler
{
    /** Seconds. */
    private const int LONGEST_STOP = 30;
    /** To this server at a time, without the extension ev, uv or event. */
    private const int MOST_CONNECTIONS = 300;

    private readonly People $people;
    private readonly SignIn $signIn;
    private readonly Calls $calls;
    private readonly Devices $devices;
    private readonly LoggerInterface $log;
    /** @var list<array{string, string, Closure(Request, Person): Response}> method, path and answer */
    private array $own = [];

    /** @param ?Times $times only the tests give it */
    public function __construct(Config $config, ?Times $times = null)
    {
        $times ??= new Times();
        $this->log = $config->log ?? new ErrorLog();
        $api = new Api($config->api, $config->httpClient);
        $vault = new Vault($config->store, $config->secret, $times, $this->log);
        $this->people = new People($config, $api, $vault, $times, $this->log);
        $this->signIn = new SignIn($config, $api, $vault, $this->people->sessions, $this->people, $times);
        $this->devices = new Devices($this->people, $config->address);
        $this->calls = new Calls($config, $api, $this->people->sessions, $this->people, $this->devices, $this->log);
    }

    /**
     * Adds a call of your own for people who are signed in, such as `GET /hello`. In `GET /notes/{id}` the id is `$request->getAttribute('id')`.
     *
     * @param Closure(Request, Person): Response $answer
     */
    public function handle(string $call, Closure $answer): void
    {
        [$method, $path] = explode(' ', $call, 2) + ['', ''];
        $this->own[] = [$method, '{\A' . preg_replace('~\\\\\{(\w+)\\\\\}~', '(?<$1>[^/]+)', preg_quote($path)) . '\z}', $answer];
    }

    /**
     * Listens on an address such as `0.0.0.0:8000`, until the process is told to stop. Then it ends the connections, and returns when your own
     * code has stopped for everybody, so another process can go on with it at once.
     */
    public function listen(string $address): void
    {
        $log = new ErrorLog($this->log);
        $drivers = new DefaultHttpDriverFactory($log, streamTimeout: 60, http2Enabled: false);
        $sockets = new ResourceServerSocketFactory();

        // PHP by itself ends with an error when it has about 1000 connections, and a person has some to TradersPost too. So the next ones wait.
        if (EventLoop::getDriver() instanceof StreamSelectDriver) {
            $sockets = new ConnectionLimitingServerSocketFactory(new LocalSemaphore(self::MOST_CONNECTIONS), $sockets);
        }

        $server = new SocketHttpServer($log, $sockets, new SocketClientFactory($log), httpDriverFactory: $drivers);
        $server->expose($address);
        $server->start($this, new DefaultErrorHandler());
        // Windows has no signals: there it ends without a word.
        extension_loaded('pcntl') ? trapSignal([SIGINT, SIGTERM]) : EventLoop::getSuspension()->suspend();

        try {
            // The calls that are under way get their answer first.
            awaitAll([async($server->stop(...)), async($this->stop(...))], new TimeoutCancellation(self::LONGEST_STOP));
        } catch (CancelledException) {
            $this->log->error('The server stops, and something was still running.');
        }
    }

    /** Ends the live connections and your own code, for a server of your own in place of `listen()`. */
    public function stop(): void
    {
        $this->people->stop();
    }

    /** @param array<array-key, mixed> $body */
    public static function json(array $body, int $status = 200): Response
    {
        $text = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return new Response($status, ['Content-Type' => 'application/json'], $text);
    }

    public function handleRequest(Request $request): Response
    {
        if ($request->getMethod() === 'OPTIONS' && $request->hasHeader('Access-Control-Request-Method')) {
            $response = new Response(204, [
                'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE',
                'Access-Control-Allow-Headers' => $request->getHeader('Access-Control-Request-Headers') ?? '',
                'Access-Control-Max-Age' => '600',
            ]);
        } else {
            $response = $this->answer($request);
        }

        // Any page may ask, as only the client has a token. There are no cookies.
        $response->setHeader('Access-Control-Allow-Origin', '*');
        $response->setHeader('Access-Control-Expose-Headers', '*');

        return $response;
    }

    private function answer(Request $request): Response
    {
        try {
            return $this->route($request);
        } catch (Refused $no) {
            if ($no->getPrevious() !== null) {
                $this->log->warning("{$no->getMessage()} {$no->getPrevious()->getMessage()}");
            }

            return $no->response();
        } catch (TradersPostException $error) {
            // TradersPost refused a call of your own, or did not answer.
            $no = $error->getPrevious();
            $status = $error instanceof ApiErrorException && $error->status >= 400 ? $error->status : 502;

            return ($no instanceof Refused ? $no : new Refused($status, 'traderspost_failed', 'TradersPost did not do this.'))->response();
        } catch (\Throwable $error) {
            $this->log->error('A request failed: ' . ErrorLog::describe($error));

            return (new Refused(500, 'failed', 'This did not work.'))->response();
        }
    }

    private function route(Request $request): Response
    {
        $method = $request->getMethod();
        // As it came: it is not decoded and no dots are resolved.
        $path = $request->getUri()->getPath();

        if (str_starts_with($path, '/v1/')) {
            return $this->calls->passOn($request);
        }

        if ($method === 'GET' && str_starts_with($path, '/stream/')) {
            return $this->devices->connect($request, substr($path, strlen('/stream/')));
        }

        return match ("{$method} {$path}") {
            'GET /.well-known/oauth-authorization-server' => $this->signIn->about(),
            'POST /oauth/register' => $this->signIn->register(),
            'GET /oauth/authorize' => $this->signIn->authorize($request),
            'GET /oauth/back' => $this->signIn->comeBack($request),
            'POST /oauth/token' => $this->signIn->token($request),
            'POST /oauth/revoke' => $this->signIn->revoke($request),
            default => $this->ownCall($request, $method, $path),
        };
    }

    private function ownCall(Request $request, string $asked, string $at): Response
    {
        foreach ($this->own as [$method, $path, $answer]) {
            if ($method === $asked && preg_match($path, $at, $found) === 1) {
                foreach ($found as $name => $value) {
                    if (is_string($name) && $name !== '') {
                        $request->setAttribute($name, rawurldecode($value));
                    }
                }

                $who = $this->people->sessions->of($request);
                // Renewed here if needed, so that a sign-in that has ended is a 401 and not a failed call.
                $who->accessToken();

                return $answer($request, $this->people->joined($who)->person);
            }
        }

        throw new Refused(404, 'not_found', 'There is nothing here.');
    }
}
