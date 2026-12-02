<?php

namespace App\Support;

use App\Enums\Role as RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Services\RoleHierarchyService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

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

    public static function actorCanManageAgency(?int $agencyId, ?User $actor = null): bool
    {
        $actor ??= Auth::user();

        if ($actor === null || $agencyId === null || $agencyId <= 0) {
            return false;
        }

        if (self::actorHasAdminRole($actor)) {
            return true;
        }

        return $actor->agencies()
            ->where('agencies.id', $agencyId)
            ->exists();
    }

    /**
     * Сменить роль можно у человека из агентства в шапке, если редактор управляет
     * всеми агентствами этого человека и вправе снимать его текущую роль.
     * Свою роль менять нельзя. Администратор может менять и снимать любую роль.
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

        $target->loadMissing('roles.permissions');

        foreach ($target->roles as $currentRole) {
            if (! self::canAssignRole($currentRole, $actor)) {
                return false;
            }
        }

        $sessionAgencyId = session('current_agency_id');
        $agencyId = is_numeric($sessionAgencyId) ? (int) $sessionAgencyId : null;

        if (! self::actorCanManageAgency($agencyId, $actor)) {
            return false;
        }

        $targetAgencyIds = $target->agencies()
            ->pluck('agencies.id')
            ->map(static fn ($id): int => (int) $id);

        if ($targetAgencyIds->isEmpty() || ! $targetAgencyIds->contains($agencyId)) {
            return false;
        }

        $actorAgencyIds = $actor->agencies()
            ->pluck('agencies.id')
            ->map(static fn ($id): int => (int) $id);

        return $targetAgencyIds->diff($actorAgencyIds)->isEmpty();
    }

    public static function canAssignRole(Role $role, ?User $actor = null, ?Collection $actorPermissionNames = null): bool
    {
        $actor ??= Auth::user();

        if ($actor === null || ! self::canEditAdminFields($actor)) {
            return false;
        }

        if (self::actorHasAdminRole($actor)) {
            return true;
        }

        if ($role->name === RoleEnum::ADMIN->value) {
            return false;
        }

        $actorPermissionNames ??= self::collectUserPermissionNames($actor);
        $rolePermissionNames = self::collectRolePermissionNames($role);

        return $rolePermissionNames->diff($actorPermissionNames)->isEmpty();
    }

    public static function canAssignRoleId(?int $roleId, ?User $actor = null): bool
    {
        if ($roleId === null || $roleId <= 0) {
            return false;
        }

        $role = Role::query()->with('permissions')->find($roleId);

        if ($role === null) {
            return false;
        }

        return self::canAssignRole($role, $actor);
    }

    /**
     * @param  list<array{value: int|string, label: string}>  $options
     * @return list<array{value: int|string, label: string}>
     */
    public static function filterAssignableRoleOptions(array $options, ?User $actor = null): array
    {
        $actor ??= Auth::user();

        if ($actor === null || ! self::canEditAdminFields($actor)) {
            return [];
        }

        if (self::actorHasAdminRole($actor)) {
            return $options;
        }

        $roleIds = array_values(array_unique(array_filter(array_map(
            static fn (array $option): int => (int) ($option['value'] ?? 0),
            $options
        ))));

        if ($roleIds === []) {
            return [];
        }

        $rolesById = Role::query()
            ->with('permissions')
            ->whereIn('id', $roleIds)
            ->get()
            ->keyBy('id');

        $actorPermissionNames = self::collectUserPermissionNames($actor);

        return array_values(array_filter(
            $options,
            static function (array $option) use ($rolesById, $actor, $actorPermissionNames): bool {
                $role = $rolesById->get((int) ($option['value'] ?? 0));

                return $role !== null && self::canAssignRole($role, $actor, $actorPermissionNames);
            }
        ));
    }

    /**
     * @return Collection<int, string>
     */
    private static function collectUserPermissionNames(User $user): Collection
    {
        $user->loadMissing(['permissions', 'roles.permissions']);
        $roleHierarchy = app(RoleHierarchyService::class);
        $names = $user->permissions->pluck('name');

        foreach ($user->roles as $role) {
            $names = $names->merge(self::collectRolePermissionNames($role, $roleHierarchy));
        }

        return $names->unique()->values();
    }

    /**
     * @return Collection<int, string>
     */
    private static function collectRolePermissionNames(Role $role, ?RoleHierarchyService $roleHierarchy = null): Collection
    {
        $roleHierarchy ??= app(RoleHierarchyService::class);
        $role->loadMissing('permissions');
        $names = $role->permissions->pluck('name');

        foreach ($roleHierarchy->getAllChildren($role) as $child) {
            $child->loadMissing('permissions');
            $names = $names->merge($child->permissions->pluck('name'));
        }

        return $names->unique()->values();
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
