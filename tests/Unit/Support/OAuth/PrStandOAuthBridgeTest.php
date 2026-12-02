<?php

namespace Tests\Unit\Support\OAuth;

use App\Support\OAuth\PrStandOAuthBridge;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PrStandOAuthBridgeTest extends TestCase
{
    private PrStandOAuthBridge $bridge;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'services.oauth_bridge.secret' => 'test-bridge-secret',
            'services.oauth_bridge.host_pattern' => '/^pr[0-9]+\.test\.casini\.ru$/',
        ]);

        $this->bridge = new PrStandOAuthBridge;
        Cache::flush();
    }

    #[Test]
    public function test_stand_state_is_short_and_round_trips(): void
    {
        $user = $this->fakeUser(11);
        $request = $this->makeAuthRequest('https://pr22.test.casini.ru/yandex-direct/connect', $user);

        $state = $this->bridge->issueState($request, [
            'project_id' => 7,
            'cache_data_id' => 'lw-1',
            'popup' => true,
        ], PrStandOAuthBridge::PROVIDER_DIRECT);

        $this->assertLessThan(1024, strlen($state));

        $envelope = $this->bridge->unwrapIfBridge($state);
        $this->assertNotNull($envelope);
        $this->assertSame('pr22.test.casini.ru', $envelope['return_host']);
        $this->assertSame(PrStandOAuthBridge::PROVIDER_DIRECT, $envelope['provider']);
        $this->assertSame('/yandex-direct/callback', $envelope['callback_path']);
        $this->assertArrayNotHasKey('inner_state', $envelope);
    }

    #[Test]
    public function test_local_state_includes_owner_and_is_under_limit(): void
    {
        $user = $this->fakeUser(22);
        $request = $this->makeAuthRequest('https://test.casini.ru/yandex-direct/connect', $user);

        $state = $this->bridge->issueState($request, [
            'project_id' => 1,
            'cache_data_id' => 'cache',
            'popup' => true,
        ], PrStandOAuthBridge::PROVIDER_DIRECT);

        $this->assertNull($this->bridge->unwrapIfBridge($state));
        $this->assertLessThan(1024, strlen($state));

        $consumed = $this->bridge->consumeAuthenticatedState(
            $request,
            $state,
            PrStandOAuthBridge::PROVIDER_DIRECT
        );
        $this->assertTrue($consumed['popup']);
        $this->assertSame(1, $consumed['project_id']);

        $this->expectException(\RuntimeException::class);
        $this->bridge->consumeAuthenticatedState(
            $request,
            $state,
            PrStandOAuthBridge::PROVIDER_DIRECT
        );
    }

    #[Test]
    public function test_rejects_foreign_return_host(): void
    {
        $state = $this->bridge->wrapInnerState(
            'nonce-1',
            'evil.example.com',
            '/yandex-direct/callback'
        );

        $this->assertNull($this->bridge->unwrapIfBridge($state));
    }

    #[Test]
    public function test_relays_from_test_host_to_stand_with_same_bridge_state(): void
    {
        $state = $this->bridge->wrapInnerState(
            'nonce-relay',
            'pr22.test.casini.ru',
            '/yandex-direct/callback'
        );

        $request = Request::create(
            'https://test.casini.ru/yandex-direct/callback',
            'GET',
            ['state' => $state, 'code' => 'auth-code']
        );

        $this->assertTrue($this->bridge->shouldRelayToStand($request, $state));

        $envelope = $this->bridge->unwrapIfBridge($state);
        $this->assertNotNull($envelope);

        $url = $this->bridge->standCallbackUrl($envelope, 'auth-code', $state);
        $this->assertStringStartsWith('https://pr22.test.casini.ru/yandex-direct/callback?', $url);
        $this->assertStringContainsString('code=auth-code', $url);
        $this->assertStringContainsString('state=', $url);
        $this->assertStringNotContainsString('state=nonce-relay', $url);
    }

    #[Test]
    public function test_consume_rejects_other_user(): void
    {
        $owner = $this->fakeUser(1);
        $other = $this->fakeUser(2);

        $request = $this->makeAuthRequest('https://test.casini.ru/yandex-direct/connect', $owner);

        $state = $this->bridge->issueState($request, [
            'project_id' => 1,
            'popup' => false,
        ], PrStandOAuthBridge::PROVIDER_METRIKA);

        $otherRequest = $this->makeAuthRequest('https://test.casini.ru/yandex-metrika/callback', $other);

        $this->expectException(\RuntimeException::class);
        $this->bridge->consumeAuthenticatedState(
            $otherRequest,
            $state,
            PrStandOAuthBridge::PROVIDER_METRIKA
        );
    }

    private function makeAuthRequest(string $url, Authenticatable $user): Request
    {
        $request = Request::create($url, 'GET');
        $session = $this->app['session']->driver();
        $session->start();
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function fakeUser(int $id): Authenticatable
    {
        return new class($id) implements Authenticatable
        {
            public function __construct(private int $id) {}

            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): mixed
            {
                return $this->id;
            }

            public function getAuthPasswordName(): string
            {
                return 'password';
            }

            public function getAuthPassword(): string
            {
                return '';
            }

            public function getRememberToken(): ?string
            {
                return null;
            }

            public function setRememberToken($value): void {}

            public function getRememberTokenName(): string
            {
                return 'remember_token';
            }
        };
    }
}
