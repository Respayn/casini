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

    private User $admin;

    private User $target;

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

        $this->admin = User::factory()->create([
            'is_active' => true,
            'login' => 'role_admin_'.uniqid(),
        ]);
        $this->admin->assignRole($editorRole);

        $agency = Agency::factory()->create();
        $this->admin->agencies()->attach($agency->id);
        session(['current_agency_id' => $agency->id]);

        $this->target = User::factory()->create([
            'is_active' => true,
            'login' => 'role_target_'.uniqid(),
        ]);
        $this->target->assignRole(RoleEnum::MANAGER->value);

        $this->actingAs($this->admin);
    }

    public function test_admin_can_change_user_role_on_edit(): void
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
}
