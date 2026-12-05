<?php

namespace Tests\Feature\Livewire;

use App\Models\Client;
use App\Models\Project;
use App\Models\User;
use App\Support\SidebarProjectAccess;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolesTableSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Src\Domain\ValueObjects\Kpi;
use Src\Domain\ValueObjects\ProjectType;
use Tests\TestCase;

class ReportsListPageTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesTableSeeder::class);
        $this->seed(PermissionSeeder::class);

        session()->forget(SidebarProjectAccess::SESSION_KEY);
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00'));

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findByName('admin'));
        $this->actingAs($user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_period_defaults_to_current_month(): void
    {
        $component = Livewire::test('pages::reports');

        $this->assertSame('2026-10-01', $component->get('periodTo')->toDateString());
    }

    public function test_future_month_is_clamped_to_current_month(): void
    {
        $component = Livewire::test('pages::reports')
            ->set('periodTo', Carbon::parse('2026-12-01'));

        $this->assertSame('2026-10-01', $component->get('periodTo')->toDateString());
    }

    public function test_month_filter_uses_creation_date_instead_of_report_period(): void
    {
        [$currentReport] = $this->insertReport();
        [$previousReport] = $this->insertReport();
        DB::table('reports')->where('id', $previousReport)->update([
            'created_at' => '2026-09-30 23:59:59',
            'period_start' => '2026-07-01',
            'period_end' => '2026-08-31',
        ]);

        Livewire::test('pages::reports')
            ->assertSeeHtml('wire:target="download('.$currentReport.')"')
            ->assertDontSeeHtml('wire:target="download('.$previousReport.')"')
            ->set('periodTo', Carbon::parse('2026-09-27'))
            ->assertSeeHtml('wire:target="download('.$previousReport.')"')
            ->assertDontSeeHtml('wire:target="download('.$currentReport.')"');
    }

    public function test_channels_and_statistics_use_one_selected_month(): void
    {
        foreach (['pages::channels', 'pages::statistics'] as $page) {
            $component = Livewire::test($page)
                ->assertDontSeeHtml('wire:model.live="queryData.dateFrom"')
                ->set('queryData.dateTo', Carbon::parse('2026-09-27'));

            $this->assertSame('2026-09-01', $component->get('queryData.dateFrom')->toDateString());
            $this->assertSame('2026-09-01', $component->get('queryData.dateTo')->toDateString());

            $component->set('queryData.dateTo', Carbon::parse('2026-11-01'));

            $this->assertSame('2026-10-01', $component->get('queryData.dateFrom')->toDateString());
            $this->assertSame('2026-10-01', $component->get('queryData.dateTo')->toDateString());
        }
    }

    public function test_status_columns_are_removed(): void
    {
        $component = Livewire::test('pages::reports');

        $keys = array_column($component->get('columnSettings'), 'key');

        $this->assertNotContains('is_ready', $keys);
        $this->assertNotContains('is_accepted', $keys);
        $this->assertNotContains('is_sent', $keys);
        $component
            ->assertDontSee('Отчет готов')
            ->assertDontSee('Отчет принят менеджером')
            ->assertDontSee('Отчет отправлен клиенту');
    }

    public function test_empty_list_offers_report_creation(): void
    {
        $html = Livewire::test('pages::reports')->html();

        if (str_contains($html, '<table')) {
            $this->markTestSkipped('В БД уже есть отчеты за текущий период');
        }

        Livewire::test('pages::reports')
            ->assertSee('Нет отчетов для отображения')
            ->assertDontSee('Добавить клиенто-проект')
            ->assertSeeHtml('href="'.route('reports.create').'"');
    }

    public function test_table_stretches_to_full_width(): void
    {
        $html = Livewire::test('pages::reports')->html();

        if (! str_contains($html, '<table')) {
            $this->markTestSkipped('Нет отчетов для проверки ширины таблицы');
        }

        $this->assertStringContainsString('class="text-sm w-full"', $html);
    }

    public function test_actions_column_offers_download_edit_and_delete(): void
    {
        [$reportId] = $this->insertReport();

        Livewire::test('pages::reports')
            ->assertSee('Действия')
            ->assertDontSeeHtml('>Скачать</')
            ->assertSeeHtml('title="Скачать"')
            ->assertSeeHtml('wire:target="download('.$reportId.')"')
            ->assertSeeHtml('title="Редактировать"')
            ->assertSeeHtml('href="'.route('reports.create', $reportId).'"')
            ->assertSeeHtml('title="Удалить"');
    }

    public function test_read_only_user_cannot_edit_or_delete_report(): void
    {
        $role = Role::findByName('manager');
        $role->syncPermissions(['read reports', 'read clients and projects all']);

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);
        $this->actingAs($user);

        [$reportId] = $this->insertReport($user);

        Livewire::test('pages::reports')
            ->assertSeeHtml('title="Скачать"')
            ->assertDontSeeHtml('title="Редактировать"')
            ->assertDontSeeHtml('title="Удалить"')
            ->call('delete', $reportId)
            ->assertForbidden();

        $this->assertDatabaseHas('reports', ['id' => $reportId]);

        Livewire::test('pages::reports-create', ['reportId' => $reportId])
            ->assertForbidden();

        $this->get(route('reports.create', $reportId))
            ->assertForbidden();
    }

    public function test_edit_user_can_edit_but_cannot_delete_report(): void
    {
        $role = Role::findByName('manager');
        $role->syncPermissions([
            'read reports',
            'edit reports',
            'read clients and projects all',
        ]);

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);
        $this->actingAs($user);

        [$reportId] = $this->insertReport($user);

        Livewire::test('pages::reports')
            ->assertSeeHtml('title="Редактировать"')
            ->assertSeeHtml('href="'.route('reports.create', $reportId).'"')
            ->assertDontSeeHtml('title="Удалить"')
            ->call('delete', $reportId)
            ->assertForbidden();

        $this->assertDatabaseHas('reports', ['id' => $reportId]);
    }

    public function test_full_user_can_delete_report(): void
    {
        [$reportId] = $this->insertReport();

        Livewire::test('pages::reports')
            ->call('delete', $reportId)
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('reports', ['id' => $reportId]);
    }

    public function test_user_cannot_download_or_delete_inaccessible_report(): void
    {
        $owner = User::factory()->create(['is_active' => true]);
        [$reportId] = $this->insertReport($owner);

        $role = Role::findByName('seo');
        $role->syncPermissions([
            'read reports',
            'edit reports',
            'full reports',
            'read clients and projects self',
        ]);

        $viewer = User::factory()->create(['is_active' => true]);
        $viewer->assignRole($role);
        $this->actingAs($viewer);

        Livewire::test('pages::reports')
            ->call('download', $reportId)
            ->assertForbidden();

        Livewire::test('pages::reports')
            ->call('delete', $reportId)
            ->assertForbidden();

        $this->assertDatabaseHas('reports', ['id' => $reportId]);
    }

    public function test_editing_report_id_is_locked(): void
    {
        [$reportId] = $this->insertReport();

        $component = Livewire::test('pages::reports-create', ['reportId' => $reportId])
            ->assertSet('editingReportId', $reportId);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $component->set('editingReportId', $reportId + 1);
    }

    public function test_templates_button_is_secondary(): void
    {
        $html = Livewire::test('pages::reports')->html();

        $this->assertStringNotContainsString('bg-primary', $this->linkClasses($html, route('reports.templates')));
        $this->assertStringContainsString('bg-primary', $this->linkClasses($html, route('reports.create')));
    }

    /**
     * @return array{0: int, 1: Project, 2: int}
     */
    private function insertReport(?User $user = null): array
    {
        $user ??= User::query()->firstOrFail();
        $project = $this->createProject($user);
        $templateId = DB::table('templates')->insertGetId([
            'name' => 'Шаблон для действий',
            'path' => 'templates/actions.docx',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $reportId = DB::table('reports')->insertGetId([
            'template_id' => $templateId,
            'template_name' => 'Шаблон для действий',
            'client_id' => $project->client_id,
            'project_id' => $project->id,
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'specialist_id' => $project->specialist_id,
            'manager_id' => $user->id,
            'format' => 'docx',
            'created_by' => $user->id,
            'path' => 'reports/actions.docx',
            'created_at' => '2026-10-15 12:00:00',
            'updated_at' => '2026-10-15 12:00:00',
        ]);

        return [$reportId, $project, $templateId];
    }

    private function createProject(User $user): Project
    {
        $client = Client::factory()->create([
            'manager_id' => $user->id,
        ]);

        return Project::factory()->create([
            'client_id' => $client->id,
            'specialist_id' => $user->id,
            'is_active' => true,
            'project_type' => ProjectType::SEO_PROMOTION,
            'kpi' => Kpi::TRAFFIC,
        ]);
    }

    private function linkClasses(string $html, string $href): string
    {
        $pattern = '/<a href="'.preg_quote($href, '/').'"[^>]*class="([^"]*)"/u';

        $this->assertSame(1, preg_match($pattern, $html, $matches), 'Нет ссылки '.$href);

        return $matches[1];
    }
}
