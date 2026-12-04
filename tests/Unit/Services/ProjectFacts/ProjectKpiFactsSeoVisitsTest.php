<?php

namespace Tests\Unit\Services\ProjectFacts;

use App\Data\IntegrationSettings\YandexMetrikaIntegrationSettingsData;
use App\Enums\MetrikaStatsGrain;
use App\Factories\CallibriFilterFactory;
use App\Repositories\CallibriLeadRepository;
use App\Repositories\YandexSearchApiDailyTopPercentRepository;
use App\Services\IntegrationSync\IntegrationProjectCredentials;
use App\Services\ProjectFacts\ProjectKpiFactsService;
use App\Services\YandexMetrika\YandexMetrikaReportsSync;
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

    public function test_unique_users_period_uses_stored_total_not_sum_of_days(): void
    {
        $credentials = Mockery::mock(IntegrationProjectCredentials::class);
        $credentials->shouldReceive('settingsFor')
            ->with(5, 'yandex_metrika')
            ->andReturn([
                'visits_metric' => YandexMetrikaIntegrationSettingsData::VISITS_METRIC_USERS,
            ]);

        $metrika = Mockery::mock(YandexMetrikaRepositoryInterface::class);
        $metrika->shouldReceive('getVisitsPeriodTotal')
            ->once()
            ->with(
                5,
                YandexMetrikaReportsSync::VISITS_SEARCH_ENGINES,
                '2026-09-01',
                '2026-09-02',
            )
            ->andReturn(1);
        $metrika->shouldReceive('getSearchEnginesStats')->never();

        $service = $this->makeService($credentials, $metrika);

        $this->assertSame(
            1,
            $service->seoVisitsForFactWindow(
                5,
                Carbon::parse('2026-09-01'),
                Carbon::parse('2026-09-02'),
            ),
        );
    }

    public function test_unique_users_without_period_total_returns_null_not_day_sum(): void
    {
        $credentials = Mockery::mock(IntegrationProjectCredentials::class);
        $credentials->shouldReceive('settingsFor')
            ->with(5, 'yandex_metrika')
            ->andReturn([
                'visits_metric' => YandexMetrikaIntegrationSettingsData::VISITS_METRIC_USERS,
            ]);

        $metrika = Mockery::mock(YandexMetrikaRepositoryInterface::class);
        $metrika->shouldReceive('getVisitsPeriodTotal')->andReturn(null);
        $metrika->shouldReceive('getSearchEnginesStats')->never();

        $service = $this->makeService($credentials, $metrika);

        $this->assertNull(
            $service->seoVisitsForFactWindow(
                5,
                Carbon::parse('2026-09-01'),
                Carbon::parse('2026-09-02'),
            ),
        );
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
