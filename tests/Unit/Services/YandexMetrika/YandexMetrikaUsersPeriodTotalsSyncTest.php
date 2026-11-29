<?php

namespace Tests\Unit\Services\YandexMetrika;

use App\Data\IntegrationSettings\YandexMetrikaIntegrationSettingsData;
use App\Repositories\AgencyRepository;
use App\Repositories\IntegrationRepository;
use App\Services\IntegrationSync\YandexMetrikaSyncPeriod;
use App\Services\YandexMetrika\YandexMetrikaReportsSync;
use App\Services\YandexMetrikaService;
use Illuminate\Support\Carbon;
use Src\Domain\YandexMetrika\YandexMetrikaRepositoryInterface;
use Tests\TestCase;

class YandexMetrikaUsersPeriodTotalsSyncTest extends TestCase
{
    public function test_users_metric_stores_period_totals_not_only_days(): void
    {
        $metrikaService = $this->createMock(YandexMetrikaService::class);
        $metrikaService->expects($this->once())->method('setupClientFromSettings');
        $metrikaService->expects($this->once())
            ->method('fetchSearchEnginesVisitsStats')
            ->willReturn([
                ['search_engine' => 'yandex', 'search_engine_label' => 'Яндекс', 'month' => '2026-09-01', 'value' => 5],
                ['search_engine' => 'yandex', 'search_engine_label' => 'Яндекс', 'month' => '2026-09-02', 'value' => 5],
            ]);
        $metrikaService->expects($this->atLeastOnce())
            ->method('fetchSearchEnginesUsersPeriodTotal')
            ->willReturn(7);

        $repository = $this->createMock(YandexMetrikaRepositoryInterface::class);
        $repository->expects($this->once())
            ->method('zeroSearchEnginesVisitsInRange')
            ->with(22, '2026-09-01', '2026-09-02');
        $repository->expects($this->exactly(2))->method('upsertSearchEnginesVisits');
        $repository->expects($this->atLeastOnce())
            ->method('upsertVisitsPeriodTotal')
            ->with(
                22,
                YandexMetrikaReportsSync::VISITS_SEARCH_ENGINES,
                $this->anything(),
                $this->anything(),
                7,
            );

        $agencyRepository = $this->createMock(AgencyRepository::class);
        $agencyRepository->method('getProjectTimeZone')->willReturn(null);

        $sync = new YandexMetrikaReportsSync(
            $metrikaService,
            $repository,
            $this->createStub(IntegrationRepository::class),
            $agencyRepository,
            new YandexMetrikaSyncPeriod,
        );

        $sync->syncReport(
            22,
            [
                'visits_metric' => YandexMetrikaIntegrationSettingsData::VISITS_METRIC_USERS,
                'search_engines_all' => true,
                'search_engines' => [],
            ],
            YandexMetrikaReportsSync::VISITS_SEARCH_ENGINES,
            Carbon::parse('2026-09-01'),
            Carbon::parse('2026-09-02'),
        );
    }

    public function test_visits_metric_skips_period_totals(): void
    {
        $metrikaService = $this->createMock(YandexMetrikaService::class);
        $metrikaService->expects($this->once())->method('setupClientFromSettings');
        $metrikaService->expects($this->once())
            ->method('fetchSearchEnginesVisitsStats')
            ->willReturn([
                ['search_engine' => 'yandex', 'search_engine_label' => 'Яндекс', 'month' => '2026-09-01', 'value' => 5],
            ]);
        $metrikaService->expects($this->never())->method('fetchSearchEnginesUsersPeriodTotal');

        $repository = $this->createMock(YandexMetrikaRepositoryInterface::class);
        $repository->expects($this->once())->method('zeroSearchEnginesVisitsInRange');
        $repository->expects($this->once())->method('upsertSearchEnginesVisits');
        $repository->expects($this->never())->method('upsertVisitsPeriodTotal');

        $agencyRepository = $this->createMock(AgencyRepository::class);
        $agencyRepository->method('getProjectTimeZone')->willReturn(null);

        $sync = new YandexMetrikaReportsSync(
            $metrikaService,
            $repository,
            $this->createStub(IntegrationRepository::class),
            $agencyRepository,
            new YandexMetrikaSyncPeriod,
        );

        $sync->syncReport(
            22,
            [
                'visits_metric' => YandexMetrikaIntegrationSettingsData::VISITS_METRIC_VISITS,
                'search_engines_all' => true,
            ],
            YandexMetrikaReportsSync::VISITS_SEARCH_ENGINES,
            Carbon::parse('2026-09-01'),
            Carbon::parse('2026-09-02'),
        );
    }
}
