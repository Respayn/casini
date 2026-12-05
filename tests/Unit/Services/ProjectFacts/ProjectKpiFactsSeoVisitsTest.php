<?php

namespace Tests\Unit\Services\ProjectFacts;

use App\Data\IntegrationSettings\YandexMetrikaIntegrationSettingsData;
use App\Enums\MetrikaStatsGrain;
use App\Factories\CallibriFilterFactory;
use App\Repositories\CallibriLeadRepository;
use App\Repositories\YandexSearchApiDailyTopPercentRepository;
use App\Services\IntegrationSync\IntegrationProjectCredentials;
use App\Services\ProjectFacts\ProjectKpiFactsService;
use Illuminate\Support\Carbon;
use Mockery;
use Src\Domain\YandexDirect\YandexDirectRepositoryInterface;
use Src\Domain\YandexMetrika\YandexMetrikaRepositoryInterface;
use Src\Domain\YandexMetrika\YandexMetrikaSearchEnginesStats;
use Tests\TestCase;

class ProjectKpiFactsSeoVisitsTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_statistics_loads_both_metrics_in_one_batch_and_excludes_old_users(): void
    {
        $row = fn (int $projectId, string $date, string $grain, int $visits, int $conversions, ?bool $collected = null) => YandexMetrikaSearchEnginesStats::restore([
            'project_id' => $projectId,
            'search_engine' => 'yandex',
            'month' => $date,
            'grain' => $grain,
            'visits' => $visits,
            'conversions' => $conversions,
            'visits_collected' => $collected,
        ]);
        $repository = Mockery::mock(YandexMetrikaRepositoryInterface::class);
        $repository->shouldReceive('getSearchEnginesStatsForProjects')->with([5, 6], Mockery::any())->once()->andReturn([
            $row(5, '2026-11-01', 'month', 100, 17),
            $row(5, '2026-11-02', 'day', 10, 0),
            $row(5, '2026-11-03', 'day', 13, 0),
            $row(6, '2026-11-01', 'month', 100, 17, false),
            $row(6, '2026-11-02', 'day', 7, 0, false),
            $row(6, '2026-11-03', 'day', 0, 0, true),
        ]);

        $first = Carbon::parse('2026-11-01');
        $second = Carbon::parse('2026-11-02');
        $third = Carbon::parse('2026-11-03');
        $end = Carbon::parse('2026-11-30');
        $credentials = $this->createStub(IntegrationProjectCredentials::class);
        $credentials->method('mapByProjects')->willReturn(collect());
        $result = $this->makeService($credentials, $repository)->seoFactsForStatistics(
            [5, 6], $first, $end,
            ['first' => [$first, $second], 'three' => [$first, $third], 'closing' => [$first, $end]],
            allowLegacyMonthlyTotal: false,
        );

        $this->assertSame([
            5 => [
                'first' => ['visits' => 10, 'conversions' => null],
                'three' => ['visits' => 23, 'conversions' => null],
                'closing' => ['visits' => 100, 'conversions' => 17],
            ],
            6 => [
                'first' => ['visits' => null, 'conversions' => null],
                'three' => ['visits' => 0, 'conversions' => null],
                'closing' => ['visits' => null, 'conversions' => 17],
            ],
        ], $result['windows']);
    }

    public function test_statistics_uses_each_counter_midnight_for_its_own_data(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 00:30:00', 'UTC'));
        $date = Carbon::parse('2026-12-04', 'UTC');
        $credentials = $this->createStub(IntegrationProjectCredentials::class);
        $credentials->method('integrationFromMap')->willReturnCallback(fn ($map, int $id) => (object) [
            'settings' => ['counter_time_zone' => $id === 5 ? 'Europe/Moscow' : 'America/New_York'],
        ]);
        $repository = $this->createStub(YandexMetrikaRepositoryInterface::class);
        $repository->method('getSearchEnginesStatsForProjects')->willReturn(array_map(
            fn (int $id) => YandexMetrikaSearchEnginesStats::restore([
                'project_id' => $id, 'search_engine' => 'yandex', 'month' => '2026-12-04',
                'grain' => 'day', 'visits' => 222, 'conversions' => 1,
            ]),
            [5, 6]
        ));

        $facts = $this->makeService($credentials, $repository)->seoFactsForStatistics(
            [5, 6], $date, $date, ['day_4' => [$date, $date]], false,
        );

        $this->assertSame(222, $facts['windows'][5]['day_4']['visits']);
        $this->assertArrayNotHasKey(6, $facts['windows']);
        $this->assertArrayNotHasKey(6, $facts['visits']);
    }

    public function test_month_grain_row_requires_a_full_month_and_monthly_fallback(): void
    {
        $credentials = Mockery::mock(IntegrationProjectCredentials::class);
        $credentials->shouldReceive('settingsFor')
            ->with(5, 'yandex_metrika')
            ->andReturn([
                'visits_metric' => YandexMetrikaIntegrationSettingsData::VISITS_METRIC_VISITS,
            ]);

        $metrika = Mockery::mock(YandexMetrikaRepositoryInterface::class);
        $metrika->shouldReceive('getSearchEnginesStats')
            ->times(3)
            ->andReturn([
                YandexMetrikaSearchEnginesStats::restore([
                    'project_id' => 5,
                    'search_engine' => 'yandex',
                    'month' => '2026-09-01',
                    'grain' => MetrikaStatsGrain::Month->value,
                    'visits' => 100,
                    'conversions' => 0,
                ]),
            ]);

        $service = $this->makeService($credentials, $metrika);

        $this->assertNull(
            $service->seoVisitsForFactWindow(
                5,
                Carbon::parse('2026-09-01'),
                Carbon::parse('2026-09-07'),
            ),
        );
        $start = Carbon::parse('2026-09-01');
        $end = Carbon::parse('2026-09-30');

        $this->assertSame(100, $service->seoVisitsForFactWindow(5, $start, $end));
        $this->assertNull($service->seoVisitsForFactWindow(5, $start, $end, allowLegacyMonthlyTotal: false));
    }

    public function test_day_rows_exclude_month_grain_from_sum(): void
    {
        $credentials = Mockery::mock(IntegrationProjectCredentials::class);
        $credentials->shouldReceive('settingsFor')
            ->with(5, 'yandex_metrika')
            ->andReturn([
                'visits_metric' => YandexMetrikaIntegrationSettingsData::VISITS_METRIC_VISITS,
            ]);

        $metrika = Mockery::mock(YandexMetrikaRepositoryInterface::class);
        $metrika->shouldReceive('getSearchEnginesStats')
            ->once()
            ->andReturn([
                YandexMetrikaSearchEnginesStats::restore([
                    'project_id' => 5,
                    'search_engine' => 'yandex',
                    'month' => '2026-09-01',
                    'grain' => MetrikaStatsGrain::Month->value,
                    'visits' => 100,
                    'conversions' => 0,
                ]),
                YandexMetrikaSearchEnginesStats::restore([
                    'project_id' => 5,
                    'search_engine' => 'yandex',
                    'month' => '2026-09-01',
                    'grain' => MetrikaStatsGrain::Day->value,
                    'visits' => 10,
                    'conversions' => 0,
                ]),
                YandexMetrikaSearchEnginesStats::restore([
                    'project_id' => 5,
                    'search_engine' => 'yandex',
                    'month' => '2026-09-02',
                    'grain' => MetrikaStatsGrain::Day->value,
                    'visits' => 12,
                    'conversions' => 0,
                ]),
            ]);

        $service = $this->makeService($credentials, $metrika);

        $this->assertSame(
            22,
            $service->seoVisitsForFactWindow(
                5,
                Carbon::parse('2026-09-01'),
                Carbon::parse('2026-09-02'),
            ),
        );
    }

    private function makeService(
        IntegrationProjectCredentials $credentials,
        YandexMetrikaRepositoryInterface $metrika,
    ): ProjectKpiFactsService {
        return new ProjectKpiFactsService(
            $credentials,
            Mockery::mock(CallibriFilterFactory::class),
            Mockery::mock(YandexDirectRepositoryInterface::class),
            Mockery::mock(CallibriLeadRepository::class),
            $metrika,
            Mockery::mock(YandexSearchApiDailyTopPercentRepository::class),
        );
    }
}
