<?php

declare(strict_types=1);

namespace TradersPost\Relay\Tests;

use TradersPost\Relay\Internal\Times;

final class SignInTest extends RelayTestCase
{
    public function testTheClientGetsATokenOfThisServerAndNeverOneOfTradersPost(): void
    {
        $app = $this->app();
        $back = $app->comeBack();
        self::assertStringStartsWith(App::CLIENT . '?', $back->headers['location']);
        self::assertSame(['mine', $app->web->address], [$back->told('state'), $back->told('iss')]);
        $taken = $app->take($back->told('code'))->body;
        self::assertStringNotContainsString('access-1', $taken);
        self::assertStringNotContainsString('refresh', $taken);

        $token = $app->signIn();
        self::assertSame(FakeTradersPost::ACCOUNT, $app->call('GET', '/v1/account', $token)->body);
        self::assertSame('{"hello":"Test account"}', $app->call('GET', '/hello', $token)->body);
        // Once more to learn who it is.
        self::assertSame(['access-2', 'access-2', 'access-2'], array_column($this->fake->to('/v1/account'), 'token'));
    }

    public function testASignInOnlyGoesBackToTheClient(): void
    {
        $app = $this->app();

        foreach (['https://evil.test/', 'com.example.app://other', 'http://localhost.evil.test/', 'http://localhost/x', ''] as $address) {
            self::assertSame(400, $app->ask($address)->status, $address);
        }

        self::assertSame(302, $app->ask('http://localhost:8081')->status);
    }

    public function testItNeverAsksForRealMoney(): void
    {
        $asked = $this->app()->ask(scope: 'read:account write:trading:live write:trading:paper');
        self::assertSame('read:account write:trading:paper', $asked->told('scope'));
    }

    public function testACodeWorksOnceAndOnlyForWhoAsked(): void
    {
        $app = $this->app();
        self::assertSame('{"error":"invalid_grant"}', $app->take($app->comeBack()->told('code'), str_repeat('w', 43))->body);
        $code = $app->comeBack()->told('code');
        self::assertSame(200, $app->take($code)->status);
        self::assertSame(400, $app->take($code)->status);
    }

    public function testThePersonCanSayNo(): void
    {
        $app = $this->app();
        self::assertSame('access_denied', $app->comeBack('error', 'access_denied')->told('error'));
        self::assertSame(400, $app->call('GET', '/oauth/back?state=invented&code=x')->status);
    }

    public function testSigningOutEndsItAtTradersPostToo(): void
    {
        $app = $this->app();
        $token = $app->signIn();
        self::assertSame(200, $app->signOut($token)->status);
        self::assertStringContainsString('refresh-1', $this->fake->to('/oauth/revoke')[0]['body']);
        self::assertSame(401, $app->call('GET', '/v1/account', $token)->status);
    }

    public function testItRegistersAgainBeforeTradersPostForgetsIt(): void
    {
        $app = $this->app();
        $app->signIn();
        $this->fake->lasts = 40 * 24 * 3600;
        $token = $app->signIn();
        self::assertCount(1, $this->fake->to('/oauth/register'));
        $app->times->ahead = Times::REGISTERED + 1;
        $app->signIn();
        $app->signIn();
        self::assertCount(2, $this->fake->to('/oauth/register'));
        self::assertSame(200, $app->call('GET', '/v1/account', $token)->status);
        $app->times->ahead = Times::SESSION + 1;
        self::assertSame(401, $app->call('GET', '/v1/account', $token)->status);
    }

    public function testAPageOfTheClientMayAsk(): void
    {
        $app = $this->app();
        self::assertSame('*', $app->call('GET', '/.well-known/oauth-authorization-server')->headers['access-control-allow-origin']);
        self::assertSame('*', $app->call('GET', '/v1/account')->headers['access-control-allow-origin']);
    }
}
