<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use TradersPost\Exception\TradersPostException;
use TradersPost\OAuth\OAuth;
use TradersPost\OAuth\OAuthException;
use TradersPost\OAuth\Scope;
use TradersPost\Relay\Config;
use TradersPost\Relay\Refused;
use TradersPost\Relay\Relay;

/**
 * The sign-in, as the client sees it.
 *
 * To the client this server looks like TradersPost. But the tokens of TradersPost stay here. The client gets a token of this server, which opens
 * nothing else. It is sent in a header and never in a cookie, so no other page can use it and there is nothing to forge.
 *
 * @internal
 */
final class SignIn
{
    private readonly string $address;
    /** @var Together<Registered> */
    private readonly Together $registered;

    public function __construct(
        private readonly Config $config,
        private readonly Api $api,
        private readonly Vault $vault,
        private readonly Sessions $sessions,
        private readonly People $people,
        private readonly Times $times,
    ) {
        $this->address = rtrim($config->address, '/');
        $this->registered = new Together($this->registered(...));
    }

    public function about(): Response
    {
        $at = $this->address . '/oauth';

        return Relay::json([
            'issuer' => $this->address,
            'authorization_endpoint' => $at . '/authorize',
            'token_endpoint' => $at . '/token',
            'registration_endpoint' => $at . '/register',
            'revocation_endpoint' => $at . '/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    /** There is one client, this app's own. */
    public function register(): Response
    {
        return Relay::json(['client_id' => 'client', 'token_endpoint_auth_method' => 'none'], 201);
    }

    /** Sends the person on to TradersPost. The client proves with its challenge that it is the one that asked. */
    public function authorize(Request $request): Response
    {
        $asked = self::fields($request->getUri()->getQuery());
        $address = $asked['redirect_uri'] ?? '';
        $challenge = $asked['code_challenge'] ?? '';

        if (! in_array(self::withoutPort($address), array_map(self::withoutPort(...), $this->config->clientAddresses), true)) {
            throw new Refused(400, 'invalid_request', 'This address is not one of the client of this app.');
        }

        if (($asked['code_challenge_method'] ?? '') !== 'S256' || $challenge === '') {
            throw new Refused(400, 'invalid_request', 'A sign-in needs a code challenge.');
        }

        $app = $this->registered->run();
        $wanted = explode(' ', $asked['scope'] ?? '');
        $scopes = array_filter($this->config->scopes, static fn (Scope $scope): bool => in_array($scope->value, $wanted, true));
        $ours = $this->api->oauth($app)->newAuthorizationRequest($this->back(), $scopes ?: [Scope::READ_ACCOUNT]);

        // In the store, as this server can fall asleep or the person can come back to another process.
        $this->vault->save('signin/' . Secret::hash($ours->state), [
            'address' => $address,
            'state' => $asked['state'] ?? '',
            'challenge' => $challenge,
            'app' => $app->toArray(),
            'verifier' => $ours->codeVerifier,
        ], $this->times->now() + Times::SIGN_IN);

        return new Response(302, ['Location' => $ours->url]);
    }

    /** TradersPost sends the person here. The tokens stay, and the client gets a code of this server. */
    public function comeBack(Request $request): Response
    {
        $state = self::fields($request->getUri()->getQuery())['state'] ?? '';
        /** @var array{address: string, state: string, challenge: string, app: array<string, string>, verifier: string}|null $asked */
        $asked = $this->vault->take('signin/' . Secret::hash($state));

        if ($asked === null) {
            throw new Refused(400, 'invalid_request', 'This sign-in is over. Start it again.');
        }

        $app = Registered::fromArray($asked['app']);
        $answer = ['state' => $asked['state'], 'iss' => $this->address];

        try {
            $code = OAuth::parseCallback($this->back() . '?' . $request->getUri()->getQuery(), $state, $app->issuer);
            $tokens = $this->api->oauth($app)->exchange($code, $this->back(), $asked['verifier']);
        } catch (TradersPostException $error) {
            $tokens = null;
            $answer['error'] = $error instanceof OAuthException && $error->errorCode === 'access_denied' ? 'access_denied' : 'server_error';
        }

        if ($tokens !== null) {
            $answer['code'] = Secret::make();
            $kept = ['address' => $asked['address'], 'challenge' => $asked['challenge'], 'app' => $asked['app'], 'tokens' => Tokens::of($tokens)->toArray()];
            $this->vault->save('code/' . Secret::hash($answer['code']), $kept, $this->times->now() + Times::SIGN_IN);
            $this->vault->save($this->registeredAt(), $asked['app'], $this->times->now() + Times::REGISTERED);
        }

        $mark = str_contains($asked['address'], '?') ? '&' : '?';

        return new Response(302, ['Location' => $asked['address'] . $mark . http_build_query($answer)]);
    }

    /** Takes the code, once, for a token of this server. */
    public function token(Request $request): Response
    {
        $sent = self::fields($request->getBody()->buffer());
        /** @var array{address: string, challenge: string, app: array<string, string>, tokens: array{scopes: list<string>}}|null $code */
        $code = $this->vault->take('code/' . Secret::hash($sent['code'] ?? ''));

        if (
            $code === null
            || ($sent['redirect_uri'] ?? '') !== $code['address']
            || ! hash_equals($code['challenge'], OAuth::codeChallenge($sent['code_verifier'] ?? ''))
        ) {
            return Relay::json(['error' => 'invalid_grant'], 400);
        }

        $token = Secret::make();
        $key = Secret::hash($token);
        $ends = (int) $this->times->now() + Times::SESSION;
        $made = ['app' => $code['app'], 'tokens' => $code['tokens'], 'scopes' => $code['tokens']['scopes'], 'ends' => $ends];
        $this->vault->save('session/' . $key, $made, $ends);
        $who = $this->sessions->remember($key, $made);

        if ($this->config->alwaysOn) {
            // Your own code starts at the sign-in, and not only when the client first asks for something.
            $this->people->joinSoon($who);
        }

        $response = Relay::json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => Times::SESSION,
            'scope' => implode(' ', $made['scopes']),
        ]);
        $response->setHeader('Cache-Control', 'no-store');

        return $response;
    }

    /** Signs out: here, and at TradersPost. */
    public function revoke(Request $request): Response
    {
        $who = $this->sessions->find(Secret::hash(self::fields($request->getBody()->buffer())['token'] ?? ''));

        if ($who !== null) {
            // A renewal that is going on ends first, and the tokens are read again, as another process may have renewed them.
            $this->vault->alone('renew/' . $who->key, Times::RENEWAL, function () use ($who): void {
                /** @var array{tokens: array{access: string, refresh: ?string}}|null $now */
                $now = $this->vault->load($who->at());
                $this->sessions->forget($who);

                if ($now !== null) {
                    $this->api->oauth($who->app)->revoke($now['tokens']['refresh'] ?? $now['tokens']['access']);
                }
            });
        }

        return new Response(200);
    }

    /** Makes this server known to TradersPost, at the first sign-in. */
    private function registered(): Registered
    {
        /** @var array<string, string>|null $known */
        $known = $this->vault->load($this->registeredAt());

        if ($known !== null) {
            return Registered::fromArray($known);
        }

        $about = $this->api->oauth()->discover();
        $made = $this->api->oauth()->withMetadata($about)->register($this->config->name, [$this->back()]);
        $app = Registered::of($made->clientId, $about);
        $this->vault->save($this->registeredAt(), $app->toArray(), $this->times->now() + Times::REGISTERED);

        return $app;
    }

    /** Where the store has this server as an app. It is another app when its address changes. */
    private function registeredAt(): string
    {
        return 'app/' . Secret::hash("{$this->api->address} {$this->address} {$this->config->name}");
    }

    private function back(): string
    {
        return $this->address . '/oauth/back';
    }

    /** On this computer the port can change, so it does not count there. */
    private static function withoutPort(string $address): string
    {
        return preg_match('~\A(http://(?:localhost|127\.0\.0\.1))(?::[0-9]+)?/?\z~', $address, $here) === 1 ? $here[1] . '/' : $address;
    }

    /** @return array<array-key, string> */
    private static function fields(#[\SensitiveParameter] string $query): array
    {
        parse_str($query, $fields);

        return array_filter($fields, is_string(...));
    }
}
