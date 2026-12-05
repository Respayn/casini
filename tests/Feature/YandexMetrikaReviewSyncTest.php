<?php

namespace Tests\Feature;

use App\Contracts\YandexMetrikaClientInterface;
use App\Data\IntegrationSync\IntegrationSyncCollectContext;
use App\Factories\YandexMetrikaClientFactory;
use App\Models\CallibriDailyLeadCount;
use App\Models\Integration;
use App\Models\IntegrationProject;
use App\Models\Project;
use App\Models\YandexMetrikaGoalDirectSummary;
use App\Models\YandexMetrikaVisitsGeo;
use App\Repositories\AgencyRepository;
use App\Services\IntegrationSync\Collectors\YandexMetrikaReportsCollector;
use App\Services\ProjectFacts\ProjectKpiFactsService;
use App\Services\YandexMetrikaService;
use Database\Seeders\IntegrationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Src\Domain\YandexMetrika\YandexMetrikaFiltersBuilder;
use Src\Infrastructure\Persistence\Eloquent\EloquentYandexMetrikaRepository;
use Tests\TestCase;

class YandexMetrikaReviewSyncTest extends TestCase
{
    use DatabaseTransactions;

    private const COUNTER_ENDPOINT = 'https://api-metrika.yandex.net/management/v1/counter/501';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IntegrationSeeder::class);
        $this->travelTo(Carbon::parse('2026-12-05 12:00:00', 'UTC'));
    }

    public static function managementFailures(): array
    {
        return [
            'unauthorized' => [401, [], false, 'Нет доступа к счётчику Яндекс Метрики'],
            'forbidden' => [403, [], false, 'Нет доступа к счётчику Яндекс Метрики'],
            'rate limit' => [429, [], true, 'Не удалось подтвердить часовой пояс'],
            'server unavailable' => [503, [], true, 'Не удалось подтвердить часовой пояс'],
            'invalid timezone' => [200, ['counter' => ['time_zone_name' => 'bad']], true, 'Не удалось подтвердить часовой пояс'],
        ];
    }

    #[DataProvider('managementFailures')]
    public function test_management_uses_oauth_and_distinguishes_access_and_temporary_errors(
        int $status,
        array $response,
        bool $requeue,
        string $message,
    ): void {
        $integration = $this->integration(['visits_geo' => true]);
        Http::fake([self::COUNTER_ENDPOINT => Http::response($response, $status)]);
        $this->mock(YandexMetrikaService::class)->shouldNotReceive('setupClientFromSettings');

        $result = app(YandexMetrikaReportsCollector::class)->collectRange(
            $integration->project_id, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30')
        );

        $this->assertFalse($result->ok);
        $this->assertSame($requeue, $result->requeue);
        $this->assertStringContainsString($message, $result->error);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'OAuth fake-token'));
        $this->assertSame('UTC', $integration->refresh()->settings['counter_time_zone']);
    }

    public function test_partial_backfill_replaces_only_requested_daily_rows_and_preserves_monthly_results(): void
    {
        $integration = $this->integration(['visits_geo' => true, 'goals_direct_summary' => true]);
        $id = $integration->project_id;
        $this->mockManagement();
        $repo = app(EloquentYandexMetrikaRepository::class);
        $repo->upsertVisitsGeo($id, 'Казань', '2026-11-01', 'visits', 77);
        $repo->upsertGoalDirectSummary($id, [
            ['goal_name' => 'Заявка', 'month' => '2026-11-04', 'conversions' => 41],
            ['goal_name' => 'Заявка', 'month' => '2026-11-05', 'conversions' => 42],
            ['goal_name' => 'Заявка', 'month' => '2026-11-06', 'conversions' => 43],
        ]);
        $repo->upsertGoalDirectCampaigns($id, [
            ['goal_name' => 'Заявка', 'campaign_id' => 51, 'campaign_name' => 'Кампания', 'month' => '2026-11-01', 'conversions' => 77],
        ]);
        $mock = $this->mock(YandexMetrikaService::class);
        $mock->shouldReceive('setupClientFromSettings')->once();
        $mock->shouldNotReceive('fetchGeoVisitsStats', 'fetchDirectSummaryGoalsByCampaignStats');
        $mock->shouldReceive('fetchDirectSummaryGoalsStats')->once()
            ->withArgs(fn (Carbon $from, Carbon $to) => $from->toDateString() === '2026-11-05' && $to->toDateString() === '2026-11-05')
            ->andReturn([['goal_name' => 'Заявка', 'month' => '2026-11-05', 'value' => 1]]);

        $this->artisan('integrations:backfill', [
            '--project' => $id, '--collector' => 'yandex_metrika', '--from' => '2026-11-05', '--to' => '2026-11-05',
        ])->assertSuccessful();

        $this->assertSame(77, YandexMetrikaVisitsGeo::query()->where('project_id', $id)->value('visits'));
        foreach ([4 => 41, 5 => 1, 6 => 43] as $day => $expected) {
            $this->assertSame($expected, YandexMetrikaGoalDirectSummary::query()
                ->where('project_id', $id)->whereDate('month', '2026-11-0'.$day)->value('conversions'));
        }
        $this->assertDatabaseHas('yandex_metrika_goal_direct_campaigns', [
            'project_id' => $id, 'campaign_id' => 51, 'conversions' => 77,
        ]);
        $this->assertDatabaseHas('yandex_metrika_goal_coverage', [
            'project_id' => $id, 'report' => 'goals_direct_summary', 'date' => '2026-11-05',
        ]);
    }

    public static function changedConnections(): array
    {
        return ['counter' => ['counter_id', 502], 'filter' => ['filters', ['geo' => 'Москва']], 'disabled' => [null, false]];
    }

    #[DataProvider('changedConnections')]
    public function test_reply_for_changed_integration_cannot_replace_data(?string $setting, mixed $value): void
    {
        $integration = $this->integration(['visits_geo' => true]);
        $this->mockManagement();
        app(EloquentYandexMetrikaRepository::class)->upsertVisitsGeo($integration->project_id, 'Казань', '2026-11-01', 'visits', 77);
        $mock = $this->mock(YandexMetrikaService::class);
        $mock->shouldReceive('setupClientFromSettings')->once();
        $mock->shouldReceive('fetchGeoVisitsStats')->once()->andReturnUsing(function () use ($integration, $setting, $value) {
            $integration->refresh();
            if ($setting === null) {
                $integration->update(['is_enabled' => false]);
            } else {
                $integration->update(['settings' => array_replace($integration->settings, [$setting => $value])]);
            }

            return [['city' => 'Москва', 'month' => '2026-11-01', 'value' => 55]];
        });

        $result = app(YandexMetrikaReportsCollector::class)->collectRange(
            $integration->project_id, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30')
        );

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('Настройки Яндекс Метрики изменились', $result->error);
        $this->assertSame(['Казань' => 77], YandexMetrikaVisitsGeo::query()
            ->where('project_id', $integration->project_id)->pluck('visits', 'city')->all());
    }

    public function test_duplicate_page_keeps_the_previous_month_snapshot(): void
    {
        $integration = $this->integration(['visits_geo' => true]);
        $this->mockManagement();
        app(EloquentYandexMetrikaRepository::class)->upsertVisitsGeo($integration->project_id, 'Казань', '2026-11-01', 'visits', 77);

        $client = $this->createMock(YandexMetrikaClientInterface::class);
        $offsets = [];
        $client->expects($this->exactly(2))->method('getVisitsReport')->willReturnCallback(function (array $params) use (&$offsets) {
            $offsets[] = $params['offset'];
            $this->assertSame('ym:s:regionCity', $params['sort']);

            return ['total_rows' => 2, 'data' => [['dimensions' => [['id' => 213, 'name' => 'Москва']], 'metrics' => [9]]]];
        });
        $factory = $this->createStub(YandexMetrikaClientFactory::class);
        $factory->method('create')->willReturn($client);
        $this->app->instance(YandexMetrikaService::class, new YandexMetrikaService(
            $factory, new YandexMetrikaFiltersBuilder, app(AgencyRepository::class)
        ));

        $result = app(YandexMetrikaReportsCollector::class)->collectRange(
            $integration->project_id, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30')
        );

        $this->assertFalse($result->ok);
        $this->assertSame([1, 2], $offsets);
        $this->assertSame(['Казань' => 77], YandexMetrikaVisitsGeo::query()
            ->where('project_id', $integration->project_id)->pluck('visits', 'city')->all());
    }

    public function test_first_december_night_replays_november_end_and_its_monthly_campaigns(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 01:00:00', 'UTC'));
        $integration = $this->integration(['goals_direct_summary' => true]);
        $this->mockManagement();
        $mock = $this->mock(YandexMetrikaService::class);
        $mock->shouldReceive('setupClientFromSettings')->twice();
        $daily = [];
        $monthly = [];
        $mock->shouldReceive('fetchDirectSummaryGoalsStats')->twice()->andReturnUsing(function (Carbon $from, Carbon $to) use (&$daily) {
            $daily[] = [$from->toDateString(), $to->toDateString()];

            return $from->month === 11 ? [['goal_name' => 'Заявка', 'month' => '2026-11-30', 'value' => 7]] : [];
        });
        $mock->shouldReceive('fetchDirectSummaryGoalsByCampaignStats')->twice()->andReturnUsing(function (Carbon $from, Carbon $to) use (&$monthly) {
            $monthly[] = [$from->toDateString(), $to->toDateString()];

            return [];
        });
        $repo = app(EloquentYandexMetrikaRepository::class);
        $repo->upsertGoalDirectSummary($integration->project_id, [
            ['goal_name' => 'Заявка', 'month' => '2026-11-29', 'conversions' => 4],
        ]);

        $result = app(YandexMetrikaReportsCollector::class)->collect(new IntegrationSyncCollectContext(
            $integration->project_id, Carbon::parse('2026-12-01')
        ));

        $this->assertTrue($result->ok, $result->error ?? '');
        $this->assertSame([['2026-12-01', '2026-12-01'], ['2026-11-30', '2026-11-30']], $daily);
        $this->assertSame([['2026-12-01', '2026-12-01'], ['2026-11-01', '2026-11-30']], $monthly);
        $this->assertSame(7, YandexMetrikaGoalDirectSummary::query()
            ->where('project_id', $integration->project_id)->whereDate('month', '2026-11-30')->value('conversions'));
        $this->assertSame(4, YandexMetrikaGoalDirectSummary::query()
            ->where('project_id', $integration->project_id)->whereDate('month', '2026-11-29')->value('conversions'));
    }

    public static function midnightCases(): array
    {
        return [
            'Callibri closes first' => ['America/New_York', '2026-12-01 01:00 UTC', '2026-12-01 06:00 UTC'],
            'Metrika closes first' => ['Asia/Yekaterinburg', '2026-11-30 21:00 UTC', '2026-12-01 01:00 UTC'],
        ];
    }

    #[DataProvider('midnightCases')]
    public function test_combined_fact_waits_for_both_calendars_and_successful_zero(string $zone, string $early, string $later): void
    {
        $integration = $this->integration(['goals_direct_summary' => true], $zone);
        $id = $integration->project_id;
        IntegrationProject::query()->create([
            'project_id' => $id,
            'integration_id' => Integration::query()->where('code', 'callibri')->firstOrFail()->id,
            'is_enabled' => true,
            'settings' => [],
        ]);
        $day = Carbon::parse('2026-11-30', 'UTC');
        $facts = fn () => app(ProjectKpiFactsService::class)->leadsByDayForProjects([$id], $day, $day, closedDaysOnly: true)[$id];
        $this->travelTo(Carbon::parse($later));
        $this->assertSame([], $facts());
        CallibriDailyLeadCount::query()->create(['project_id' => $id, 'date' => $day, 'leads_count' => 0]);
        $this->assertSame([], $facts());
        DB::table('yandex_metrika_goal_coverage')->insert(['project_id' => $id, 'date' => '2026-11-30', 'report' => 'goals_direct_summary']);
        $this->assertSame(['2026-11-30' => 0], $facts());
        $this->travelTo(Carbon::parse($early));
        $this->assertSame([], $facts());
    }

    private function integration(array $reports, string $timezone = 'UTC'): IntegrationProject
    {
        return IntegrationProject::query()->create([
            'project_id' => Project::factory()->create(['is_active' => true])->id,
            'integration_id' => Integration::query()->where('code', 'yandex_metrika')->firstOrFail()->id,
            'is_enabled' => true,
            'settings' => [
                'oauth_token' => 'fake-token',
                'counter_id' => 501,
                'counter_time_zone' => $timezone,
                'sync_enabled_at' => '2026-11-01',
                'goals' => [101],
                'reports' => $reports,
            ],
        ]);
    }

    private function mockManagement(): void
    {
        Http::fake([self::COUNTER_ENDPOINT => Http::response(['counter' => ['time_zone_name' => 'Europe/Moscow']])]);
    }
}
