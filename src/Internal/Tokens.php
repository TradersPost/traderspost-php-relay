<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use TradersPost\OAuth\TokenSet;

/**
 * The tokens of TradersPost. They leave this server only to TradersPost, and into the store only encrypted.
 *
 * @internal
 */
final readonly class Tokens
{
    /** @param list<string> $scopes */
    public function __construct(
        #[\SensitiveParameter] public string $access,
        #[\SensitiveParameter] public ?string $refresh,
        public array $scopes,
        public ?int $ends,
    ) {
    }

    public static function of(#[\SensitiveParameter] TokenSet $set): self
    {
        return new self($set->accessToken, $set->refreshToken, $set->scopes, $set->expiresAt?->getTimestamp());
    }

    public function expired(float $now): bool
    {
        return $this->ends !== null && $this->ends - $now <= Times::RENEW_BEFORE;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['access' => $this->access, 'refresh' => $this->refresh, 'scopes' => $this->scopes, 'ends' => $this->ends];
    }

    /** @param array{access: string, refresh: ?string, scopes: list<string>, ends: ?int} $kept */
    public static function fromArray(#[\SensitiveParameter] array $kept): self
    {
        return new self($kept['access'], $kept['refresh'], $kept['scopes'], $kept['ends']);
    }

    /** @return array<string, string> without the tokens, so that a dump does not show them */
    public function __debugInfo(): array
    {
        return ['tokens' => '***'];
    }
}
