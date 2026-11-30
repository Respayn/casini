<?php

namespace Tests\Unit\Support\OAuth;

use App\Support\OAuth\PrStandOAuthBridge;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PrStandOAuthBridgeTest extends TestCase
{
    private PrStandOAuthBridge $bridge;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.oauth_bridge.secret' => 'test-bridge-secret',
            'services.oauth_bridge.host_pattern' => '/^pr[0-9]+\.test\.casini\.ru$/',
            'services.oauth_bridge.allowed_callback_paths' => [
                '/yandex-direct/callback',
                '/yandex-metrika/callback',
            ],
        ]);

        $this->bridge = new PrStandOAuthBridge;
    }

    #[Test]
    public function test_wraps_and_unwraps_valid_envelope(): void
    {
        $state = $this->bridge->wrapInnerState(
            'inner-state-value',
            'pr22.test.casini.ru',
            '/yandex-direct/callback'
        );

        $envelope = $this->bridge->unwrapIfBridge($state);

        $this->assertNotNull($envelope);
        $this->assertSame('pr22.test.casini.ru', $envelope['return_host']);
        $this->assertSame('/yandex-direct/callback', $envelope['callback_path']);
        $this->assertSame('inner-state-value', $envelope['inner_state']);
    }

    #[Test]
    public function test_rejects_foreign_return_host(): void
    {
        $state = $this->bridge->wrapInnerState(
            'inner',
            'evil.example.com',
            '/yandex-direct/callback'
        );

        $this->assertNull($this->bridge->unwrapIfBridge($state));
    }

    #[Test]
    public function test_rejects_unknown_callback_path(): void
    {
        $state = $this->bridge->wrapInnerState(
            'inner',
            'pr22.test.casini.ru',
            '/admin/callback'
        );

        $this->assertNull($this->bridge->unwrapIfBridge($state));
    }

    #[Test]
    public function test_does_not_relay_when_already_on_stand_host(): void
    {
        $state = $this->bridge->wrapInnerState(
            'inner',
            'pr22.test.casini.ru',
            '/yandex-direct/callback'
        );

        $request = Request::create(
            'https://pr22.test.casini.ru/yandex-direct/callback',
            'GET',
            ['state' => $state, 'code' => 'x']
        );

        $this->assertFalse($this->bridge->shouldRelayToStand($request, $state));
    }

    #[Test]
    public function test_relays_from_test_host_to_stand(): void
    {
        $state = $this->bridge->wrapInnerState(
            'inner',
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

        $url = $this->bridge->standCallbackUrl($envelope, 'auth-code');
        $this->assertStringStartsWith('https://pr22.test.casini.ru/yandex-direct/callback?', $url);
        $this->assertStringContainsString('code=auth-code', $url);
        $this->assertStringContainsString('state=inner', $url);
    }

    #[Test]
    public function test_encode_state_leaves_plain_on_test_host(): void
    {
        $request = Request::create('https://test.casini.ru/yandex-direct/connect', 'GET');

        $encoded = $this->bridge->encodeStateForRequest(
            $request,
            'plain-inner',
            '/yandex-direct/callback'
        );

        $this->assertSame('plain-inner', $encoded);
    }

    #[Test]
    public function test_encode_state_wraps_on_pr_stand_host(): void
    {
        $request = Request::create('https://pr7.test.casini.ru/yandex-direct/connect', 'GET');

        $encoded = $this->bridge->encodeStateForRequest(
            $request,
            'plain-inner',
            '/yandex-direct/callback'
        );

        $this->assertNotSame('plain-inner', $encoded);
        $envelope = $this->bridge->unwrapIfBridge($encoded);
        $this->assertNotNull($envelope);
        $this->assertSame('pr7.test.casini.ru', $envelope['return_host']);
    }
}
