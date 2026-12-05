<?php

namespace Tests\Unit\Services\YandexMetrika;

use App\Repositories\AgencyRepository;
use App\Repositories\IntegrationRepository;
use App\Services\IntegrationSync\YandexMetrikaSyncPeriod;
use App\Services\YandexMetrika\YandexMetrikaReportsSync;
use App\Services\YandexMetrikaService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Src\Domain\YandexMetrika\YandexMetrikaRepositoryInterface;
use Tests\TestCase;

class YandexMetrikaDirectSummaryAtomicSyncTest extends TestCase
{
    public function test_api_error_before_write_does_not_delete_summary(): void
    {
        $metrikaService = $this->createMock(YandexMetrikaService::class);
        $metrikaService->expects($this->once())->method('setupClientFromSettings');
        $metrikaService->expects($this->once())
            ->method('fetchDirectSummaryGoalsStats')
            ->willThrowException(new \Exception('Метрика недоступна'));
        $metrikaService->expects($this->never())->method('fetchDirectSummaryGoalsByCampaignStats');

        $repository = $this->createMock(YandexMetrikaRepositoryInterface::class);
        $repository->expects($this->never())->method('deleteGoalDirectSummaryInRange');
        $repository->expects($this->never())->method('upsertGoalDirectSummary');
        $repository->expects($this->never())->method('upsertGoalDirectCampaigns');

        $agencyRepository = $this->createMock(AgencyRepository::class);
        $agencyRepository->method('getProjectTimeZone')->willReturn(null);

        $sync = new YandexMetrikaReportsSync(
            $metrikaService,
            $repository,
            $this->createStub(IntegrationRepository::class),
            $agencyRepository,
            new YandexMetrikaSyncPeriod,
        );

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Метрика недоступна');

        $sync->syncReport(
            11,
            [
                'goals' => [101],
                'goals_metric' => 'target_visits',
            ],
            YandexMetrikaReportsSync::GOALS_DIRECT_SUMMARY,
            Carbon::parse('2026-09-01'),
            Carbon::parse('2026-09-02'),
        );
    }

    public function test_empty_success_replaces_period_after_both_fetches(): void
    {
        $metrikaService = $this->createMock(YandexMetrikaService::class);
        $metrikaService->expects($this->once())->method('setupClientFromSettings');
        $metrikaService->expects($this->once())
            ->method('fetchDirectSummaryGoalsStats')
            ->willReturn([]);
        $metrikaService->expects($this->once())
            ->method('fetchDirectSummaryGoalsByCampaignStats')
            ->willReturn([]);

        $repository = $this->createMock(YandexMetrikaRepositoryInterface::class);
        $repository->expects($this->once())
            ->method('deleteGoalDirectSummaryInRange')
            ->with(11, '2026-09-01', '2026-09-02');
        $repository->expects($this->once())
            ->method('upsertGoalDirectSummary')
            ->with(11, []);
        $repository->expects($this->once())
            ->method('upsertGoalDirectCampaigns')
            ->with(11, []);

        $agencyRepository = $this->createMock(AgencyRepository::class);
        $agencyRepository->method('getProjectTimeZone')->willReturn(null);

        DB::shouldReceive('transaction')
            ->once()
            ->andReturnUsing(static fn (callable $callback) => $callback());

        $sync = new YandexMetrikaReportsSync(
            $metrikaService,
            $repository,
            $this->createStub(IntegrationRepository::class),
            $agencyRepository,
            new YandexMetrikaSyncPeriod,
        );

        $sync->syncReport(
            11,
            [
                'goals' => [101],
                'goals_metric' => 'target_visits',
            ],
            YandexMetrikaReportsSync::GOALS_DIRECT_SUMMARY,
            Carbon::parse('2026-09-01'),
            Carbon::parse('2026-09-02'),
        );
    }
}
