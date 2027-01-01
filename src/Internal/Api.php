<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\ByteStream\StreamException;
use Amp\CancelledException;
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\Interceptor\ModifyRequest;
use Amp\Http\Client\Psr7\PsrAdapter;
use Amp\Http\Client\Psr7\PsrHttpClient;
use Amp\Http\Client\Request;
use Amp\Socket\ConnectContext;
use Amp\Socket\DnsSocketConnector;
use Closure;
use GuzzleHttp\Psr7\HttpFactory;
use TradersPost\Client;
use TradersPost\OAuth\OAuth;
use TradersPost\OAuth\OAuthMetadata;
use TradersPost\Relay\Refused;

/**
 * The way to TradersPost. Nothing here waits without letting the others go on, and nothing is sent twice.
 *
 * @internal
 */
final readonly class Api
{
    public string $address;
    public HttpClient $http;
    private PsrHttpClient $psr;

    public function __construct(string $address, ?HttpClient $http)
    {
        $this->address = rtrim($address, '/');
        $this->http = $http ?? self::once();
        $factory = new HttpFactory();
        $this->psr = new PsrHttpClient($this->http, new PsrAdapter($factory, $factory));
    }

    /** @param Closure(): string $token */
    public function client(Closure $token): Client
    {
        return new Client(baseUrl: $this->address, timeout: Times::CALL, httpClient: $this->psr, tokenProvider: $token);
    }

    public function oauth(?Registered $app = null): OAuth
    {
        $oauth = new OAuth($this->address, $app->clientId ?? '', httpClient: $this->psr, timeout: Times::CALL);

        return $app === null ? $oauth : $oauth->withMetadata(new OAuthMetadata(
            issuer: $app->issuer,
            authorizationEndpoint: $app->authorize,
            tokenEndpoint: $app->token,
            revocationEndpoint: $app->revoke,
        ));
    }

    /**
     * Sends a call, once. It is never repeated: an order without an answer may have reached the broker.
     *
     * @param non-empty-string                $method
     * @param array<non-empty-string, string> $headers
     *
     * @return array{int, array<string, list<string>>, string} the status, the headers and the body
     */
    public function send(string $method, string $target, #[\SensitiveParameter] array $headers, string $body): array
    {
        $request = new Request($this->address . $target, $method, $body);
        $request->setHeaders($headers);

        try {
            $answer = $this->http->request($request);

            return [$answer->getStatus(), $answer->getHeaders(), $answer->getBody()->buffer()];
        } catch (HttpException | StreamException | CancelledException) {
            // The cause is not kept with it: it holds the call, and so the token.
            throw new Refused(504, 'no_answer', 'TradersPost did not answer. The call may have arrived: look before you repeat it.');
        }
    }

    /** The HTTP client of Amp sends some calls again, and follows redirects. In HTTP/2 the server can ask for a call again. This one does neither. */
    private static function once(): HttpClient
    {
        $connect = (new ConnectContext())->withTcpNoDelay();

        return (new HttpClientBuilder())
            ->retry(0)
            ->followRedirects(0)
            ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory(new DnsSocketConnector(), $connect)))
            ->intercept(new ModifyRequest(static function (Request $request): Request {
                $request->setProtocolVersions(['1.1']);
                $request->setTransferTimeout(Times::CALL);
                $request->setInactivityTimeout(Times::CALL);

                return $request;
            }))
            ->build();
    }
}
