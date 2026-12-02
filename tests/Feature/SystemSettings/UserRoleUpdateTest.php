<?php

namespace Tests\Feature\SystemSettings;

use App\Enums\Role as RoleEnum;
use App\Livewire\SystemSettings\Agency\AgencySwitcherComponent;
use App\Models\Agency;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolesTableSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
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

    public function test_editor_cannot_change_role_when_session_agency_is_not_managed_by_editor(): void
    {
        $otherAgency = Agency::factory()->create();
        $foreign = User::factory()->create([
            'is_active' => true,
            'login' => 'role_foreign_session_'.uniqid(),
        ]);
        $foreign->assignRole(RoleEnum::MANAGER->value);
        $foreign->agencies()->attach($otherAgency->id);

        session(['current_agency_id' => $otherAgency->id]);
        $seoRole = Role::findByName(RoleEnum::SEO_SPECIALIST->value);

        Livewire::test('pages::system-settings.users-edit', ['user' => $foreign])
            ->set('form.role_id', $seoRole->id)
            ->call('save')
            ->assertForbidden();

        $foreign->refresh();

        $this->assertTrue($foreign->hasRole(RoleEnum::MANAGER->value));
        $this->assertFalse($foreign->hasRole(RoleEnum::SEO_SPECIALIST->value));
    }

    public function test_editor_cannot_switch_to_unmanaged_agency_in_switcher(): void
    {
        $otherAgency = Agency::factory()->create();

        Livewire::test(AgencySwitcherComponent::class)
            ->set('selectedAgencyId', $otherAgency->id)
            ->assertForbidden();

        $this->assertSame($this->agency->id, session('current_agency_id'));
    }

    public function test_editor_cannot_assign_custom_role_with_permissions_editor_lacks(): void
    {
        $customRole = Role::create([
            'name' => 'custom_roles_admin_'.uniqid(),
            'display_name' => 'Админ прав',
            'guard_name' => 'web',
        ]);
        $customRole->syncPermissions(['edit system settings roles and permissions']);

        $allowedCustomRole = Role::create([
            'name' => 'custom_users_reader_'.uniqid(),
            'display_name' => 'Читатель пользователей',
            'guard_name' => 'web',
        ]);
        $allowedCustomRole->syncPermissions(['read system settings users']);

        $editComponent = Livewire::test('pages::system-settings.users-edit', ['user' => $this->target]);
        $editRoleIds = array_map('intval', array_column($editComponent->get('roles'), 'value'));
        $this->assertNotContains($customRole->id, $editRoleIds);
        $this->assertContains($allowedCustomRole->id, $editRoleIds);

        $editComponent
            ->set('form.role_id', $customRole->id)
            ->call('save')
            ->assertForbidden();

        $this->target->refresh();
        $this->assertTrue($this->target->hasRole(RoleEnum::MANAGER->value));
        $this->assertFalse($this->target->hasRole($customRole->name));

        $createComponent = Livewire::test('pages::system-settings.users-create');
        $createRoleIds = array_map('intval', array_column($createComponent->get('roles'), 'value'));
        $this->assertNotContains($customRole->id, $createRoleIds);
        $this->assertContains($allowedCustomRole->id, $createRoleIds);

        $createComponent
            ->set('form.login', 'new_user_'.uniqid())
            ->set('form.first_name', 'Новый')
            ->set('form.email', 'new_'.uniqid().'@example.com')
            ->set('form.role_id', $customRole->id)
            ->call('save')
            ->assertForbidden();
    }

    public function test_editing_email_keeps_save_actions_in_dom_and_saves_email(): void
    {
        $newEmail = 'updated_'.uniqid().'@example.com';

        $component = Livewire::test('pages::system-settings.users-edit', ['user' => $this->target])
            ->assertSee('x-show="hasPendingChanges"', false)
            ->assertDontSee('<template x-if="hasPendingChanges">', false)
            ->set('form.email', $newEmail);

        $this->assertTrue($component->get('isSaveReady'));

        $component
            ->call('save')
            ->assertHasNoErrors();

        $this->target->refresh();
        $this->assertSame($newEmail, $this->target->email);
    }

    public function test_editor_without_admin_cannot_downgrade_admin_in_same_agency(): void
    {
        $adminUser = User::factory()->create([
            'is_active' => true,
            'login' => 'same_agency_admin_'.uniqid(),
        ]);
        $adminUser->assignRole(RoleEnum::ADMIN->value);
        $adminUser->agencies()->attach($this->agency->id);

        $seoRole = Role::findByName(RoleEnum::SEO_SPECIALIST->value);

        $component = Livewire::test('pages::system-settings.users-edit', ['user' => $adminUser]);
        $this->assertFalse($component->get('canChangeUserRole'));

        $component
            ->set('form.role_id', $seoRole->id)
            ->call('save')
            ->assertForbidden();

        $adminUser->refresh();
        $this->assertTrue($adminUser->hasRole(RoleEnum::ADMIN->value));
        $this->assertFalse($adminUser->hasRole(RoleEnum::SEO_SPECIALIST->value));
    }

    public function test_editor_without_admin_cannot_downgrade_custom_role_with_higher_permissions(): void
    {
        $customRole = Role::create([
            'name' => 'custom_higher_'.uniqid(),
            'display_name' => 'Сверхроль',
            'guard_name' => 'web',
        ]);
        $customRole->syncPermissions(['edit system settings roles and permissions']);

        $privilegedTarget = User::factory()->create([
            'is_active' => true,
            'login' => 'privileged_target_'.uniqid(),
        ]);
        $privilegedTarget->assignRole($customRole);
        $privilegedTarget->agencies()->attach($this->agency->id);

        $seoRole = Role::findByName(RoleEnum::SEO_SPECIALIST->value);

        $component = Livewire::test('pages::system-settings.users-edit', ['user' => $privilegedTarget]);
        $this->assertFalse($component->get('canChangeUserRole'));

        $component
            ->set('form.role_id', $seoRole->id)
            ->call('save')
            ->assertForbidden();

        $privilegedTarget->refresh();
        $this->assertTrue($privilegedTarget->hasRole($customRole->name));
        $this->assertFalse($privilegedTarget->hasRole(RoleEnum::SEO_SPECIALIST->value));
    }

    public function test_editor_cannot_change_role_of_user_belonging_to_additional_unmanaged_agency(): void
    {
        $otherAgency = Agency::factory()->create();
        $this->target->agencies()->attach($otherAgency->id);

        $seoRole = Role::findByName(RoleEnum::SEO_SPECIALIST->value);

        $component = Livewire::test('pages::system-settings.users-edit', ['user' => $this->target]);
        $this->assertFalse($component->get('canChangeUserRole'));

        $component
            ->set('form.role_id', $seoRole->id)
            ->call('save')
            ->assertForbidden();

        $this->target->refresh();
        $this->assertTrue($this->target->hasRole(RoleEnum::MANAGER->value));

        $this->editor->agencies()->attach($otherAgency->id);

        Livewire::test('pages::system-settings.users-edit', ['user' => $this->target])
            ->set('form.role_id', $seoRole->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->target->refresh();
        $this->assertTrue($this->target->hasRole(RoleEnum::SEO_SPECIALIST->value));
    }

    public function test_saving_name_from_stale_form_keeps_role_changed_in_another_card(): void
    {
        $seoRole = Role::findByName(RoleEnum::SEO_SPECIALIST->value);

        $firstCard = Livewire::test('pages::system-settings.users-edit', ['user' => $this->target]);
        $secondCard = Livewire::test('pages::system-settings.users-edit', ['user' => $this->target]);

        $firstCard
            ->set('form.role_id', $seoRole->id)
            ->call('save')
            ->assertHasNoErrors();

        $secondCard
            ->set('form.first_name', 'ОбновлённоеИмя')
            ->call('save')
            ->assertHasNoErrors();

        $this->target->refresh();
        $this->assertSame('ОбновлённоеИмя', $this->target->first_name);
        $this->assertTrue($this->target->hasRole(RoleEnum::SEO_SPECIALIST->value));
        $this->assertFalse($this->target->hasRole(RoleEnum::MANAGER->value));
    }

    public function test_explicit_role_change_from_stale_form_fails_with_conflict_error(): void
    {
        $seoRole = Role::findByName(RoleEnum::SEO_SPECIALIST->value);
        $krRole = Role::findByName(RoleEnum::CA_SPECIALIST->value);

        $firstCard = Livewire::test('pages::system-settings.users-edit', ['user' => $this->target]);
        $secondCard = Livewire::test('pages::system-settings.users-edit', ['user' => $this->target]);

        $firstCard
            ->set('form.role_id', $seoRole->id)
            ->call('save')
            ->assertHasNoErrors();

        $secondCard
            ->set('form.role_id', $krRole->id)
            ->call('save')
            ->assertHasErrors(['form.role_id']);

        $this->target->refresh();
        $this->assertTrue($this->target->hasRole(RoleEnum::SEO_SPECIALIST->value));
        $this->assertFalse($this->target->hasRole(RoleEnum::CA_SPECIALIST->value));
    }

    public function test_rejected_role_conflict_does_not_delete_existing_user_photo(): void
    {
        Storage::fake('public');

        $photoPath = UploadedFile::fake()->image('avatar.jpg')->store('user_photos', 'public');
        $this->target->update(['image_path' => $photoPath]);

        $seoRole = Role::findByName(RoleEnum::SEO_SPECIALIST->value);
        $krRole = Role::findByName(RoleEnum::CA_SPECIALIST->value);

        $firstCard = Livewire::test('pages::system-settings.users-edit', ['user' => $this->target]);
        $secondCard = Livewire::test('pages::system-settings.users-edit', ['user' => $this->target]);

        $firstCard
            ->set('form.role_id', $seoRole->id)
            ->call('save')
            ->assertHasNoErrors();

        $secondCard
            ->set('form.role_id', $krRole->id)
            ->set('form.delete_photo', true)
            ->call('save')
            ->assertHasErrors(['form.role_id']);

        $this->target->refresh();
        $this->assertSame($photoPath, $this->target->image_path);
        Storage::disk('public')->assertExists($photoPath);
    }
}
