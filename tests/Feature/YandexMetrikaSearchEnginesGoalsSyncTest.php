<?php

namespace Tests\Feature;

use App\Contracts\YandexMetrikaClientInterface;
use App\Factories\YandexMetrikaClientFactory;
use App\Models\Integration;
use App\Models\IntegrationProject;
use App\Models\Project;
use App\Models\YandexMetrikaSearchEngineGoal;
use App\Models\YandexMetrikaSearchEnginesStats;
use App\Repositories\AgencyRepository;
use App\Repositories\IntegrationRepository;
use App\Services\IntegrationSync\YandexMetrikaSyncPeriod;
use App\Services\YandexMetrika\YandexMetrikaReportsSync;
use App\Services\YandexMetrikaService;
use Database\Seeders\IntegrationSeeder;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Src\Domain\Reports\ReportPeriodBuckets;
use Src\Domain\ValueObjects\DateTimeRange;
use Src\Domain\YandexMetrika\YandexMetrikaFiltersBuilder;
use Src\Domain\YandexMetrika\YandexMetrikaRepositoryInterface;
use Src\Infrastructure\Persistence\Eloquent\EloquentYandexMetrikaRepository;
use Src\Infrastructure\Reports\YandexMetrikaSearchEngineGoals;
use Tests\TestCase;

