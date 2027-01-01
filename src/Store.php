<?php

declare(strict_types=1);

namespace TradersPost\Relay;

use DateTimeImmutable;

/**
 * Keeps what this server must still know after it slept or started again, and shares it with the other processes of the app. Make one for the
 * database that you have. The values are encrypted before they come here, so it only has to keep bytes.
 *
 * Use a database client that does not block, such as amphp/postgres, amphp/mysql or amphp/redis. With PDO the whole server waits for each query.
 */
interface Store
{
    /** The value of a key, or null when there is none or its time is over. */
    public function get(string $key): ?string;

    /** Keeps a value until `$ends`, in place of the one before. */
    public function put(string $key, string $value, DateTimeImmutable $ends): void;

    /** Takes a value away, and says whether there was one. Of two calls at the same time only one may hear that there was. */
    public function delete(string $key): bool;

    /**
     * The keys that begin with `$prefix`. Only a server that is always on asks.
     *
     * @return list<string>
     */
    public function keys(string $prefix): array;

    /**
     * Gives a key to `$holder` for so many seconds, and says whether it did. It does not when another holder has the key and their time is not
     * over. The one who has it may claim it again, for longer, and gives it back with 0 seconds. It must do this in one step, as an SQL
     * "INSERT ... ON CONFLICT ... DO UPDATE ... WHERE" does. Claims and values are apart: a key can have both.
     */
    public function claim(string $key, string $holder, float $seconds): bool;
}
