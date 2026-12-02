<?php

namespace App\Repositories;

use App\Data\UserData;
use App\Models\Client;
use App\Models\Project;
use App\Models\RateUser;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class UserRepository extends EloquentRepository
{
    protected array $defaultWith = ['roles'];

    public function model(): string
    {
        return User::class;
    }

    protected function queryWith(array $with = [])
    {
        $with = array_unique(array_merge($this->defaultWith, $with));

        return parent::queryWith($with);
    }

    /**
     * Получить всех пользователей (UserData-коллекция)
     */
    public function all(array $with = []): Collection
    {
        return UserData::collect(
            $this->queryWith($with)->get()
        );
    }

    /**
     * Получить пользователей агентства (и только активных, если нужно)
     */
    public function allByAgency(int $agencyId, ?bool $onlyActive = null, array $with = []): Collection
    {
        $with = array_merge($with, ['latestRate.rate']); // Жадная загрузка!

        $query = $this->queryWith($with)
            ->whereHas('agencies', fn ($q) => $q->where('agency_id', $agencyId));

        if (! empty($onlyActive)) {
            $query->where('is_active', $onlyActive);
        }

        return $query->get()->map(function ($user) {
            return new UserData(
                id: $user->id,
                login: $user->login,
                email: $user->email,
                roles: new Collection($user->roles),
                first_name: $user->first_name,
                last_name: $user->last_name,
                is_active: $user->is_active,
                rate_name: optional($user->latestRate?->rate)->name,
                rate_value: $user->latestRate?->rateValue->value,
                email_verified_at: $user->email_verified_at,
            );
        });
    }

    /**
     * Найти пользователя по id (UserData или null)
     */
    public function find(int $id, array $with = []): ?UserData
    {
        $user = $this->queryWith($with)->find($id);

        return $user ? UserData::fromLivewire($user) : null;
    }

    /**
     * Найти пользователя по логину (UserData или null)
     */
    public function findByLogin(string $login, array $with = []): ?UserData
    {
        $user = $this->queryWith($with)->where('login', $login)->first();

        return $user ? UserData::fromLivewire($user) : null;
    }

    /**
     * Получить активного пользователя по email
     */
    public function findActiveByEmail(string $email, array $with = []): ?UserData
    {
        $user = $this->queryWith($with)
            ->where('email', $email)
            ->where('is_active', true)
            ->first();

        return $user ? UserData::fromLivewire($user) : null;
    }

    /**
     * Создать пользователя и сохранить ставку (история в rate_user)
     */
    public function createWithRate(array $data): User
    {
        return DB::transaction(function () use ($data) {
            // 1. Создаем пользователя
            $user = User::create([
                'login' => $data['login'],
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'is_active' => ! empty($data['is_active']),
                'email' => $data['email'],
                'phone' => $data['phone'],
                'image_path' => $data['image_path'] ?? null,
                'megaplan_id' => $data['megaplan_id'] ?? null,
                'bitrix24_id' => $this->normalizeBitrix24Id($data['bitrix24_id'] ?? null),
                'enable_important_notifications' => ! empty($data['enable_important_notifications']),
                'enable_notifications' => ! empty($data['enable_notifications']),
                'email_verified_at' => $data['email_verified_at'] ?? null,
                'password' => $data['password'] ?? Str::random(12),
            ]);

            // 2. Привязка к агентству (если нужно, иначе убери этот блок)
            if (! empty($data['agency_id'])) {
                // Если связь через "agencies"
                $user->agencies()->attach($data['agency_id']);
            }

            // 3. Сохраняем ставку (rate_user) — история!
            if (! empty($data['rate_id'])) {
                RateUser::create([
                    'user_id' => $user->id,
                    'rate_id' => $data['rate_id'],
                ]);
            }

            // 4. Назначаем роль
            if (! empty($data['role_id'])) {
                // Если тебе приходит role_id, найди имя роли
                $roleName = Role::find($data['role_id'])?->name;
                if ($roleName) {
                    $user->assignRole($roleName);
                }
            }

            return $user;
        });
    }

    /**
     * Обновить пользователя и сохранить историю ставок (rate_user)
     */
    public function updateWithRate(int $userId, array $data): User
    {
        return DB::transaction(function () use ($userId, $data) {
            /** @var User|null $user */
            $user = User::query()->lockForUpdate()->findOrFail($userId);

            if (array_key_exists('role_id', $data)
                && ! empty($data['role_id'])
                && array_key_exists('expected_role_id', $data)
            ) {
                $currentPrimaryRoleId = $user->roles()->first()?->id;
                $expectedRoleId = $data['expected_role_id'] !== null ? (int) $data['expected_role_id'] : null;

                if ((int) $currentPrimaryRoleId !== (int) $expectedRoleId) {
                    throw ValidationException::withMessages([
                        'form.role_id' => 'Роль пользователя уже изменилась. Обновите страницу и повторите попытку.',
                    ]);
                }
            }

            // 1. Обновляем только переданные поля пользователя
            $updateData = [];

            foreach (['login', 'first_name', 'last_name', 'email', 'phone', 'image_path', 'megaplan_id', 'email_verified_at'] as $field) {
                if (array_key_exists($field, $data)) {
                    $updateData[$field] = $data[$field];
                }
            }

            if (array_key_exists('bitrix24_id', $data)) {
                $updateData['bitrix24_id'] = $this->normalizeBitrix24Id($data['bitrix24_id']);
            }

            foreach (['is_active', 'enable_important_notifications', 'enable_notifications'] as $field) {
                if (array_key_exists($field, $data)) {
                    $updateData[$field] = ! empty($data[$field]);
                }
            }

            if (array_key_exists('email_verified_at', $data)) {
                $updateData['email_verified_at'] = $data['email_verified_at'];
            }

            // Обновлять пароль, только если он был явно передан
            if (! empty($data['password'])) {
                $updateData['password'] = $data['password'];
            }

            if ($updateData !== []) {
                $user->update($updateData);
            }

            // 2. Проверка: изменилась ли ставка?
            if (! empty($data['rate_id'])) {
                /** @var RateUser|null $latestRate */
                $latestRate = $user->rateUser()->latest('created_at')->first();
                if (! $latestRate || $latestRate->rate_id != $data['rate_id']) {
                    // 3. Новая ставка: сохраняем в истории (rate_user)
                    RateUser::create([
                        'user_id' => $user->id,
                        'rate_id' => $data['rate_id'],
                    ]);
                }
            }

            // 4. Роль: меняем только если выбранная (первая) роль реально другая.
            // Остальные назначения оставляем.
            if (array_key_exists('role_id', $data) && ! empty($data['role_id'])) {
                $newRoleId = (int) $data['role_id'];
                $currentRoles = $user->roles()->get();
                $primaryRole = $currentRoles->first();

                if ($primaryRole === null || (int) $primaryRole->id !== $newRoleId) {
                    $roleName = Role::query()->find($newRoleId)?->name;

                    if ($roleName !== null) {
                        $remainingRoleNames = $currentRoles
                            ->when(
                                $primaryRole !== null,
                                fn ($roles) => $roles->where('id', '!=', $primaryRole->id)
                            )
                            ->pluck('name')
                            ->all();

                        $user->syncRoles(array_values(array_unique([
                            $roleName,
                            ...$remainingRoleNames,
                        ])));
                    }
                }
            }

            return $user->fresh(['roles']);
        });
    }

    public function isLinkedToClientsOrProjects(int $userId): bool
    {
        if (Client::query()->where('manager_id', $userId)->exists()) {
            return true;
        }

        return Project::query()->where('specialist_id', $userId)->exists();
    }

    public function deleteById(int $userId): void
    {
        DB::transaction(function () use ($userId): void {
            /** @var User $user */
            $user = User::query()->findOrFail($userId);

            $user->agencies()->detach();
            $user->roles()->detach();
            $user->rateUser()->delete();

            $user->delete();
        });
    }

    private function normalizeBitrix24Id(mixed $value): ?int
    {
        $value = trim((string) $value);

        return $value === '' ? null : (int) $value;
    }
}
