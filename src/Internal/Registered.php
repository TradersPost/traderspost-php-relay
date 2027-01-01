<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use TradersPost\OAuth\OAuthMetadata;

/**
 * This server, as an app that TradersPost knows. Tokens are only renewed by the app they were given to, so each sign-in keeps it.
 *
 * @internal
 */
final readonly class Registered
{
    public function __construct(public string $clientId, public string $issuer, public string $authorize, public string $token, public string $revoke)
    {
    }

    public static function of(string $clientId, OAuthMetadata $about): self
    {
        return new self($clientId, $about->issuer, $about->authorizationEndpoint, $about->tokenEndpoint, $about->revocationEndpoint);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return ['clientId' => $this->clientId, 'issuer' => $this->issuer, 'authorize' => $this->authorize, 'token' => $this->token, 'revoke' => $this->revoke];
    }

    /** @param array<string, string> $kept */
    public static function fromArray(array $kept): self
    {
        return new self($kept['clientId'], $kept['issuer'], $kept['authorize'], $kept['token'], $kept['revoke']);
    }
}
