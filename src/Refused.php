<?php

declare(strict_types=1);

namespace TradersPost\Relay;

use Amp\Http\Server\Response;

/** An answer that says no. Throw it in code of your own: the client gets it as an error of TradersPost. */
class Refused extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $problem, string $detail, ?\Throwable $previous = null)
    {
        parent::__construct($detail, 0, $previous);
    }

    /** @internal */
    public function response(): Response
    {
        $body = ['type' => 'about:blank', 'title' => $this->getMessage(), 'status' => $this->status, 'code' => $this->problem, 'detail' => $this->getMessage()];
        $response = Relay::json($body, $this->status);
        $response->setHeader('Content-Type', 'application/problem+json');

        return $response;
    }
}
