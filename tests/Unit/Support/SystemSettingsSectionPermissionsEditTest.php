<?php

namespace Tests\Unit\Support;

use App\Enums\PermissionGroup;
use App\Models\User;
use App\Support\SystemSettingsSectionPermissions;
use Mockery;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Tests\TestCase;

class SystemSettingsSectionPermissionsEditTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_read_only_user_cannot_edit_channels(): void
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('hasAnyPermission')
            ->once()
            ->with(['edit channels', 'full channels'])
            ->andReturn(false);

        $this->assertFalse(SystemSettingsSectionPermissions::userCanEdit(
            PermissionGroup::CHANNELS,
            $user,
        ));
    }

    public function test_edit_channels_user_can_edit(): void
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('hasAnyPermission')
            ->once()
            ->with(['edit channels', 'full channels'])
            ->andReturn(true);

        $this->assertTrue(SystemSettingsSectionPermissions::userCanEdit(
            PermissionGroup::CHANNELS,
            $user,
        ));
    }

    public function test_ensure_user_can_edit_throws_without_permission(): void
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('hasAnyPermission')
            ->once()
            ->with(['edit channels', 'full channels'])
            ->andReturn(false);

        $this->expectException(UnauthorizedException::class);

        SystemSettingsSectionPermissions::ensureUserCanEdit(
            PermissionGroup::CHANNELS,
            $user,
        );
    }
}
