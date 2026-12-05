<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\IntegrationProject;
use App\Models\Project;
use App\Models\YandexMetrikaSearchEnginesStats;
use App\Services\YandexMetrika\YandexMetrikaReportsSync;
use App\Services\YandexMetrikaService;
use Database\Seeders\IntegrationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Src\Domain\YandexMetrika\YandexMetrikaSearchEnginesStats as SearchFact;
use Tests\TestCase;

class YandexMetrikaSearchEnginesVisitsSyncTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IntegrationSeeder::class);
        Http::fake([
            'https://api-metrika.yandex.net/management/v1/counter/*' => Http::response(['counter' => ['time_zone_name' => 'Europe/Moscow']]),
        ]);
    }

    #[Test]
    public function test_command_writes_visits_rows_for_enabled_report(): void
    {
        $project = Project::factory()->create();
        $integration = Integration::query()->where('code', 'yandex_metrika')->firstOrFail();

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'oauth_token' => 'token',
                'oauth_yandex_login' => 'login',
                'counter_id' => 12345678,
                'sync_enabled_at' => '2026-08-01',
                'visits_metric' => 'visits',
                'search_engines_all' => false,
                'search_engines' => ['yandex'],
                'reports' => [
                    'visits_search_engines' => true,
                ],
            ],
        ]);

        $this->mock(YandexMetrikaService::class, function ($mock) {
            $mock->shouldReceive('setupClientFromSettings')->atLeast()->once();
            $mock->shouldReceive('fetchSearchEnginesVisitsStats')->atLeast()->once()->andReturn([
                ['search_engine' => 'yandex', 'search_engine_label' => 'Яндекс', 'month' => '2026-08-01', 'value' => 42],
            ]);
        });

        $this->artisan('metrika:sync', ['report' => 'visits_search_engines'])->assertSuccessful();

        $this->assertSame(1, YandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $project->id)
            ->where('search_engine', '!=', SearchFact::COVERAGE_ENGINE)
            ->count());

        $yandex = YandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'yandex')
            ->first();

        $this->assertSame(42, $yandex->visits);
        $this->assertSame(0, $yandex->conversions);
    }

    public function test_failed_sync_preserves_previous_visits_and_successful_empty_sync_records_zero(): void
    {
        $project = Project::factory()->create();
        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => Integration::query()->where('code', 'yandex_metrika')->firstOrFail()->id,
            'is_enabled' => true,
            'settings' => [],
        ]);
        $row = YandexMetrikaSearchEnginesStats::query()->create([
            'project_id' => $project->id,
            'search_engine' => 'yandex',
            'month' => '2026-11-10',
            'grain' => 'day',
            'visits' => 23,
            'conversions' => 17,
        ]);
        $this->mock(YandexMetrikaService::class, function ($mock): void {
            $mock->shouldReceive('setupClientFromSettings');
            $mock->shouldReceive('fetchSearchEnginesVisitsStats')->once()->ordered()->andThrow(new RuntimeException('API unavailable'));
            $mock->shouldReceive('fetchSearchEnginesVisitsStats')->once()->ordered()->andReturn([]);
        });

        $sync = app(YandexMetrikaReportsSync::class);
        $day = Carbon::parse('2026-11-10');
        try {
            $sync->syncReport($project->id, [], YandexMetrikaReportsSync::VISITS_SEARCH_ENGINES, $day, $day);
            $this->fail('Expected API error');
        } catch (RuntimeException $exception) {
            $this->assertSame('API unavailable', $exception->getMessage());
        }
        $this->assertSame(23, $row->refresh()->visits);

        $sync->syncReport($project->id, [], YandexMetrikaReportsSync::VISITS_SEARCH_ENGINES, $day, $day);
        $this->assertSame(0, $row->refresh()->visits);
        $this->assertSame(17, $row->conversions);
        $this->assertDatabaseHas('yandex_metrika_search_engines_stats', [
            'project_id' => $project->id,
            'search_engine' => SearchFact::COVERAGE_ENGINE,
            'visits_collected' => true,
            'visits' => 0,
        ]);
    }

    #[Test]
    public function test_command_skips_projects_without_visits_report(): void
    {
        $project = Project::factory()->create();
        $integration = Integration::query()->where('code', 'yandex_metrika')->firstOrFail();

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'oauth_token' => 'token',
                'counter_id' => 12345678,
                'sync_enabled_at' => '2026-08-01',
                'reports' => [
                    'goals_search_engines' => true,
                ],
            ],
        ]);

        $this->artisan('metrika:sync', ['report' => 'visits_search_engines'])->assertSuccessful();

        $this->assertSame(0, YandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $project->id)
            ->count());
    }
}
