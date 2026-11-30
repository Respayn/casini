<?php

namespace Tests\Feature\Integration;

use App\Support\OAuth\PrStandOAuthBridge;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class YandexDirectOAuthBridgeRelayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'services.yandex_direct.client_id' => 'test-client-id',
            'services.yandex_direct.client_secret' => 'test-client-secret',
            'services.yandex_direct.redirect_uri' => 'https://test.casini.ru/yandex-direct/callback',
            'services.oauth_bridge.secret' => 'test-bridge-secret',
            'services.oauth_bridge.host_pattern' => '/^pr[0-9]+\.test\.casini\.ru$/',
            'services.oauth_bridge.allowed_callback_paths' => [
                '/yandex-direct/callback',
                '/yandex-metrika/callback',
            ],
        ]);
    }

    #[Test]
    public function test_callback_relays_bridge_state_to_pr_stand_without_exchanging_code(): void
    {
        $bridge = app(PrStandOAuthBridge::class);
        $state = $bridge->wrapInnerState(
            'inner-from-stand',
            'pr22.test.casini.ru',
            '/yandex-direct/callback'
        );

        $response = $this->get('https://test.casini.ru/yandex-direct/callback?'.http_build_query([
            'code' => 'auth-code-from-yandex',
            'state' => $state,
        ]));

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringStartsWith('https://pr22.test.casini.ru/yandex-direct/callback?', $location);
        $this->assertStringContainsString('code=auth-code-from-yandex', $location);
        $this->assertStringContainsString('state=inner-from-stand', $location);
    }

    #[Test]
    public function test_callback_rejects_bridge_to_foreign_host(): void
    {
        $bridge = app(PrStandOAuthBridge::class);

        // Поддельный payload без валидного host не разворачивается → ошибка расшифровки обычного state
        $tampered = $bridge->wrapInnerState(
            'inner',
            'evil.example.com',
            '/yandex-direct/callback'
        );

        $response = $this->get(route('yandex_direct.oauth.callback', [
            'code' => 'auth-code',
            'state' => $tampered,
        ]));

        $response->assertRedirect(route('login'));
    }
}
