<?php

namespace Tests\Unit\Jobs;

use App\Jobs\RefreshReportIntegrationsJob;
use App\Services\IntegrationSync\IntegrationManualRefreshNotifier;
use App\Services\IntegrationSync\IntegrationManualRefreshProgress;
use App\Services\IntegrationSync\IntegrationManualRefreshTimestamp;
use App\Services\IntegrationSync\IntegrationMetricsRefreshService;
use App\Services\Statistics\StatisticsService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Mockery;
use ReflectionClass;
use Tests\TestCase;

class RefreshReportIntegrationsJobContinueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_handle_redispatches_on_continue_within_limit(): void
    {
        Bus::fake();

        $progress = app(IntegrationManualRefreshProgress::class);
        $state = $progress->start(11, 'channels', [
            ['id' => 40, 'label' => 'example.ru', 'group' => null],
        ], '2026-12-01', '2026-12-01', false);

        $metrics = Mockery::mock(IntegrationMetricsRefreshService::class);
        $metrics->shouldReceive('refreshSingleProject')
            ->once()
            ->andReturnUsing(function (
                int $agencyId,
                int $projectId,
                int $projectIndex,
                $periodFrom,
                $periodTo,
                bool $withDirectBudget,
                $jobDeadline = null,
                array $skipCollectorKeys = [],
                ?array &$completedCollectorKeys = null,
            ) {
                $completedCollectorKeys = ['yandex_direct_daily_spend'];

                return 'continue';
            });
        $this->app->instance(IntegrationMetricsRefreshService::class, $metrics);

        $this->app->instance(
            IntegrationManualRefreshTimestamp::class,
            Mockery::mock(IntegrationManualRefreshTimestamp::class)
        );
        $this->app->instance(
            IntegrationManualRefreshNotifier::class,
            Mockery::mock(IntegrationManualRefreshNotifier::class)
        );
        $this->app->instance(
            StatisticsService::class,
            Mockery::mock(StatisticsService::class)
        );

        $job = new RefreshReportIntegrationsJob(
            userId: 1,
            agencyId: 11,
            product: 'channels',
            projectId: 40,
            projectIndex: 1,
            periodFrom: '2026-12-01',
            periodTo: '2026-12-01',
            includeVat: false,
            withDirectBudget: false,
            recalculateBonuses: false,
            runId: $state['run_id'],
        );

        $job->handle(
            $metrics,
            $progress,
            app(IntegrationManualRefreshTimestamp::class),
            app(IntegrationManualRefreshNotifier::class),
            app(StatisticsService::class),
        );

        Bus::assertDispatched(RefreshReportIntegrationsJob::class, function (RefreshReportIntegrationsJob $next): bool {
            return $next->projectId === 40
                && $next->continuationAttempt === 1
                && $next->completedCollectorKeys === ['yandex_direct_daily_spend'];
        });

        $after = $progress->get(11);
        $this->assertNotNull($after);
        $this->assertSame(IntegrationManualRefreshProgress::STATUS_RUNNING, $after['status']);
        $this->assertCount(1, $after['pending'] ?? []);
        $this->assertSame(0, $after['failed'] ?? 0);
    }

    public function test_handle_marks_failed_when_continuation_limit_exhausted(): void
    {
        Bus::fake();

        $progress = app(IntegrationManualRefreshProgress::class);
        $state = $progress->start(12, 'channels', [
            ['id' => 41, 'label' => 'example.ru', 'group' => null],
        ], '2026-12-01', '2026-12-01', false);

        $metrics = Mockery::mock(IntegrationMetricsRefreshService::class);
        $metrics->shouldReceive('refreshSingleProject')
            ->once()
            ->andReturn('continue');
        $this->app->instance(IntegrationMetricsRefreshService::class, $metrics);

        $this->app->instance(
            IntegrationManualRefreshTimestamp::class,
            Mockery::mock(IntegrationManualRefreshTimestamp::class, function ($mock) {
                $mock->shouldReceive('record')->once()->with(12);
            })
        );
        $this->app->instance(
            IntegrationManualRefreshNotifier::class,
            Mockery::mock(IntegrationManualRefreshNotifier::class, function ($mock) {
                $mock->shouldReceive('notifyAgency')->once();
            })
        );
        $this->app->instance(
            StatisticsService::class,
            Mockery::mock(StatisticsService::class)
        );

        $job = new RefreshReportIntegrationsJob(
            userId: 1,
            agencyId: 12,
            product: 'channels',
            projectId: 41,
            projectIndex: 1,
            periodFrom: '2026-12-01',
            periodTo: '2026-12-01',
            includeVat: false,
            withDirectBudget: false,
            recalculateBonuses: false,
            runId: $state['run_id'],
            continuationAttempt: RefreshReportIntegrationsJob::MAX_CONTINUATION_ATTEMPTS,
        );

        $job->handle(
            $metrics,
            $progress,
            app(IntegrationManualRefreshTimestamp::class),
            app(IntegrationManualRefreshNotifier::class),
            app(StatisticsService::class),
        );

        Bus::assertNotDispatched(RefreshReportIntegrationsJob::class);

        $after = $progress->get(12);
        $this->assertNotNull($after);
        $this->assertSame(IntegrationManualRefreshProgress::STATUS_DONE, $after['status']);
        $this->assertSame(1, $after['failed']);
    }

    public function test_handle_accepts_job_serialized_without_continuation_fields(): void
    {
        $progress = app(IntegrationManualRefreshProgress::class);
        $state = $progress->start(13, 'channels', [
            ['id' => 42, 'label' => 'example.ru', 'group' => null],
        ], '2026-12-01', '2026-12-01', false);

        $metrics = Mockery::mock(IntegrationMetricsRefreshService::class);
        $metrics->shouldReceive('refreshSingleProject')
            ->once()
            ->withArgs(function (
                int $agencyId,
                int $projectId,
                int $projectIndex,
                $periodFrom,
                $periodTo,
                bool $withDirectBudget,
                $jobDeadline = null,
                array $skipCollectorKeys = [],
                ?array &$completedCollectorKeys = null,
            ) {
                return $skipCollectorKeys === [] && $agencyId === 13 && $projectId === 42;
            })
            ->andReturn('updated');
        $this->app->instance(IntegrationMetricsRefreshService::class, $metrics);

        $this->app->instance(
            IntegrationManualRefreshTimestamp::class,
            Mockery::mock(IntegrationManualRefreshTimestamp::class, function ($mock) {
                $mock->shouldReceive('record')->once()->with(13);
            })
        );
        $this->app->instance(
            IntegrationManualRefreshNotifier::class,
            Mockery::mock(IntegrationManualRefreshNotifier::class, function ($mock) {
                $mock->shouldReceive('notifyAgency')->once();
            })
        );
        $this->app->instance(
            StatisticsService::class,
            Mockery::mock(StatisticsService::class)
        );

        $job = new RefreshReportIntegrationsJob(
            userId: 1,
            agencyId: 13,
            product: 'channels',
            projectId: 42,
            projectIndex: 1,
            periodFrom: '2026-12-01',
            periodTo: '2026-12-01',
            includeVat: false,
            withDirectBudget: false,
            recalculateBonuses: false,
            runId: $state['run_id'],
        );

        $payload = $job->__serialize();
        unset($payload['continuationAttempt'], $payload['completedCollectorKeys']);

        $restored = (new ReflectionClass(RefreshReportIntegrationsJob::class))
            ->newInstanceWithoutConstructor();
        $restored->__unserialize($payload);

        $restored->handle(
            $metrics,
            $progress,
            app(IntegrationManualRefreshTimestamp::class),
            app(IntegrationManualRefreshNotifier::class),
            app(StatisticsService::class),
        );

        $after = $progress->get(13);
        $this->assertNotNull($after);
        $this->assertSame(IntegrationManualRefreshProgress::STATUS_DONE, $after['status']);
        $this->assertSame(1, $after['updated']);
    }
}
