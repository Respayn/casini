<?php

namespace Tests\Unit\Support;

use App\Enums\Role as RoleEnum;
use App\Models\Agency;
use App\Models\Role;
use App\Models\User;
use App\Support\UserProfileAccess;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolesTableSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class UserProfileAccessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesTableSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    public function test_merge_save_payload_strips_admin_fields_without_edit(): void
    {
        $role = Role::findByName(RoleEnum::MANAGER->value);
        $role->syncPermissions(['read channels']);

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        $payload = UserProfileAccess::mergeSavePayload($user, [
            'first_name' => 'Пётр',
            'email' => 'petr@example.com',
            'login' => 'hacked',
            'account_status' => 'inactive',
            'role_id' => 1,
            'rate_id' => 2,
            'megaplan_id' => '999',
            'enable_notifications' => true,
        ], $user);

        $this->assertSame([
            'first_name' => 'Пётр',
            'email' => 'petr@example.com',
            'enable_notifications' => true,
        ], $payload);
    }

    public function test_merge_save_payload_keeps_admin_fields_with_edit(): void
    {
        $role = Role::findByName(RoleEnum::MANAGER->value);
        $role->syncPermissions([
            'edit system settings users',
        ]);

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        $payload = [
            'first_name' => 'Пётр',
            'login' => 'new_login',
            'account_status' => 'inactive',
            'megaplan_id' => '999',
        ];

        $this->assertSame(
            $payload,
            UserProfileAccess::mergeSavePayload($user, $payload, $user)
        );
    }

    public function test_merge_save_payload_strips_own_role_id_even_with_edit(): void
    {
        $role = Role::findByName(RoleEnum::MANAGER->value);
        $role->syncPermissions([
            'edit system settings users',
        ]);

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        $payload = UserProfileAccess::mergeSavePayload($user, [
            'first_name' => 'Пётр',
            'role_id' => Role::findByName(RoleEnum::ADMIN->value)->id,
        ], $user);

        $this->assertSame([
            'first_name' => 'Пётр',
        ], $payload);
    }

    public function test_actor_can_manage_agency_checks_membership_and_admin_role(): void
    {
        $ownAgency = Agency::factory()->create();
        $foreignAgency = Agency::factory()->create();

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(RoleEnum::MANAGER->value);
        $manager->agencies()->attach($ownAgency->id);

        $this->assertTrue(UserProfileAccess::actorCanManageAgency($ownAgency->id, $manager));
        $this->assertFalse(UserProfileAccess::actorCanManageAgency($foreignAgency->id, $manager));
        $this->assertFalse(UserProfileAccess::actorCanManageAgency(null, $manager));
        $this->assertFalse(UserProfileAccess::actorCanManageAgency(0, $manager));

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(RoleEnum::ADMIN->value);

        $this->assertTrue(UserProfileAccess::actorCanManageAgency($foreignAgency->id, $admin));
    }

    public function test_custom_role_assignability_and_options_match_actor_permissions(): void
    {
        $editorRole = Role::findByName(RoleEnum::MANAGER->value);
        $editorRole->syncPermissions([
            'read system settings users',
            'edit system settings users',
            'read channels',
        ]);

        $editor = User::factory()->create(['is_active' => true]);
        $editor->assignRole($editorRole);

        $allowedCustom = Role::create([
            'name' => 'unit_allowed_custom_'.uniqid(),
            'display_name' => 'Разрешённая',
            'guard_name' => 'web',
        ]);
        $allowedCustom->syncPermissions(['read channels']);

        $forbiddenCustom = Role::create([
            'name' => 'unit_forbidden_custom_'.uniqid(),
            'display_name' => 'Сверхправная',
            'guard_name' => 'web',
        ]);
        $forbiddenCustom->syncPermissions(['edit system settings roles and permissions']);

        $adminRole = Role::findByName(RoleEnum::ADMIN->value);

        $this->assertTrue(UserProfileAccess::canAssignRoleId($allowedCustom->id, $editor));
        $this->assertFalse(UserProfileAccess::canAssignRoleId($forbiddenCustom->id, $editor));
        $this->assertFalse(UserProfileAccess::canAssignRoleId($adminRole->id, $editor));

        $filtered = UserProfileAccess::filterAssignableRoleOptions([
            ['value' => $allowedCustom->id, 'label' => 'Разрешённая'],
            ['value' => $forbiddenCustom->id, 'label' => 'Сверхправная'],
            ['value' => $adminRole->id, 'label' => 'Администратор'],
        ], $editor);

        $this->assertSame([
            ['value' => $allowedCustom->id, 'label' => 'Разрешённая'],
        ], $filtered);
    }
}
