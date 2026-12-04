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

    public function test_manual_refresh_guards_product_edit_permission(): void
    {
        $source = file_get_contents(base_path('app/Livewire/Concerns/WithReportDataRefresh.php'));

        $this->assertIsString($source);
        $this->assertStringContainsString(
            'SystemSettingsSectionPermissions::ensureUserCanEdit(',
            $source,
        );
        $this->assertStringContainsString(
            'PermissionGroup::from($this->reportRefreshProductKey())',
            $source,
        );

        $toolbar = file_get_contents(base_path('resources/views/components/report/table-toolbar.blade.php'));
        $this->assertIsString($toolbar);
        $this->assertStringContainsString("'canRefresh' => true", $toolbar);
        $this->assertStringContainsString('x-permissions.field-guard', $toolbar);

        foreach ([
            'resources/views/pages/channels/channels.blade.php',
            'resources/views/pages/statistics/statistics.blade.php',
        ] as $bladePath) {
            $blade = file_get_contents(base_path($bladePath));
            $this->assertIsString($blade);
            $this->assertStringContainsString(
                ':can-refresh="$this->canEditReportSettings"',
                $blade,
            );
        }
    }

    public function test_refresh_product_key_maps_to_edit_permission_groups(): void
    {
        $this->assertSame(
            ['edit channels', 'full channels'],
            SystemSettingsSectionPermissions::editPermissionNames(
                PermissionGroup::from('channels'),
            ),
        );
        $this->assertSame(
            ['edit statistics', 'full statistics'],
            SystemSettingsSectionPermissions::editPermissionNames(
                PermissionGroup::from('statistics'),
            ),
        );
    }
}
