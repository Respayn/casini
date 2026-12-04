<?php

namespace Tests\Feature\Livewire;

use App\Enums\PermissionGroup;
use App\Support\SystemSettingsSectionPermissions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReportSettingsPermissionsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: PermissionGroup}>
     */
    public static function productApplySources(): array
    {
        return [
            'channels' => [
                'resources/views/pages/channels/channels.php',
                PermissionGroup::CHANNELS,
            ],
            'statistics' => [
                'resources/views/pages/statistics/statistics.php',
                PermissionGroup::STATISTICS,
            ],
            'planning' => [
                'resources/views/pages/planning/planning.php',
                PermissionGroup::PLANNING,
            ],
            'reports' => [
                'resources/views/pages/reports/reports.php',
                PermissionGroup::REPORTS,
            ],
        ];
    }

    #[DataProvider('productApplySources')]
    public function test_apply_methods_guard_product_edit_permission(
        string $relativePath,
        PermissionGroup $group,
    ): void {
        $source = file_get_contents(base_path($relativePath));

        $this->assertIsString($source);
        $this->assertStringContainsString(
            'SystemSettingsSectionPermissions::ensureUserCanEdit(PermissionGroup::'.$group->name,
            $source,
        );
        $this->assertSame(
            ['edit '.$group->value, 'full '.$group->value],
            SystemSettingsSectionPermissions::editPermissionNames($group),
        );
    }
}
