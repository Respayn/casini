<?php

namespace Tests\Feature\Livewire;

use App\Models\CallibriDailyLeadCount;
use App\Models\Client;
use App\Models\Project;
use App\Models\User;
use App\Models\YandexDirectDailySpending;
use App\Services\Reports\ReportMonthAvailability;
use App\Support\SidebarProjectAccess;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolesTableSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Src\Domain\ValueObjects\Kpi;
use Src\Domain\ValueObjects\ProjectType;
use Tests\TestCase;

class ReportsCreatePageTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesTableSeeder::class);
        $this->seed(PermissionSeeder::class);

        session()->forget(SidebarProjectAccess::SESSION_KEY);
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_period_defaults_to_current_month(): void
    {
        $this->actingAsEditor();

        $component = Livewire::test('pages::reports-create');

        $this->assertSame('2026-10-01', $component->get('from')->toDateString());
        $this->assertSame('2026-10-01', $component->get('to')->toDateString());
        $this->assertSame('docx', $component->get('format'));
        $this->assertFalse($component->get('hasPendingChanges'));
        $this->assertFalse($component->get('isMultiMonthPeriod'));
        $component
            ->assertSee('Выберите клиенто-проект')
            ->assertDontSee('Выберите период отчетности')
            ->assertDontSee('Выберите формат отчетности')
            ->assertDontSee('Выберите шаблон отчета')
            ->assertDontSee('Группировка колонок в таблицах')
            ->assertDontSee('Сортировка дат в таблицах')
            ->assertDontSee('Месяц отчетности');
    }

    public function test_selecting_project_shows_fields_and_sets_last_available_month(): void
    {
        $user = $this->actingAsEditor();
        $project = $this->createLeadsProject('С итогом', $user->id);
        $this->seedClosedMonth($project->id, '2026-07');
        $this->seedClosedMonth($project->id, '2026-09');

        $component = Livewire::test('pages::reports-create')
            ->set('projectId', $project->id);

        $this->assertSame('2026-09-01', $component->get('from')->toDateString());
        $this->assertSame('2026-09-01', $component->get('to')->toDateString());
        $this->assertSame(['2026-07', '2026-09'], $component->get('availablePeriodMonths'));
        $component
            ->assertSee('Выберите период отчетности')
            ->assertSee('Выберите формат отчетности')
            ->assertSee('Выберите шаблон отчета');
    }

    public function test_empty_summary_shows_hint_under_period(): void
    {
        $user = $this->actingAsEditor();
        $project = $this->createLeadsProject('Без итога', $user->id);

        $component = Livewire::test('pages::reports-create')
            ->set('projectId', $project->id);

        $this->assertSame([], $component->get('availablePeriodMonths'));
        $component
            ->assertSee('Выберите период отчетности')
            ->assertSee(ReportMonthAvailability::UNAVAILABLE_TOOLTIP);
        $this->assertFalse($component->get('canSubmit'));
    }

    public function test_multi_month_period_shows_grouping_and_locked_reporting_month(): void
    {
        $user = $this->actingAsEditor();
        $project = $this->createLeadsProject('Несколько месяцев', $user->id);
        $this->seedClosedMonth($project->id, '2026-03');
        $this->seedClosedMonth($project->id, '2026-10');

        $component = Livewire::test('pages::reports-create')
            ->set('projectId', $project->id)
            ->set('from', Carbon::parse('2026-03-01'))
            ->set('to', Carbon::parse('2026-10-01'));

        $this->assertTrue($component->get('isMultiMonthPeriod'));
        $this->assertSame('2026-04', $component->get('firstUnavailablePeriodMonth'));
        $this->assertFalse($component->get('canSubmit'));
        $this->assertSame('months', $component->get('columnGrouping'));
        $this->assertSame('newest_first', $component->get('dateSort'));
        $this->assertSame('2026-10', $component->get('reportingMonth'));
        $component
            ->assertSee('Группировка колонок в таблицах')
            ->assertSee('Сортировка дат в таблицах')
            ->assertSee('Месяц отчетности');
        $this->assertContains('по месяцам', array_column($component->get('columnGroupingOptions'), 'label'));
        $this->assertContains('от нового к старому', array_column($component->get('dateSortOptions'), 'label'));
        $this->assertSame('Октябрь 2026', $component->get('reportingMonthOptions')[0]['label']);
    }

    public function test_future_month_is_clamped_to_current_month(): void
    {
        $this->actingAsEditor();

        $component = Livewire::test('pages::reports-create')
            ->set('to', Carbon::parse('2026-12-01'));

        // Будущий месяц обрезается до текущего - снимок не меняется.
        $this->assertSame('2026-10-01', $component->get('to')->toDateString());
        $this->assertFalse($component->get('hasPendingChanges'));
    }

    public function test_sidebar_project_preselects_and_limits_options(): void
    {
        $user = $this->actingAsEditor();

        $own = $this->createProject('Own project', $user->id);
        $other = $this->createProject('Other project');

        session([SidebarProjectAccess::SESSION_KEY => $own->id]);

        $component = Livewire::test('pages::reports-create');

        $this->assertSame($own->id, $component->get('projectId'));
        $optionIds = array_column($component->get('projectOptions'), 'value');
        $this->assertSame([$own->id], $optionIds);
        $this->assertNotContains($other->id, $optionIds);
        $this->assertFalse($component->get('hasPendingChanges'));
    }

    public function test_self_user_sees_only_accessible_projects(): void
    {
        $viewer = User::factory()->create(['is_active' => true]);
        $role = Role::findByName('seo');
        $role->syncPermissions([
            'edit reports',
            'read clients and projects self',
        ]);
        $viewer->assignRole($role);
        $this->actingAs($viewer);

        $own = $this->createProject('Accessible', $viewer->id);
        $foreign = $this->createProject('Hidden');

        $component = Livewire::test('pages::reports-create');
        $optionIds = array_column($component->get('projectOptions'), 'value');

        $this->assertContains($own->id, $optionIds);
        $this->assertNotContains($foreign->id, $optionIds);
    }

    public function test_edit_form_loads_existing_report(): void
    {
        $user = $this->actingAsEditor();
        $project = $this->createProject('Отчет для правки', $user->id);
        $templateId = DB::table('templates')->insertGetId([
            'name' => 'Шаблон правки',
            'path' => 'templates/edit-report.docx',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $reportId = DB::table('reports')->insertGetId([
            'template_id' => $templateId,
            'template_name' => 'Шаблон правки',
            'client_id' => $project->client_id,
            'project_id' => $project->id,
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'specialist_id' => $project->specialist_id,
            'manager_id' => $user->id,
            'format' => 'docx',
            'created_by' => $user->id,
            'path' => 'reports/edit-report.docx',
            'created_at' => '2026-10-15 12:00:00',
            'updated_at' => '2026-10-15 12:00:00',
        ]);

        $component = Livewire::test('pages::reports-create', ['reportId' => $reportId]);

        $this->assertSame($reportId, $component->get('editingReportId'));
        $this->assertSame($project->id, $component->get('projectId'));
        $this->assertSame($templateId, $component->get('templateId'));
        $this->assertSame('2026-09-01', $component->get('from')->toDateString());
        $this->assertSame('2026-09-01', $component->get('to')->toDateString());
        $this->assertTrue($component->get('isEditing'));
        $this->assertSame('2026-09', $component->get('firstUnavailablePeriodMonth'));
        $component->call('create')->assertHasErrors(['from']);
        $this->assertFalse($component->get('hasPendingChanges'));
        $this->assertSame('months', $component->get('columnGrouping'));
        $this->assertSame('newest_first', $component->get('dateSort'));
        $component
            ->assertSee('Редактирование отчета')
            ->assertSee('Сформировать и скачать');
    }

    public function test_edit_form_restores_grouping_and_sort(): void
    {
        $user = $this->actingAsEditor();
        $project = $this->createProject('Отчет с группировкой', $user->id);
        $templateId = DB::table('templates')->insertGetId([
            'name' => 'Шаблон группировки',
            'path' => 'templates/group-report.docx',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $reportId = DB::table('reports')->insertGetId([
            'template_id' => $templateId,
            'template_name' => 'Шаблон группировки',
            'client_id' => $project->client_id,
            'project_id' => $project->id,
            'period_start' => '2026-03-01',
            'period_end' => '2026-10-31',
            'specialist_id' => $project->specialist_id,
            'manager_id' => $user->id,
            'format' => 'docx',
            'column_grouping' => 'quarters',
            'date_sort' => 'oldest_first',
            'created_by' => $user->id,
            'path' => 'reports/group-report.docx',
            'created_at' => '2026-10-15 12:00:00',
            'updated_at' => '2026-10-15 12:00:00',
        ]);

        $component = Livewire::test('pages::reports-create', ['reportId' => $reportId]);

        $this->assertTrue($component->get('isMultiMonthPeriod'));
        $this->assertSame('quarters', $component->get('columnGrouping'));
        $this->assertSame('oldest_first', $component->get('dateSort'));
        $this->assertSame('2026-10', $component->get('reportingMonth'));
        $component->assertSee('Группировка колонок в таблицах');
        $this->assertContains('по кварталам', array_column($component->get('columnGroupingOptions'), 'label'));
    }

    public function test_edit_form_asks_to_pick_another_template_if_original_deleted(): void
    {
        $user = $this->actingAsEditor();
        $project = $this->createProject('Отчет без шаблона', $user->id);
        $templateId = DB::table('templates')->insertGetId([
            'name' => 'Удаляемый шаблон',
            'path' => 'templates/deleted-report.docx',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherTemplateId = DB::table('templates')->insertGetId([
            'name' => 'Другой шаблон',
            'path' => 'templates/other-report.docx',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $reportId = DB::table('reports')->insertGetId([
            'template_id' => $templateId,
            'template_name' => 'Удаляемый шаблон',
            'client_id' => $project->client_id,
            'project_id' => $project->id,
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'specialist_id' => $project->specialist_id,
            'manager_id' => $user->id,
            'format' => 'docx',
            'created_by' => $user->id,
            'path' => 'reports/deleted-template.docx',
            'created_at' => '2026-10-15 12:00:00',
            'updated_at' => '2026-10-15 12:00:00',
        ]);

        DB::table('templates')->where('id', $templateId)->delete();

        $component = Livewire::test('pages::reports-create', ['reportId' => $reportId]);

        $this->assertNull($component->get('templateId'));
        $this->assertFalse($component->get('canSubmit'));
        $component->assertSee('Шаблон этого отчета удалён. Чтобы пересобрать, выберите другой шаблон.');
        $this->assertContains(
            $otherTemplateId,
            array_column($component->get('formData')->templates, 'value')
        );
        $this->assertContains(
            'Другой шаблон',
            array_column($component->get('formData')->templates, 'label')
        );
    }

    public function test_submit_stays_disabled_until_project_and_template_chosen(): void
    {
        $this->actingAsEditor();

        $component = Livewire::test('pages::reports-create');

        $this->assertFalse($component->get('canSubmit'));
        $component
            ->assertDontSee('Выберите период отчетности')
            ->assertDontSee('Сформировать и скачать');
        $component->assertDontSeeHtml('label="Сформировать"');
    }

    public function test_discard_restores_snapshot_and_hides_actions(): void
    {
        $user = $this->actingAsEditor();
        $project = $this->createLeadsProject('Отмена', $user->id);
        $this->seedClosedMonth($project->id, '2026-09');
        $this->seedClosedMonth($project->id, '2026-10');

        $component = Livewire::test('pages::reports-create')
            ->set('projectId', $project->id)
            ->set('from', Carbon::parse('2026-09-01'))
            ->call('discardChanges');

        $this->assertNull($component->get('projectId'));
        $this->assertSame('2026-10-01', $component->get('from')->toDateString());
        $this->assertFalse($component->get('hasPendingChanges'));
        $component
            ->assertDontSee('Сформировать и скачать')
            ->assertDontSee('Выберите период отчетности');
    }

    private function actingAsEditor(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::findByName('manager');
        $role->syncPermissions([
            'edit reports',
            'read clients and projects all',
        ]);
        $user->assignRole($role);
        $this->actingAs($user);

        return $user;
    }

    private function createProject(string $name, ?int $specialistId = null): Project
    {
        return $this->makeProject($name, $specialistId, ProjectType::SEO_PROMOTION, Kpi::TRAFFIC);
    }

    private function createLeadsProject(string $name, ?int $specialistId = null): Project
    {
        return $this->makeProject($name, $specialistId, ProjectType::CONTEXT_AD, Kpi::LEADS);
    }

    private function makeProject(
        string $name,
        ?int $specialistId,
        ProjectType $projectType,
        Kpi $kpi,
    ): Project {
        $client = Client::factory()->create([
            'manager_id' => User::factory()->create(['is_active' => true])->id,
        ]);

        return Project::factory()->create([
            'name' => $name,
            'client_id' => $client->id,
            'specialist_id' => $specialistId ?? User::factory()->create(['is_active' => true])->id,
            'is_active' => true,
            'project_type' => $projectType,
            'kpi' => $kpi,
        ]);
    }

    private function seedClosedMonth(int $projectId, string $yearMonth): void
    {
        $lastDay = Carbon::createFromFormat('Y-m', $yearMonth)->endOfMonth()->toDateString();

        YandexDirectDailySpending::query()->create([
            'project_id' => $projectId,
            'date' => $lastDay,
            'cost_with_vat' => 100,
            'cost_without_vat' => 80,
        ]);
        CallibriDailyLeadCount::query()->create([
            'project_id' => $projectId,
            'date' => $lastDay,
            'leads_count' => 4,
        ]);
    }
}
