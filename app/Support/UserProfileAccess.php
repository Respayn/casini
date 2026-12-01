<?php

namespace App\Support;

use App\Enums\Role as RoleEnum;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role;

class UserProfileAccess
{
    public static function isOwnProfile(User $target, ?User $actor = null): bool
    {
        $actor ??= Auth::user();

        if ($actor === null) {
            return false;
        }

        return (int) $actor->id === (int) $target->id;
    }

    public static function canViewUser(User $target, ?User $actor = null): bool
    {
        $actor ??= Auth::user();

        if ($actor === null) {
            return false;
        }

        if (self::isOwnProfile($target, $actor)) {
            return true;
        }

        return SystemSettingsSectionPermissions::userCanRead(
            SystemSettingsSectionPermissions::users(),
            $actor
        );
    }

    public static function canSaveUser(User $target, ?User $actor = null): bool
    {
        $actor ??= Auth::user();

        if ($actor === null) {
            return false;
        }

        if (self::isOwnProfile($target, $actor)) {
            return true;
        }

        return self::canEditAdminFields($actor);
    }

    public static function canEditAdminFields(?User $actor = null): bool
    {
        return SystemSettingsSectionPermissions::userCanEdit(
            SystemSettingsSectionPermissions::users(),
            $actor
        );
    }

    public static function actorHasAdminRole(?User $actor = null): bool
    {
        $actor ??= Auth::user();

        return $actor !== null && $actor->hasRole(RoleEnum::ADMIN->value);
    }

    /**
     * Сменить роль можно у человека из агентства в шапке.
     * Свою роль менять нельзя. Администратор может менять роль и в другом агентстве.
     */
    public static function canChangeTargetRole(User $target, ?User $actor = null): bool
    {
        $actor ??= Auth::user();

        if ($actor === null || ! self::canEditAdminFields($actor)) {
            return false;
        }

        if (self::isOwnProfile($target, $actor)) {
            return false;
        }

        if (self::actorHasAdminRole($actor)) {
            return true;
        }

        $agencyId = session('current_agency_id');

        if ($agencyId === null) {
            return false;
        }

        return $target->agencies()
            ->where('agencies.id', (int) $agencyId)
            ->exists();
    }

    public static function canAssignRoleId(?int $roleId, ?User $actor = null): bool
    {
        if ($roleId === null || $roleId <= 0) {
            return false;
        }

        $actor ??= Auth::user();

        if ($actor === null || ! self::canEditAdminFields($actor)) {
            return false;
        }

        $role = Role::query()->find($roleId);

        if ($role === null) {
            return false;
        }

        if ($role->name === RoleEnum::ADMIN->value) {
            return self::actorHasAdminRole($actor);
        }

        return true;
    }

    /**
     * @param  list<array{value: int|string, label: string}>  $options
     * @return list<array{value: int|string, label: string}>
     */
    public static function filterAssignableRoleOptions(array $options, ?User $actor = null): array
    {
        $actor ??= Auth::user();
        $canAssignAdmin = self::actorHasAdminRole($actor);

        if ($canAssignAdmin) {
            return $options;
        }

        $adminRoleId = Role::query()
            ->where('name', RoleEnum::ADMIN->value)
            ->value('id');

        if ($adminRoleId === null) {
            return $options;
        }

        return array_values(array_filter(
            $options,
            static fn (array $option): bool => (int) ($option['value'] ?? 0) !== (int) $adminRoleId
        ));
    }

    /**
     * @return list<string>
     */
    public static function selfProfileFieldKeys(): array
    {
        return [
            'first_name',
            'last_name',
            'email',
            'phone',
            'image_path',
            'enable_important_notifications',
            'enable_notifications',
            'password',
        ];
    }

    /**
     * @return list<string>
     */
    public static function adminFieldKeys(): array
    {
        return [
            'login',
            'account_status',
            'role_id',
            'rate_id',
            'megaplan_id',
            'bitrix24_id',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function mergeSavePayload(User $target, array $data, ?User $actor = null): array
    {
        $actor ??= Auth::user();

        if (self::canEditAdminFields($actor)) {
            if (! self::canChangeTargetRole($target, $actor)) {
                unset($data['role_id']);
            } elseif (array_key_exists('role_id', $data)
                && ! self::canAssignRoleId(
                    isset($data['role_id']) ? (int) $data['role_id'] : null,
                    $actor
                )
            ) {
                unset($data['role_id']);
            }

            return $data;
        }

        foreach (self::adminFieldKeys() as $key) {
            unset($data[$key]);
        }

        if (self::isOwnProfile($target, $actor)) {
            $allowed = array_flip(self::selfProfileFieldKeys());

            return array_intersect_key($data, $allowed);
        }

        return $data;
    }
}
