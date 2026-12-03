<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Auth\LoginService;
use App\Services\YandexSmartCaptchaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LoginDiagnosticsAndFormTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function test_login_service_logs_user_not_found_and_invalid_password_without_secret(): void
    {
        Log::spy();

        $user = User::factory()->create([
            'login' => 'diag_user',
            'email' => 'diag@example.com',
            'password' => 'Wecwyf-huhnuw-8nomgu',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $service = app(LoginService::class);

        try {
            $service->attempt('missing@example.com', 'SomeSecret123');
            $this->fail('Expected ValidationException for missing user');
        } catch (ValidationException) {
        }

        try {
            $service->attempt($user->email, 'WrongSecret123');
            $this->fail('Expected ValidationException for invalid password');
        } catch (ValidationException) {
        }

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            return $message === 'Login failed'
                && ($context['reason'] ?? null) === 'user_not_found'
                && ($context['identifier_type'] ?? null) === 'email'
                && ! array_key_exists('password', $context);
        })->once();

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($user): bool {
            return $message === 'Login failed'
                && ($context['reason'] ?? null) === 'invalid_password'
                && ($context['user_id'] ?? null) === $user->id
                && ! array_key_exists('password', $context);
        })->once();
    }

    #[Test]
    public function test_smart_captcha_service_logs_failure_details_without_secret(): void
    {
        Log::spy();
        config([
            'services.yandex.smartcaptcha.server_key' => 'super-secret-key',
        ]);

        Http::fake([
            'smartcaptcha.yandexcloud.net/validate' => Http::response([
                'status' => 'failed',
                'message' => 'Invalid token',
                'host' => 'casini.ru',
            ], 200),
        ]);

        $result = app(YandexSmartCaptchaService::class)->verify('tok-123', '198.51.100.1');

        $this->assertTrue($result->isFailure());

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            return $message === 'SmartCaptcha verification failed'
                && ($context['reason'] ?? null) === 'status_not_ok'
                && ($context['captcha_message'] ?? null) === 'Invalid token'
                && ($context['host'] ?? null) === 'casini.ru'
                && ! array_key_exists('secret', $context)
                && ! array_key_exists('token', $context);
        })->once();
    }

    #[Test]
    public function test_login_form_uses_live_password_binding_and_accepts_complex_password(): void
    {
        config(['services.yandex.smartcaptcha.enabled' => false]);

        $user = User::factory()->create([
            'login' => 'complex_user',
            'email' => 'complex@example.com',
            'password' => 'Wecwyf-huhnuw-8nomgu',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        Livewire::test('pages::auth.login')
            ->assertSeeHtml('wire:model.live="password"')
            ->set('userLogin', $user->email)
            ->set('password', 'Wecwyf-huhnuw-8nomgu')
            ->call('login')
            ->assertRedirect(route('channels', absolute: false));

        $this->assertAuthenticatedAs($user);
    }
}
