<?php

namespace App\Services\Auth;

use App\Enums\UserAccountStatus;
use App\Mail\VerifyRegistrationMail;
use App\Models\User;
use App\Support\StagingLoginLockdown;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

class LoginService
{
    public function __construct(
        private readonly StagingLoginLockdown $stagingLoginLockdown,
    ) {}

    /**
     * @throws ValidationException
     */
    public function attempt(string $loginOrEmail, string $password): User
    {
        $identifier = trim($loginOrEmail);
        $user = $this->findByLoginOrEmail($identifier);

        if ($user === null || ! Hash::check($password, $user->password)) {
            Log::warning('Login failed', [
                'reason' => $user === null ? 'user_not_found' : 'invalid_password',
                'user_id' => $user?->id,
                'identifier_type' => str_contains($identifier, '@') ? 'email' : 'login',
                'identifier_length' => mb_strlen($identifier),
                'password_length' => strlen($password),
            ]);

            throw ValidationException::withMessages([
                'userLogin' => __('auth.failed'),
            ]);
        }

        if (! $user->is_active) {
            $status = $user->accountStatus();

            Log::warning('Login failed', [
                'reason' => $status->value,
                'user_id' => $user->id,
            ]);

            // Ключ error bag / session для баннера на login.blade.php (inactive | pending_email), не поле userLogin.
            throw ValidationException::withMessages([
                $status->value => $this->inactiveMessage($user),
            ]);
        }

        if (! $this->stagingLoginLockdown->allows($user)) {
            throw ValidationException::withMessages([
                'staging_lockdown' => __('auth.staging_lockdown'),
            ]);
        }

        Auth::login($user);

        return $user;
    }

    public function inactiveMessage(User $user): string
    {
        return $user->accountStatus() === UserAccountStatus::PendingEmail
            ? __('auth.pending_email')
            : __('auth.inactive');
    }

    public function findByLoginOrEmail(string $loginOrEmail): ?User
    {
        $identifier = mb_strtolower(trim($loginOrEmail));

        if ($identifier === '') {
            return null;
        }

        return User::query()
            ->where(function ($query) use ($identifier): void {
                $query->whereRaw('LOWER(login) = ?', [$identifier])
                    ->orWhereRaw('LOWER(email) = ?', [$identifier]);
            })
            ->first();
    }

    /**
     * Повторная отправка письма подтверждения.
     * Требует верный пароль; не раскрывает, существует ли другой аккаунт.
     *
     * @return bool true, если письмо реально отправлено
     */
    public function resendVerificationEmail(string $loginOrEmail, string $password): bool
    {
        $user = $this->findByLoginOrEmail($loginOrEmail);

        if ($user === null || ! Hash::check($password, $user->password)) {
            return false;
        }

        if ($user->accountStatus() !== UserAccountStatus::PendingEmail) {
            return false;
        }

        $this->sendVerificationEmail($user);

        return true;
    }

    public function sendVerificationEmail(User $user): void
    {
        $verifyUrl = URL::temporarySignedRoute(
            'register.verify',
            now()->addDay(),
            ['user' => $user->id],
        );

        Mail::to($user->email)->send(new VerifyRegistrationMail(
            email: $user->email,
            verifyUrl: $verifyUrl,
        ));
    }
}
