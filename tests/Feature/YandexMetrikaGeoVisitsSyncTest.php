<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\IntegrationProject;
use App\Models\Project;
use App\Models\YandexMetrikaVisitsGeo;
use App\Repositories\IntegrationRepository;
use App\Services\IntegrationSync\YandexMetrikaSyncPeriod;
use App\Services\YandexMetrika\YandexMetrikaReportsSync;
use App\Services\YandexMetrikaService;
use Database\Seeders\IntegrationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Src\Infrastructure\Persistence\Eloquent\EloquentYandexMetrikaRepository;
use Tests\TestCase;

class YandexMetrikaGeoVisitsSyncTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function test_sync_report_writes_visits_rows_for_geo(): void
    {
        $project = Project::factory()->create();
        $repository = app(EloquentYandexMetrikaRepository::class);
        $repository->upsertVisitsGeo($project->id, 'Казань', '2026-08-01', 'visits', 7);
        $repository->upsertVisitsGeo($project->id, 'Казань', '2026-08-01', 'users', 3);
        $repository->upsertVisitsGeo($project->id, 'Казань', '2026-07-01', 'visits', 9);
        $metrikaService = $this->createMock(YandexMetrikaService::class);
        $metrikaService->expects($this->once())->method('setupClientFromSettings');
        $metrikaService->expects($this->once())
            ->method('fetchGeoVisitsStats')
            ->willReturn([
                [
                    'city' => 'Москва',
                    'month' => '2026-08-01',
                    'visits' => 42,
                    'visitors' => 0,
                    'value' => 42,
                ],
            ]);

        $this->seed(IntegrationSeeder::class);
        $settings = [
            'oauth_token' => 'token',
            'oauth_yandex_login' => 'login',
            'counter_id' => 12345678,
            'visits_metric' => 'visits',
            'reports' => ['visits_geo' => true],
        ];
        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => Integration::query()->where('code', 'yandex_metrika')->firstOrFail()->id,
            'is_enabled' => true,
            'settings' => $settings,
        ]);
        $sync = new YandexMetrikaReportsSync(
            $metrikaService,
            app(EloquentYandexMetrikaRepository::class),
            app(IntegrationRepository::class),
            new YandexMetrikaSyncPeriod,
        );

        $sync->syncReport(
            $project->id,
            $settings,
            YandexMetrikaReportsSync::VISITS_GEO,
            Carbon::parse('2026-08-01'),
            Carbon::parse('2026-08-31'),
        );

        $row = YandexMetrikaVisitsGeo::query()
            ->where('project_id', $project->id)
            ->where('city', 'Москва')
            ->first();

        $this->assertNotNull($row);
        $this->assertSame(42, $row->visits);
        $this->assertSame(0, $row->visitors);
        $this->assertSame(0, $row->goal_reaches);
        $this->assertDatabaseHas('yandex_metrika_visits_geo', [
            'project_id' => $project->id, 'city' => 'Казань', 'month' => '2026-08-01',
            'visits' => 0, 'visitors' => 3,
        ]);
        $this->assertDatabaseHas('yandex_metrika_visits_geo', [
            'project_id' => $project->id, 'city' => 'Казань', 'month' => '2026-07-01',
            'visits' => 9,
        ]);
    }

    #[Test]
    public function test_ready_reports_skips_geo_when_disabled(): void
    {
        $sync = new YandexMetrikaReportsSync(
            $this->createStub(YandexMetrikaService::class),
            $this->createStub(EloquentYandexMetrikaRepository::class),
            $this->createStub(IntegrationRepository::class),
            new YandexMetrikaSyncPeriod,
        );

        $this->assertSame(
            [YandexMetrikaReportsSync::VISITS_SEARCH_QUERIES],
            $sync->readyReports([
                'oauth_token' => 'token',
                'counter_id' => 12345678,
                'sync_enabled_at' => '2026-08-01',
                'reports' => [
                    'visits_search_queries' => true,
                ],
            ]),
        );
        $this->assertSame(
            [YandexMetrikaReportsSync::VISITS_GEO],
            $sync->readyReports([
                'oauth_token' => 'token',
                'counter_id' => 12345678,
                'sync_enabled_at' => '2026-08-01',
                'reports' => [
                    'visits_geo' => true,
                ],
            ]),
        );
    }

    #[Test]
    public function test_upsert_does_not_overwrite_the_other_metric(): void
    {
        $project = Project::factory()->create();
        $repository = app(EloquentYandexMetrikaRepository::class);

        $repository->upsertVisitsGeo($project->id, 'Челябинск', '2026-09-01', 'visits', 10);
        $repository->upsertVisitsGeo($project->id, 'Челябинск', '2026-09-01', 'users', 5);

        $row = YandexMetrikaVisitsGeo::query()
            ->where('project_id', $project->id)
            ->where('city', 'Челябинск')
            ->first();

        $this->assertNotNull($row);
        $this->assertSame(10, $row->visits);
        $this->assertSame(5, $row->visitors);
        $this->assertSame(0, $row->goal_reaches);
    }
}
