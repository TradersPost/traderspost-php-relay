<?php

declare(strict_types=1);

namespace TradersPost\Relay\Tests;

/** What a server answered. */
final readonly class Answer
{
    /** @param array<string, string> $headers */
    public function __construct(public int $status, public array $headers, public string $body)
    {
    }

    /** What a redirect says to the one it goes to. */
    public function told(string $name): string
    {
        parse_str((string) parse_url($this->headers['location'] ?? '', PHP_URL_QUERY), $query);
        $value = $query[$name] ?? '';

        return is_string($value) ? $value : '';
    }
}
