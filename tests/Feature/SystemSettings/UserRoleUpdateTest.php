<?php

namespace Tests\Feature\SystemSettings;

use App\Enums\Role as RoleEnum;
use App\Models\Agency;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolesTableSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserRoleUpdateTest extends TestCase
{
    use DatabaseTransactions;

    private User $editor;

    private User $target;

    private Agency $agency;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesTableSeeder::class);
        $this->seed(PermissionSeeder::class);

        $editorRole = Role::findByName(RoleEnum::MANAGER->value);
        $editorRole->syncPermissions([
            'read system settings users',
            'edit system settings users',
            'full system settings users',
        ]);

        $this->editor = User::factory()->create([
            'is_active' => true,
            'login' => 'role_editor_'.uniqid(),
        ]);
        $this->editor->assignRole($editorRole);

        $this->agency = Agency::factory()->create();
        $this->editor->agencies()->attach($this->agency->id);
        session(['current_agency_id' => $this->agency->id]);

        $this->target = User::factory()->create([
            'is_active' => true,
            'login' => 'role_target_'.uniqid(),
        ]);
        $this->target->assignRole(RoleEnum::MANAGER->value);
        $this->target->agencies()->attach($this->agency->id);

        $this->actingAs($this->editor);
    }

    public function test_editor_can_change_allowed_role_inside_agency(): void
    {
        $seoRole = Role::findByName(RoleEnum::SEO_SPECIALIST->value);

        Livewire::test('pages::system-settings.users-edit', ['user' => $this->target])
            ->set('form.role_id', $seoRole->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->target->refresh();

        $this->assertTrue($this->target->hasRole(RoleEnum::SEO_SPECIALIST->value));
        $this->assertFalse($this->target->hasRole(RoleEnum::MANAGER->value));
    }

    public function test_editor_without_admin_cannot_assign_admin_role(): void
    {
        $adminRole = Role::findByName(RoleEnum::ADMIN->value);

        Livewire::test('pages::system-settings.users-edit', ['user' => $this->target])
            ->set('form.role_id', $adminRole->id)
            ->call('save')
            ->assertForbidden();

        $this->target->refresh();

        $this->assertTrue($this->target->hasRole(RoleEnum::MANAGER->value));
        $this->assertFalse($this->target->hasRole(RoleEnum::ADMIN->value));
    }

    public function test_editor_cannot_change_own_role(): void
    {
        $seoRole = Role::findByName(RoleEnum::SEO_SPECIALIST->value);

        Livewire::test('pages::system-settings.users-edit', ['user' => $this->editor])
            ->set('form.role_id', $seoRole->id)
            ->call('save')
            ->assertForbidden();

        $this->editor->refresh();

        $this->assertTrue($this->editor->hasRole(RoleEnum::MANAGER->value));
        $this->assertFalse($this->editor->hasRole(RoleEnum::SEO_SPECIALIST->value));
    }

    public function test_editor_cannot_change_role_of_user_from_other_agency(): void
    {
        $otherAgency = Agency::factory()->create();
        $foreign = User::factory()->create([
            'is_active' => true,
            'login' => 'role_foreign_'.uniqid(),
        ]);
        $foreign->assignRole(RoleEnum::MANAGER->value);
        $foreign->agencies()->attach($otherAgency->id);

        $seoRole = Role::findByName(RoleEnum::SEO_SPECIALIST->value);

        Livewire::test('pages::system-settings.users-edit', ['user' => $foreign])
            ->set('form.role_id', $seoRole->id)
            ->call('save')
            ->assertForbidden();

        $foreign->refresh();

        $this->assertTrue($foreign->hasRole(RoleEnum::MANAGER->value));
        $this->assertFalse($foreign->hasRole(RoleEnum::SEO_SPECIALIST->value));
    }

    public function test_saving_name_keeps_secondary_roles(): void
    {
        $this->target->assignRole(RoleEnum::SEO_SPECIALIST->value);
        $this->target->refresh();

        $this->assertTrue($this->target->hasRole(RoleEnum::MANAGER->value));
        $this->assertTrue($this->target->hasRole(RoleEnum::SEO_SPECIALIST->value));

        Livewire::test('pages::system-settings.users-edit', ['user' => $this->target])
            ->set('form.first_name', 'НовоеИмя')
            ->call('save')
            ->assertHasNoErrors();

        $this->target->refresh();

        $this->assertSame('НовоеИмя', $this->target->first_name);
        $this->assertTrue($this->target->hasRole(RoleEnum::MANAGER->value));
        $this->assertTrue($this->target->hasRole(RoleEnum::SEO_SPECIALIST->value));
    }

    public function test_admin_can_change_role_of_user_from_other_agency(): void
    {
        $adminRole = Role::findByName(RoleEnum::ADMIN->value);
        $adminRole->syncPermissions([
            'read system settings users',
            'edit system settings users',
            'full system settings users',
        ]);
        $this->editor->syncRoles([RoleEnum::ADMIN->value]);

        $otherAgency = Agency::factory()->create();
        $foreign = User::factory()->create([
            'is_active' => true,
            'login' => 'role_foreign_admin_'.uniqid(),
        ]);
        $foreign->assignRole(RoleEnum::MANAGER->value);
        $foreign->agencies()->attach($otherAgency->id);

        $seoRole = Role::findByName(RoleEnum::SEO_SPECIALIST->value);

        Livewire::test('pages::system-settings.users-edit', ['user' => $foreign])
            ->set('form.role_id', $seoRole->id)
            ->call('save')
            ->assertHasNoErrors();

        $foreign->refresh();

        $this->assertTrue($foreign->hasRole(RoleEnum::SEO_SPECIALIST->value));
        $this->assertFalse($foreign->hasRole(RoleEnum::MANAGER->value));
    }
}
