<?php

namespace Tests\Unit\Services\YandexMetrika;

use App\Data\IntegrationSettings\YandexMetrikaIntegrationSettingsData;
use App\Repositories\IntegrationRepository;
use App\Services\IntegrationSync\YandexMetrikaSyncPeriod;
use App\Services\YandexMetrika\YandexMetrikaReportsSync;
use App\Services\YandexMetrikaService;
use Illuminate\Support\Carbon;
use Src\Domain\YandexMetrika\YandexMetrikaRepositoryInterface;
use Tests\TestCase;

class YandexMetrikaSearchVisitsMetricSyncTest extends TestCase
{
    public function test_legacy_users_setting_collects_visits(): void
    {
        $metrikaService = $this->createMock(YandexMetrikaService::class);
        $metrikaService->expects($this->once())->method('setupClientFromSettings');
        $metrikaService->expects($this->once())
            ->method('fetchSearchEnginesVisitsStats')
            ->with($this->anything(), $this->anything(), YandexMetrikaIntegrationSettingsData::VISITS_METRIC_VISITS)
            ->willReturn([
                ['search_engine' => 'yandex', 'search_engine_label' => 'Яндекс', 'month' => '2026-09-01', 'value' => 5],
                ['search_engine' => 'yandex', 'search_engine_label' => 'Яндекс', 'month' => '2026-09-03', 'value' => 10],
            ]);

        $repository = $this->createMock(YandexMetrikaRepositoryInterface::class);
        $repository->expects($this->once())->method('zeroSearchEnginesVisitsInRange');
        $repository->expects($this->exactly(2))->method('upsertSearchEnginesVisits');

        $settings = [
            'visits_metric' => YandexMetrikaIntegrationSettingsData::VISITS_METRIC_USERS,
            'search_engines_all' => true,
        ];
        $integrations = $this->createPartialMock(IntegrationRepository::class, ['findEnabledProjectIntegration']);
        $integrations->method('findEnabledProjectIntegration')->willReturn(new \App\Models\IntegrationProject(['settings' => $settings]));

        $sync = new YandexMetrikaReportsSync(
            $metrikaService,
            $repository,
            $integrations,
            new YandexMetrikaSyncPeriod,
        );

        $sync->syncReport(
            22,
            $settings,
            YandexMetrikaReportsSync::VISITS_SEARCH_ENGINES,
            Carbon::parse('2026-09-01'),
            Carbon::parse('2026-09-02'),
        );
    }
}
