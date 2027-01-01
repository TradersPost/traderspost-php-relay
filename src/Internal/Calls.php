<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\ByteStream\BufferException;
use Amp\Http\Server\ClientException;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Psr\Log\LoggerInterface;
use TradersPost\Relay\Allow;
use TradersPost\Relay\Change;
use TradersPost\Relay\Config;
use TradersPost\Relay\Refused;

/**
 * Passes the allowed calls on to TradersPost.
 *
 * @internal
 */
final readonly class Calls
{
    private const int LARGEST = 1 << 20;
    /** A . or .. as a part of a path, also between encoded slashes, and %2e, which stands for a dot. */
    private const string ELSEWHERE = '{%2e|(?:^|[/\\\\]|%2f|%5c)\.\.?(?:$|[/\\\\]|%2f|%5c)}i';
    private const array SENT_ON = ['Accept', 'Content-Type', 'Idempotency-Key'];
    private const array SENT_BACK = ['Content-Type', 'Retry-After', 'X-Request-Id'];

    public function __construct(
        private Config $config,
        private Api $api,
        private Sessions $sessions,
        private People $people,
        private Devices $devices,
        private LoggerInterface $log,
    ) {
    }

    public function passOn(Request $request): Response
    {
        $who = $this->sessions->of($request);
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $query = $request->getUri()->getQuery();

        // These lead to another path, whatever the patterns of the app say.
        if (preg_match(self::ELSEWHERE, $path) === 1 || ! array_any($this->config->allowed, static fn (Allow $one): bool => $one->matches($method, $path))) {
            throw new Refused(403, 'not_allowed_here', 'The server of this app does not pass on this call.');
        }

        $body = self::body($request);
        // Opening live data changes nothing, and is not for your own code.
        $opening = $method === 'POST' && $path === '/v1/streaming/sessions';
        $change = null;

        if ($method !== 'GET' && ! $opening && ($this->config->before !== null || $this->config->after !== null)) {
            $change = new Change($this->people->joined($who)->person, $method, $path, $body);

            if ($this->config->before !== null) {
                ($this->config->before)($change);
                $body = $change->body;
            }
        }

        $headers = ['Authorization' => 'Bearer ' . $who->accessToken()];

        foreach (self::SENT_ON as $name) {
            if ($request->hasHeader($name)) {
                $headers[$name] = (string) $request->getHeader($name);
            }
        }

        [$status, $sent, $content] = $this->api->send($method, $path . ($query === '' ? '' : '?' . $query), $headers, $body);

        if ($opening && $status === 201) {
            return $this->devices->session($who, $content);
        }

        if ($change !== null && $this->config->after !== null) {
            $change->status = $status;
            $change->answer = $content;

            try {
                ($this->config->after)($change);
            } catch (\Throwable $error) {
                // The call was made: the client must hear what came of it.
                $this->log->error('Your own code failed: ' . ErrorLog::describe($error));
            }
        }

        $response = new Response($status, body: $content);

        foreach (self::SENT_BACK as $name) {
            if (isset($sent[strtolower($name)][0])) {
                $response->setHeader($name, $sent[strtolower($name)][0]);
            }
        }

        return $response;
    }

    private static function body(Request $request): string
    {
        try {
            $request->getBody()->increaseSizeLimit(self::LARGEST);

            return $request->getBody()->buffer(limit: self::LARGEST);
        } catch (BufferException) {
            throw new Refused(413, 'too_large', 'The call is too large.');
        } catch (ClientException $error) {
            throw $error->getCode() === 413
                ? new Refused(413, 'too_large', 'The call is too large.')
                : new Refused(400, 'invalid_request', 'The call did not arrive whole.');
        }
    }
}
