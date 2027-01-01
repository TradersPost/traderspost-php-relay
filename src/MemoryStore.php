<?php

declare(strict_types=1);

namespace TradersPost\Relay;

use DateTimeImmutable;

/** Keeps everything in this process, and forgets it when the process ends. It is what a server uses that is given no store. */
final class MemoryStore implements Store
{
    /** @var array<string, array{value: string, ends: float}> */
    private array $values = [];
    /** @var array<string, array{holder: string, ends: float}> */
    private array $claims = [];

    public function get(string $key): ?string
    {
        $one = $this->values[$key] ?? null;

        return $one !== null && $one['ends'] > microtime(true) ? $one['value'] : null;
    }

    public function put(string $key, string $value, DateTimeImmutable $ends): void
    {
        $this->values = array_filter($this->values, static fn (array $one): bool => $one['ends'] > microtime(true));
        $this->values[$key] = ['value' => $value, 'ends' => (float) $ends->format('U.u')];
    }

    public function delete(string $key): bool
    {
        $found = $this->get($key) !== null;
        unset($this->values[$key]);

        return $found;
    }

    public function keys(string $prefix): array
    {
        $keys = array_map(strval(...), array_keys($this->values));

        return array_values(array_filter($keys, fn (string $key): bool => str_starts_with($key, $prefix) && $this->get($key) !== null));
    }

    public function claim(string $key, string $holder, float $seconds): bool
    {
        $one = $this->claims[$key] ?? null;

        if ($one !== null && $one['holder'] !== $holder && $one['ends'] > microtime(true)) {
            return false;
        }

        if ($seconds <= 0) {
            unset($this->claims[$key]);
        } else {
            $this->claims[$key] = ['holder' => $holder, 'ends' => microtime(true) + $seconds];
        }

        return true;
    }
}
