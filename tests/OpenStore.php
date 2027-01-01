<?php

declare(strict_types=1);

namespace TradersPost\Relay\Tests;

use DateTimeImmutable;
use TradersPost\Relay\MemoryStore;
use TradersPost\Relay\Store;

use function Amp\delay;

/** A store in memory that can be looked into, that takes a moment as a database does, and that can fail. */
final class OpenStore implements Store
{
    /** @var array<string, string> */
    public array $values = [];
    public bool $broken = false;
    private MemoryStore $inner;

    public function __construct()
    {
        $this->inner = new MemoryStore();
    }

    public function get(string $key): ?string
    {
        $this->wait();

        return $this->inner->get($key);
    }

    public function put(string $key, string $value, DateTimeImmutable $ends): void
    {
        $this->wait();
        $this->values[$key] = $value;
        $this->inner->put($key, $value, $ends);
    }

    public function delete(string $key): bool
    {
        $this->wait();

        return $this->inner->delete($key);
    }

    public function keys(string $prefix): array
    {
        $this->wait();

        return $this->inner->keys($prefix);
    }

    public function claim(string $key, string $holder, float $seconds): bool
    {
        $this->wait();

        return $this->inner->claim($key, $holder, $seconds);
    }

    private function wait(): void
    {
        delay(0.001);

        if ($this->broken) {
            throw new \RuntimeException('gone');
        }
    }
}
