<?php

namespace Tests\Feature\Integration;

use App\Models\User;
use App\Support\OAuth\PrStandOAuthBridge;
use Illuminate\Http\Request;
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
        ]);
    }

    private function issueStandState(string $provider = PrStandOAuthBridge::PROVIDER_DIRECT): string
    {
        $bridge = app(PrStandOAuthBridge::class);
        $user = new User;
        $user->id = 11;
        $request = Request::create('https://pr22.test.casini.ru/yandex-direct/connect', 'GET');
        $session = $this->app['session']->driver();
        $session->start();
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);

        return $bridge->issueState($request, ['project_id' => 7, 'popup' => true], $provider);
    }

    #[Test]
    public function test_callback_relays_bridge_state_to_pr_stand_without_exchanging_code(): void
    {
        $state = $this->issueStandState();

        $response = $this->get('https://test.casini.ru/yandex-direct/callback?'.http_build_query([
            'code' => 'auth-code-from-yandex',
            'state' => $state,
        ]));

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringStartsWith('https://pr22.test.casini.ru/yandex-direct/callback?', $location);
        $this->assertStringContainsString('code=auth-code-from-yandex', $location);
        $this->assertStringContainsString('state=', $location);
    }

    #[Test]
    public function test_callback_relays_yandex_error_to_pr_stand(): void
    {
        $state = $this->issueStandState();

        $response = $this->get('https://test.casini.ru/yandex-direct/callback?'.http_build_query([
            'error' => 'access_denied',
            'error_description' => 'User denied access',
            'state' => $state,
        ]));

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringStartsWith('https://pr22.test.casini.ru/yandex-direct/callback?', $location);
        $this->assertStringContainsString('error=access_denied', $location);
        $this->assertStringContainsString('state=', $location);
    }

    #[Test]
    public function test_callback_rejects_array_query_and_mismatched_provider(): void
    {
        $arrayResponse = $this->get('https://test.casini.ru/yandex-direct/callback?state[]=bad&code[]=bad');
        $arrayResponse->assertRedirect(route('login'));

        $metrikaState = $this->issueStandState(PrStandOAuthBridge::PROVIDER_METRIKA);
        $wrongProvider = $this->get('https://test.casini.ru/yandex-direct/callback?'.http_build_query([
            'code' => 'auth-code',
            'state' => $metrikaState,
        ]));
        $wrongProvider->assertRedirect(route('login'));

        $directState = $this->issueStandState(PrStandOAuthBridge::PROVIDER_DIRECT);
        $wrongRelayHost = $this->get('https://pr24.test.casini.ru/yandex-direct/callback?'.http_build_query([
            'code' => 'auth-code',
            'state' => $directState,
        ]));
        $wrongRelayHost->assertRedirect(route('login'));
    }

    #[Test]
    public function test_callback_rejects_bridge_to_foreign_host(): void
    {
        $payload = rtrim(strtr(base64_encode(json_encode([
            'v' => 2,
            'n' => 'inner',
            'h' => 'evil.example.com',
            'p' => PrStandOAuthBridge::PROVIDER_DIRECT,
            'exp' => time() + 600,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $payload, 'test-bridge-secret');
        $tampered = rtrim(strtr(base64_encode(json_encode([
            'bridge' => 1,
            'payload' => $payload,
            'sig' => $sig,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        $response = $this->get(route('yandex_direct.oauth.callback', [
            'code' => 'auth-code',
            'state' => $tampered,
        ]));

        $response->assertRedirect(route('login'));
    }
}
