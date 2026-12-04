<?php

namespace App\Support;

use App\Models\User;

/**
 * Закрывает вход на тестовом стенде для всех, кроме allowlist user id.
 * Включается только флагом env, на проде по умолчанию выключен.
 */
class StagingLoginLockdown
{
    public function enabled(): bool
    {
        return (bool) config('auth.staging_login_lockdown.enabled', false);
    }

    /**
     * @return list<int>
     */
    public function allowedUserIds(): array
    {
        $ids = config('auth.staging_login_lockdown.allowed_user_ids', [1]);

        if (! is_array($ids)) {
            return [1];
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    public function productionLoginUrl(): string
    {
        $url = trim((string) config('auth.staging_login_lockdown.production_login_url', 'https://casini.ru/login'));

        return $url !== '' ? $url : 'https://casini.ru/login';
    }

    public function allows(User $user): bool
    {
        if (! $this->enabled()) {
            return true;
        }

        return in_array((int) $user->id, $this->allowedUserIds(), true);
    }
}
