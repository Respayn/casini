<?php

namespace App\Support\OAuth;

use Illuminate\Http\Request;

/**
 * Подписанная обёртка state для стендов prN.test.casini.ru.
 *
 * Яндекс возвращает код только на test.casini.ru. Дверь на тесте
 * пересылает код обратно на стенд, не сохраняя токены.
 */
final class PrStandOAuthBridge
{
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

    public function wrapInnerState(string $innerState, string $returnHost, string $callbackPath): string
    {
        $payload = [
            'v' => 1,
            'return_host' => strtolower($returnHost),
            'callback_path' => $callbackPath,
            'inner_state' => $innerState,
            'exp' => time() + 900,
        ];

        $encoded = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));

        return $this->base64UrlEncode(json_encode([
            'bridge' => 1,
            'payload' => $encoded,
            'sig' => $this->sign($encoded),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{return_host: string, callback_path: string, inner_state: string}|null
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

        $payloadEncoded = (string) ($decoded['payload'] ?? '');
        $sig = (string) ($decoded['sig'] ?? '');

        if ($payloadEncoded === '' || $sig === '' || ! hash_equals($this->sign($payloadEncoded), $sig)) {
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

        $exp = (int) ($payload['exp'] ?? 0);
        if ($exp < time()) {
            return null;
        }

        $returnHost = strtolower((string) ($payload['return_host'] ?? ''));
        $callbackPath = (string) ($payload['callback_path'] ?? '');
        $innerState = (string) ($payload['inner_state'] ?? '');

        if (! $this->isAllowedReturnHost($returnHost) || ! $this->isAllowedCallbackPath($callbackPath) || $innerState === '') {
            return null;
        }

        return [
            'return_host' => $returnHost,
            'callback_path' => $callbackPath,
            'inner_state' => $innerState,
        ];
    }

    public function shouldRelayToStand(Request $request, string $state): bool
    {
        $envelope = $this->unwrapIfBridge($state);

        if ($envelope === null) {
            return false;
        }

        $currentHost = strtolower($request->getHost());

        return $currentHost !== $envelope['return_host'];
    }

    public function standCallbackUrl(array $envelope, string $code): string
    {
        $query = http_build_query([
            'code' => $code,
            'state' => $envelope['inner_state'],
        ]);

        return 'https://'.$envelope['return_host'].$envelope['callback_path'].'?'.$query;
    }

    public function encodeStateForRequest(Request $request, string $innerState, string $callbackPath): string
    {
        $host = strtolower($request->getHost());

        if (! $this->isConfigured() || ! $this->isPrStandHost($host)) {
            return $innerState;
        }

        return $this->wrapInnerState($innerState, $host, $callbackPath);
    }

    private function isAllowedReturnHost(string $host): bool
    {
        return $this->isPrStandHost($host);
    }

    private function isAllowedCallbackPath(string $path): bool
    {
        $allowed = config('services.oauth_bridge.allowed_callback_paths', []);

        return in_array($path, $allowed, true);
    }

    private function hostPattern(): string
    {
        return (string) config(
            'services.oauth_bridge.host_pattern',
            '/^pr[0-9]+\.test\.casini\.ru$/'
        );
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
