<?php

namespace App\Support\OAuth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * OAuth state для Директа и Метрики.
 *
 * На стенде prN: короткий подписанный state (номер + хост + провайдер + срок),
 * контекст лежит в кэше стенда 15 минут.
 *
 * На test/prod: Crypt-state с пользователем, сессией и одноразовым номером.
 * Гость на test может только переслать валидную подпись на prN.
 */
final class PrStandOAuthBridge
{
    public const PROVIDER_DIRECT = 'direct';

    public const PROVIDER_METRIKA = 'metrika';

    private const TTL_SECONDS = 900;

    /**
     * @var array<string, string>
     */
    private const PROVIDER_CALLBACKS = [
        self::PROVIDER_DIRECT => '/yandex-direct/callback',
        self::PROVIDER_METRIKA => '/yandex-metrika/callback',
    ];

    public function isConfigured(): bool
    {
        return filled(config('services.oauth_bridge.secret'));
    }

    public function isPrStandHost(?string $host = null): bool
    {
        $host = strtolower((string) ($host ?? ''));

        if ($host === '') {
            return false;
        }

        return (bool) preg_match($this->hostPattern(), $host);
    }

    public function callbackPathForProvider(string $provider): string
    {
        if (! isset(self::PROVIDER_CALLBACKS[$provider])) {
            throw new RuntimeException('Unknown OAuth provider: '.$provider);
        }

        return self::PROVIDER_CALLBACKS[$provider];
    }