class YandexMetrikaSearchEnginesGoalsSyncTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(IntegrationSeeder::class);
    }

    #[Test]
    public function test_upsert_does_not_overwrite_visits(): void
    {
        $project = Project::factory()->create();

        YandexMetrikaSearchEnginesStats::query()->create([
            'project_id' => $project->id,
            'search_engine' => 'yandex',
            'month' => '2026-08-01',
            'visits' => 500,
            'conversions' => 1,
        ]);

        app(YandexMetrikaRepositoryInterface::class)->upsertSearchEnginesConversions(
            $project->id,
            'yandex',
            '2026-08-01',
            12
        );

        $row = YandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'yandex')
            ->first();

        $this->assertSame(500, $row->visits);
        $this->assertSame(12, $row->conversions);
    }

    #[Test]
    public function test_sync_report_writes_selected_goals_including_zeros(): void
    {
        $project = Project::factory()->create();
        $client = $this->createMock(YandexMetrikaClientInterface::class);
        $client->expects($this->exactly(3))->method('getVisitsReport')
            ->with($this->callback(fn (array $params): bool => $params['metrics'] === 'ym:s:goal111reaches,ym:s:goal222reaches'
                && ! array_key_exists('timezone', $params)))
            ->willReturn(['total_rows' => 2, 'data' => [[
                'dimensions' => [['id' => 'yandex', 'name' => 'Yandex'], ['name' => '2026-08-01']],
                'metrics' => [8, 0],
            ], [
                'dimensions' => [['id' => 'yandex', 'name' => 'Yandex'], ['name' => '2026-09-01']],
                'metrics' => [9, 2],
            ]]]);
        $client->expects($this->exactly(2))->method('getGoals')
            ->willReturn(['goals' => [
                ['id' => 111, 'name' => 'Заявка'],
                ['id' => 222, 'name' => 'Звонок'],
            ]]);
        $factory = $this->createStub(YandexMetrikaClientFactory::class);
        $factory->method('create')->willReturn($client);
        $metrikaService = new YandexMetrikaService($factory, new YandexMetrikaFiltersBuilder, app(AgencyRepository::class));

        $settings = [
            'oauth_token' => 'token',
            'oauth_yandex_login' => 'login',
            'counter_id' => 12345678,
            'counter_time_zone' => 'Europe/Moscow',
            'goals' => [111, 222],
            'goals_metric' => 'target_visits',
            'reports' => ['goals_search_engines' => true],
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

        $collect = fn (string $until) => $sync->syncReport(
            $project->id,
            $settings,
            YandexMetrikaReportsSync::GOALS_SEARCH_ENGINES,
            Carbon::parse('2026-08-01'),
            Carbon::parse($until),
        );

        $collect('2026-08-31');

        $this->assertDatabaseMissing('yandex_metrika_search_engines_stats', [
            'project_id' => $project->id,
            'month' => '2026-09-01',
        ]);

        $this->assertSame(8, YandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'yandex')
            ->value('conversions'));
        $this->assertSame(0, YandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'yandex')
            ->value('visits'));

        $this->assertSame(8, YandexMetrikaSearchEngineGoal::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'yandex')
            ->where('goal_id', 111)
            ->value('conversions'));
        $this->assertSame(0, YandexMetrikaSearchEngineGoal::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'yandex')
            ->where('goal_id', 222)
            ->value('conversions'));
        $this->assertSame(0, YandexMetrikaSearchEngineGoal::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'google')
            ->where('goal_id', 111)
            ->value('conversions'));
        $this->assertSame('Заявка', YandexMetrikaSearchEngineGoal::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'yandex')
            ->where('goal_id', 111)
            ->value('goal_name'));

        $month = new DateTimeRange(new DateTimeImmutable('2026-08-01'), new DateTimeImmutable('2026-08-31'));
        $repository = app(EloquentYandexMetrikaRepository::class);
        $this->assertCount(4, $repository->getSearchEngineGoals($project->id, $month));

        $collect('2026-08-18');
        $this->assertCount(4, $repository->getSearchEngineGoals($project->id, $month));
        $this->assertSame(8, YandexMetrikaSearchEngineGoal::query()
            ->where('project_id', $project->id)->where('search_engine', 'yandex')->where('goal_id', 111)->value('conversions'));

        $collect('2026-08-31');
        $this->assertCount(4, $repository->getSearchEngineGoals($project->id, $month));
    }

    #[Test]
    public function test_confirmed_timezone_updates_only_the_selected_counter(): void
    {
        $project = Project::factory()->create();
        $integration = Integration::query()->where('code', 'yandex_metrika')->firstOrFail();
        $row = IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => ['oauth_token' => 'token', 'counter_id' => 1122, 'counter_time_zone' => 'Asia/Yekaterinburg', 'goals' => [111]],
        ]);
        Http::fake(['https://api-metrika.yandex.net/management/v1/counter/1122' => Http::response([
            'counter' => ['time_zone_name' => 'Europe/Moscow'],
        ])]);
        $sync = app(YandexMetrikaReportsSync::class);
        $oldSettings = $row->settings;
        $this->assertSame('Europe/Moscow', $sync->confirmCounterTimezone($project->id, $oldSettings)['counter_time_zone']);
        $this->assertSame([111], $row->refresh()->settings['goals']);

        $row->update(['settings' => array_replace($row->settings, ['counter_id' => 3344, 'counter_time_zone' => 'UTC'])]);
        try {
            $sync->confirmCounterTimezone($project->id, $oldSettings);
            $this->fail('Ожидалась ошибка после смены счётчика');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('изменились', $exception->getMessage());
        }

        $this->assertSame('UTC', $row->refresh()->settings['counter_time_zone']);
    }

    #[Test]
    public function test_command_writes_conversions_for_enabled_report(): void
    {
        Http::fake([
            'https://api-metrika.yandex.net/management/v1/counter/*' => Http::response(['counter' => ['time_zone_name' => 'Europe/Moscow']]),
        ]);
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
                'goals' => [111],
                'goals_metric' => 'target_visits',
                'reports' => [
                    'goals_search_engines' => true,
                ],
            ],
        ]);

        $this->mock(YandexMetrikaService::class, function ($mock) {
            $mock->shouldReceive('setupClientFromSettings')->once();
            $mock->shouldReceive('fetchSearchEnginesGoalsStats')->once()->andReturn([
                ['search_engine' => 'yandex', 'month' => '2026-08-01', 'goal_id' => 111, 'value' => 8],
                ['search_engine' => 'google', 'month' => '2026-08-01', 'goal_id' => 111, 'value' => 3],
            ]);
            $mock->shouldReceive('listGoalOptions')->once()->andReturn([
                ['id' => 111, 'name' => 'Заявка'],
            ]);
        });

        $this->travelTo(Carbon::parse('2026-09-01 12:00:00'), function (): void {
            $this->artisan('metrika:sync', ['report' => 'goals_search_engines'])->assertSuccessful();
        });

        $this->assertSame(8, YandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'yandex')
            ->value('conversions'));
        $this->assertSame(3, YandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'google')
            ->value('conversions'));
        $this->assertSame(0, YandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'yandex')
            ->value('visits'));

        $yandexGoal = YandexMetrikaSearchEngineGoal::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'yandex')
            ->where('goal_id', 111)
            ->whereDate('month', '2026-08-01')
            ->first();
        $googleGoal = YandexMetrikaSearchEngineGoal::query()
            ->where('project_id', $project->id)
            ->where('search_engine', 'google')
            ->where('goal_id', 111)
            ->whereDate('month', '2026-08-01')
            ->first();

        $this->assertSame('Заявка', $yandexGoal?->goal_name);
        $this->assertSame(8, $yandexGoal?->conversions);
        $this->assertSame(3, $googleGoal?->conversions);
    }

    public function test_closed_month_command_confirms_every_selected_goal_including_zero(): void
    {
        Http::fake([
            'https://api-metrika.yandex.net/management/v1/counter/*' => Http::response(['counter' => ['time_zone_name' => 'Europe/Moscow']]),
        ]);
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
                'goals' => [111, 222],
                'reports' => ['goals_search_engines' => true],
            ],
        ]);

        $this->mock(YandexMetrikaService::class, function ($mock): void {
            $mock->shouldReceive('setupClientFromSettings')->once();
            $mock->shouldReceive('fetchSearchEnginesGoalsStats')->once()
                ->withArgs(fn ($from, $to) => $from->toDateString() === '2026-11-01' && $to->toDateString() === '2026-11-30')
                ->andReturn([['search_engine' => 'yandex', 'month' => '2026-11-01', 'goal_id' => 111, 'value' => 8]]);
            $mock->shouldReceive('listGoalOptions')->once()->andReturn([]);
        });

        $this->travelTo(Carbon::parse('2026-12-05'), function () use ($project): void {
            $this->artisan('metrika:sync', ['report' => 'goals_search_engines', '--project' => $project->id])
                ->assertExitCode(2);
            $this->artisan('metrika:sync', ['report' => 'goals_search_engines', '--project' => $project->id, '--month' => '2026-12'])
                ->assertExitCode(2);
            $this->artisan('metrika:sync', ['report' => 'goals_search_engines', '--project' => $project->id, '--month' => '2026-11'])
                ->assertSuccessful();
        });

        $period = new DateTimeRange(new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-11-30'));
        $stats = app(YandexMetrikaRepositoryInterface::class)->getSearchEngineGoals($project->id, $period);
        $this->assertCount(4, $stats);
        $word = YandexMetrikaSearchEngineGoals::summarize(
            $stats, 'yandex', [111, 222], $period, ReportPeriodBuckets::make($period),
        );
        $this->assertSame('8', $word['total']);
        $this->assertSame(['8', '0'], array_column($word['pairs'], 'position'));
    }
}
