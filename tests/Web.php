<?php

declare(strict_types=1);

namespace TradersPost\Relay\Tests;

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\InternetAddress;
use Amp\Socket\ResourceServerSocketFactory;
use Closure;
use Psr\Log\NullLogger;

/** A web server on a free port of this computer. What answers can be set after the port is known. */
final class Web
{
    public string $address;
    /** @var Closure(Request): Response */
    public Closure $answer;
    private SocketHttpServer $server;

    public function __construct()
    {
        $log = new NullLogger();
        $this->server = new SocketHttpServer($log, new ResourceServerSocketFactory(), new SocketClientFactory($log));
        $this->server->expose(new InternetAddress('127.0.0.1', 0));
        $this->server->start(new ClosureRequestHandler(fn (Request $request): Response => ($this->answer)($request)), new DefaultErrorHandler());
        $this->address = 'http://' . $this->server->getServers()[0]->getAddress()->toString();
    }

    public function serve(RequestHandler $handler): void
    {
        $this->answer = $handler->handleRequest(...);
    }

    public function stop(): void
    {
        $this->server->stop();
    }
}