    /**
     * Выдать state для Яндекса. Нужен вошедший пользователь.
     *
     * @param  array{project_id?: mixed, cache_data_id?: mixed, popup?: bool}  $context
     */
    public function issueState(Request $request, array $context, string $provider): string
    {
        $this->callbackPathForProvider($provider);

        $user = $request->user();
        if ($user === null) {
            throw new RuntimeException('OAuth state requires an authenticated user.');
        }

        $nonce = Str::random(32);
        $payload = [
            'project_id' => $context['project_id'] ?? null,
            'cache_data_id' => $context['cache_data_id'] ?? null,
            'popup' => (bool) ($context['popup'] ?? false),
            'user_id' => (int) $user->getAuthIdentifier(),
            'session_id' => (string) $request->session()->getId(),
            'nonce' => $nonce,
            'provider' => $provider,
        ];

        $host = strtolower($request->getHost());

        if ($this->isConfigured() && $this->isPrStandHost($host)) {
            Cache::put($this->contextCacheKey($nonce), $payload, self::TTL_SECONDS);

            return $this->wrapShortState($nonce, $host, $provider);
        }

        Cache::put($this->nonceCacheKey($nonce), 1, self::TTL_SECONDS);

        return base64_encode(Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)));
    }

    /**
     * @return array{return_host: string, provider: string, nonce: string, callback_path: string}|null
     */
    public function unwrapIfBridge(string $state): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $decoded = json_decode($this->base64UrlDecode($state), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (! is_array($decoded) || ($decoded['bridge'] ?? null) !== 1) {
            return null;
        }

        $payloadEncoded = $decoded['payload'] ?? null;
        $sig = $decoded['sig'] ?? null;

        if (! is_string($payloadEncoded) || ! is_string($sig) || $payloadEncoded === '' || $sig === '' || ! hash_equals($this->sign($payloadEncoded), $sig)) {
            return null;
        }

        try {
            $payload = json_decode($this->base64UrlDecode($payloadEncoded), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (! is_array($payload)) {
            return null;
        }

        $exp = $payload['exp'] ?? null;
        if (! is_int($exp) || $exp < time()) {
            return null;
        }

        $rawReturnHost = $payload['h'] ?? $payload['return_host'] ?? null;
        $rawProvider = $payload['p'] ?? $payload['provider'] ?? null;
        $rawNonce = $payload['n'] ?? $payload['nonce'] ?? null;

        if (! is_string($rawReturnHost) || ! is_string($rawProvider) || ! is_string($rawNonce)) {
            return null;
        }

        $returnHost = strtolower($rawReturnHost);
        $provider = $rawProvider;
        $nonce = $rawNonce;

        if ($nonce === '' || ! $this->isAllowedReturnHost($returnHost) || ! isset(self::PROVIDER_CALLBACKS[$provider])) {
            return null;
        }

        return [
            'return_host' => $returnHost,
            'provider' => $provider,
            'nonce' => $nonce,
            'callback_path' => self::PROVIDER_CALLBACKS[$provider],
        ];
    }

    public function shouldRelayToStand(Request $request, string $state, ?string $expectedProvider = null): bool
    {
        $envelope = $this->unwrapIfBridge($state);

        if ($envelope === null) {
            return false;
        }

        if ($expectedProvider !== null && $envelope['provider'] !== $expectedProvider) {
            return false;
        }

        $currentHost = strtolower($request->getHost());

        return $currentHost === $this->relayHost() && $currentHost !== $envelope['return_host'];
    }

    /**
     * @param  array{return_host: string, callback_path: string, nonce?: string}  $envelope
     */
    public function standCallbackUrl(
        array $envelope,
        ?string $code,
        string $bridgeState,
        ?string $error = null,
        ?string $errorDescription = null,
    ): string {
        $params = [];

        if ($code !== null && $code !== '') {
            $params['code'] = $code;
        } elseif ($error !== null && $error !== '') {
            $params['error'] = $error;
            if ($errorDescription !== null && $errorDescription !== '') {
                $params['error_description'] = $errorDescription;
            }
        }

        $params['state'] = $bridgeState;

        return 'https://'.$envelope['return_host'].$envelope['callback_path'].'?'.http_build_query($params);
    }

    /**
     * Прочитать и погасить state перед обменом кода на токены.
     *
     * @return array{project_id: mixed, cache_data_id: mixed, popup: bool}
     */
    public function consumeAuthenticatedState(Request $request, string $state, string $provider): array
    {
        $user = $request->user();
        if ($user === null) {
            throw new RuntimeException('OAuth callback requires an authenticated user.');
        }

        $bridge = $this->unwrapIfBridge($state);
        if ($bridge !== null) {
            return $this->consumeBridgeContext($request, $bridge, $provider);
        }

        return $this->consumeLocalEncryptedState($request, $state, $provider);
    }

    private function wrapShortState(string $nonce, string $returnHost, string $provider): string
    {
        $payload = [
            'v' => 2,
            'n' => $nonce,
            'h' => strtolower($returnHost),
            'p' => $provider,
            'exp' => time() + self::TTL_SECONDS,
        ];

        $encoded = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));

        return $this->base64UrlEncode(json_encode([
            'bridge' => 1,
            'payload' => $encoded,
            'sig' => $this->sign($encoded),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array{return_host: string, provider: string, nonce: string, callback_path: string}  $bridge
     * @return array{project_id: mixed, cache_data_id: mixed, popup: bool}
     */
    private function consumeBridgeContext(Request $request, array $bridge, string $provider): array
    {
        if ($bridge['provider'] !== $provider) {
            throw new RuntimeException('OAuth provider mismatch.');
        }

        if (strtolower($request->getHost()) !== $bridge['return_host']) {
            throw new RuntimeException('OAuth return host mismatch.');
        }

        $key = $this->contextCacheKey($bridge['nonce']);
        $payload = Cache::get($key);

        if (! is_array($payload)) {
            throw new RuntimeException('OAuth state is missing or already used.');
        }

        $this->assertOwner($request, $payload);

        if (! Cache::add($this->consumedCacheKey($bridge['nonce']), 1, self::TTL_SECONDS)) {
            throw new RuntimeException('OAuth state is missing or already used.');
        }

        Cache::forget($key);

        return [
            'project_id' => $payload['project_id'] ?? null,
            'cache_data_id' => $payload['cache_data_id'] ?? null,
            'popup' => (bool) ($payload['popup'] ?? false),
        ];
    }

    /**
     * @return array{project_id: mixed, cache_data_id: mixed, popup: bool}
     */
    private function consumeLocalEncryptedState(Request $request, string $state, string $provider): array
    {
        $encryptedState = base64_decode($state, true);
        if ($encryptedState === false || $encryptedState === '') {
            throw new RuntimeException('Invalid OAuth state encoding.');
        }

        try {
            $payload = json_decode(Crypt::decryptString($encryptedState), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new RuntimeException('Unable to decrypt OAuth state.', 0, $e);
        }

        if (! is_array($payload)) {
            throw new RuntimeException('Invalid OAuth state payload.');
        }

        if (($payload['provider'] ?? null) !== $provider) {
            throw new RuntimeException('OAuth provider mismatch.');
        }

        $this->assertOwner($request, $payload);

        $nonce = (string) ($payload['nonce'] ?? '');
        $nonceKey = $this->nonceCacheKey($nonce);
        if ($nonce === '' || ! Cache::get($nonceKey)) {
            throw new RuntimeException('OAuth state is missing or already used.');
        }

        if (! Cache::add($this->consumedCacheKey($nonce), 1, self::TTL_SECONDS)) {
            throw new RuntimeException('OAuth state is missing or already used.');
        }

        Cache::forget($nonceKey);

        return [
            'project_id' => $payload['project_id'] ?? null,
            'cache_data_id' => $payload['cache_data_id'] ?? null,
            'popup' => (bool) ($payload['popup'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertOwner(Request $request, array $payload): void
    {
        $user = $request->user();
        $expectedUserId = (int) ($payload['user_id'] ?? 0);
        $expectedSessionId = (string) ($payload['session_id'] ?? '');

        if ($user === null || (int) $user->getAuthIdentifier() !== $expectedUserId) {
            throw new RuntimeException('OAuth state user mismatch.');
        }

        if ($expectedSessionId === '' || $expectedSessionId !== (string) $request->session()->getId()) {
            throw new RuntimeException('OAuth state session mismatch.');
        }
    }

    private function contextCacheKey(string $nonce): string
    {
        return 'oauth_bridge_ctx:'.$nonce;
    }

    private function nonceCacheKey(string $nonce): string
    {
        return 'oauth_local_nonce:'.$nonce;
    }

    private function consumedCacheKey(string $nonce): string
    {
        return 'oauth_state_used:'.$nonce;
    }

    private function isAllowedReturnHost(string $host): bool
    {
        return $this->isPrStandHost($host);
    }

    private function hostPattern(): string
    {
        return (string) config(
            'services.oauth_bridge.host_pattern',
            '/^pr[0-9]+\.test\.casini\.ru$/'
        );
    }

    private function relayHost(): string
    {
        return strtolower((string) config('services.oauth_bridge.relay_host', 'test.casini.ru'));
    }

    private function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, (string) config('services.oauth_bridge.secret'));
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        $remainder = strlen($value) % 4;
        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        if ($decoded === false) {
            throw new \InvalidArgumentException('Invalid base64url payload.');
        }

        return $decoded;
    }
}
