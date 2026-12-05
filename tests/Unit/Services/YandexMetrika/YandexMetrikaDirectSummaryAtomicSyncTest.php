<?php

namespace Tests\Unit\Services\YandexMetrika;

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
        $repository->expects($this->never())->method('deleteGoalDirectCampaignsInMonths');
        $repository->expects($this->never())->method('upsertGoalDirectCampaigns');

        $sync = new YandexMetrikaReportsSync(
            $metrikaService,
            $repository,
            $this->createStub(IntegrationRepository::class),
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
            ->with(11, '2026-09-01', '2026-09-30');
        $repository->expects($this->once())
            ->method('upsertGoalDirectSummary')
            ->with(11, []);
        $repository->expects($this->once())
            ->method('deleteGoalDirectCampaignsInMonths')
            ->with(11, '2026-09-01', '2026-09-01');
        $repository->expects($this->once())
            ->method('upsertGoalDirectCampaigns')
            ->with(11, []);

        DB::shouldReceive('transaction')
            ->once()
            ->andReturnUsing(static fn (callable $callback) => $callback());

        $coverage = \Mockery::mock(\Illuminate\Database\Query\Builder::class);
        $coverage->shouldReceive('insertOrIgnore')->once()->with(\Mockery::on(fn (array $rows) => count($rows) === 30));
        DB::shouldReceive('table')->once()->with('yandex_metrika_goal_coverage')->andReturn($coverage);

        $settings = [
            'goals' => [101],
            'goals_metric' => 'target_visits',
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
            11,
            $settings,
            YandexMetrikaReportsSync::GOALS_DIRECT_SUMMARY,
            Carbon::parse('2026-09-01'),
            Carbon::parse('2026-09-30'),
        );
    }
}
