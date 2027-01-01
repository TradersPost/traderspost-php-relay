<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\TimeoutCancellation;
use Closure;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use TradersPost\Relay\MemoryStore;
use TradersPost\Relay\Store;

use function Amp\async;
use function Amp\delay;

/**
 * Encrypts what goes into the store, with AES-256-GCM. The key of a value is sealed with it, so nobody who can write to the store can put the
 * sign-in of one person in the place of another.
 *
 * @internal
 */
final readonly class Vault
{
    private const string CIPHER = 'aes-256-gcm';
    private const int SHORTEST_SECRET = 32;
    private const int NONCE = 12;
    private const int TAG = 16;

    private Store $store;
    private string $key;

    public function __construct(?Store $store, #[\SensitiveParameter] string $secret, private Times $times, private LoggerInterface $log)
    {
        if ($store === null) {
            $secret = Secret::make();
        }

        if (strlen($secret) < self::SHORTEST_SECRET) {
            throw new \InvalidArgumentException('A store needs a secret of 32 characters or more, such as what `openssl rand -hex 32` prints.');
        }

        $this->store = $store ?? new MemoryStore();
        $this->key = hash_hkdf('sha256', $secret, 32, 'traderspost php relay store');
    }

    /** @param array<string, mixed> $value */
    public function save(string $key, #[\SensitiveParameter] array $value, float $ends): void
    {
        $nonce = random_bytes(self::NONCE);
        // When it ends is sealed too, for a store that gives a value for too long.
        $plain = pack('J', (int) $ends) . json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $sealed = openssl_encrypt($plain, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $nonce, $tag, $key, self::TAG);

        if ($sealed === false) {
            throw new \RuntimeException('A value could not be encrypted.');
        }

        $until = new DateTimeImmutable('@' . (int) $ends);
        $this->ask(fn () => $this->store->put($key, $nonce . $sealed . $tag, $until));
    }

    /**
     * A value, or null when there is none. One that was sealed with another secret counts as none, so that people sign in again.
     *
     * @return array<string, mixed>|null
     */
    public function load(string $key): ?array
    {
        $sealed = $this->ask(fn (): ?string => $this->store->get($key));

        if ($sealed === null) {
            return null;
        }

        $plain = strlen($sealed) < self::NONCE + self::TAG ? false : openssl_decrypt(
            substr($sealed, self::NONCE, -self::TAG),
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            substr($sealed, 0, self::NONCE),
            substr($sealed, -self::TAG),
            $key,
        );

        if ($plain === false || strlen($plain) < 8) {
            $this->log->warning('Something in the store was saved with another secret, and is left out.');

            return null;
        }

        /** @var array{1: int} $ends */
        $ends = unpack('J', $plain);

        if ($ends[1] <= $this->times->now()) {
            return null;
        }

        /** @var array<string, mixed> */
        return json_decode(substr($plain, 8), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Loads a value that works once.
     *
     * @return array<string, mixed>|null
     */
    public function take(string $key): ?array
    {
        $value = $this->load($key);

        return $value !== null && $this->delete($key) ? $value : null;
    }

    public function delete(string $key): bool
    {
        return $this->ask(fn (): bool => $this->store->delete($key));
    }

    /** @return list<string> */
    public function keys(string $prefix): array
    {
        return $this->ask(fn (): array => $this->store->keys($prefix));
    }

    public function claim(string $key, string $holder, float $seconds): bool
    {
        return $this->ask(fn (): bool => $this->store->claim($key, $holder, $seconds));
    }

    public function giveBack(string $key, string $holder): void
    {
        try {
            $this->claim($key, $holder, 0);
        } catch (StoreFailed $failed) {
            $this->log->warning('A claim was not given back, and runs out by itself: ' . $failed->getPrevious()?->getMessage());
        }
    }

    /**
     * Does something while this process has the key for itself, and waits for that first.
     *
     * @template T
     *
     * @param Closure(): T $do
     *
     * @return T
     */
    public function alone(string $key, float $seconds, Closure $do): mixed
    {
        $holder = Secret::make();

        for ($until = microtime(true) + 2 * $seconds; ! $this->claim($key, $holder, $seconds); delay(0.2)) {
            if (microtime(true) > $until) {
                throw new StoreFailed(new \RuntimeException('Another process has the claim for too long.'));
            }
        }

        try {
            return $do();
        } finally {
            $this->giveBack($key, $holder);
        }
    }

    /**
     * @template T
     *
     * @param Closure(): T $question
     *
     * @return T
     */
    private function ask(Closure $question): mixed
    {
        try {
            return async($question)->await(new TimeoutCancellation(Times::STORE, 'The store did not answer in time'));
        } catch (\Throwable $why) {
            throw new StoreFailed($why);
        }
    }
}
