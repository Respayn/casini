<?php

namespace App\Services;

use App\OperationResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class YandexSmartCaptchaService
{
    public function verify(string $token, string $clientIp): OperationResult
    {
        try {
            $response = Http::asForm()->post('https://smartcaptcha.yandexcloud.net/validate', [
                'secret' => config('services.yandex.smartcaptcha.server_key'),
                'token' => $token,
                'ip' => $clientIp,
            ]);
        } catch (\Throwable $e) {
            Log::warning('SmartCaptcha verification failed', [
                'reason' => 'http_exception',
                'message' => $e->getMessage(),
                'host' => request()?->getHost(),
                'ip' => $clientIp,
            ]);

            return OperationResult::failure('Капча не пройдена. Попробуйте ещё раз.');
        }

        if (! ($response->json('status') === 'ok')) {
            Log::warning('SmartCaptcha verification failed', [
                'reason' => 'status_not_ok',
                'http_status' => $response->status(),
                'captcha_status' => $response->json('status'),
                'captcha_message' => $response->json('message'),
                'host' => $response->json('host') ?: request()?->getHost(),
                'ip' => $clientIp,
                'token_present' => trim($token) !== '',
            ]);

            return OperationResult::failure('Капча не пройдена. Попробуйте ещё раз.');
        }

        return OperationResult::success();
    }
}
