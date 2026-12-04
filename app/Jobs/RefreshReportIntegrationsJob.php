<?php

namespace App\Jobs;

use App\Services\IntegrationSync\IntegrationManualRefreshNotifier;
use App\Services\IntegrationSync\IntegrationManualRefreshProgress;
use App\Services\IntegrationSync\IntegrationManualRefreshTimestamp;
use App\Services\IntegrationSync\IntegrationMetricsRefreshService;
use App\Services\Statistics\StatisticsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class RefreshReportIntegrationsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    /** Сколько дополнительных проходов после обрыва по времени (первый проход + это число). */
    public const MAX_CONTINUATION_ATTEMPTS = 3;

    /** Число уже сделанных продолжений после обрыва по времени. */
    public int $continuationAttempt = 0;

    /**
     * Collectors, которые в этом запуске уже успешно отработали.
     *
     * @var list<string>
     */
    public array $completedCollectorKeys = [];

    /**
     * @param  list<string>  $completedCollectorKeys
     */
    public function __construct(
        public int $userId,
        public int $agencyId,
        public string $product,
        public int $projectId,
        public int $projectIndex,
        public string $periodFrom,
        public string $periodTo,
        public bool $includeVat,
        public bool $withDirectBudget,
        public bool $recalculateBonuses,
        public string $runId,
        int $continuationAttempt = 0,
        array $completedCollectorKeys = [],
    ) {
        $this->continuationAttempt = $continuationAttempt;
        $this->completedCollectorKeys = array_values(array_map(
            static fn ($key): string => (string) $key,
            $completedCollectorKeys,
        ));
    }

    public function handle(
        IntegrationMetricsRefreshService $metricsRefreshService,
        IntegrationManualRefreshProgress $progress,
        IntegrationManualRefreshTimestamp $timestamps,
        IntegrationManualRefreshNotifier $notifier,
        StatisticsService $statisticsService,
    ): void {
        $this->ensureLegacyQueueDefaults();

        $state = $progress->get($this->agencyId);

        if ($state === null
            || ($state['run_id'] ?? null) !== $this->runId
            || ($state['status'] ?? null) !== IntegrationManualRefreshProgress::STATUS_RUNNING
        ) {
            return;
        }

        $stillPending = collect($state['pending'] ?? [])
            ->contains(fn (array $item): bool => (int) ($item['id'] ?? 0) === $this->projectId);

        if (! $stillPending) {
            return;
        }

        $jobDeadline = Carbon::now()->addSeconds(max(1, $this->timeout - 60));
        $skipCollectorKeys = array_values(array_map(
            static fn ($key): string => (string) $key,
            $this->completedCollectorKeys,
        ));
        $completedCollectorKeys = $skipCollectorKeys;

        try {
            $outcome = $metricsRefreshService->refreshSingleProject(
                $this->agencyId,
                $this->projectId,
                $this->projectIndex,
                Carbon::parse($this->periodFrom)->startOfDay(),
                Carbon::parse($this->periodTo)->startOfDay(),
                $this->withDirectBudget,
                $jobDeadline,
                $skipCollectorKeys,
                $completedCollectorKeys,
            );
        } catch (Throwable $e) {
            Log::warning('Manual refresh job failed', [
                'project_id' => $this->projectId,
                'agency_id' => $this->agencyId,
                'product' => $this->product,
                'message' => $e->getMessage(),
            ]);
            $outcome = 'failed';
        }

        if ($outcome === 'continue') {
            if ($this->continuationAttempt < self::MAX_CONTINUATION_ATTEMPTS) {
                Log::info('Manual refresh continues after time budget', [
                    'project_id' => $this->projectId,
                    'agency_id' => $this->agencyId,
                    'run_id' => $this->runId,
                    'continuation_attempt' => $this->continuationAttempt + 1,
                    'completed_collectors' => $completedCollectorKeys,
                ]);

                self::dispatch(
                    userId: $this->userId,
                    agencyId: $this->agencyId,
                    product: $this->product,
                    projectId: $this->projectId,
                    projectIndex: $this->projectIndex,
                    periodFrom: $this->periodFrom,
                    periodTo: $this->periodTo,
                    includeVat: $this->includeVat,
                    withDirectBudget: $this->withDirectBudget,
                    recalculateBonuses: $this->recalculateBonuses,
                    runId: $this->runId,
                    continuationAttempt: $this->continuationAttempt + 1,
                    completedCollectorKeys: $completedCollectorKeys,
                );

                return;
            }

            Log::warning('Manual refresh exhausted continuation attempts', [
                'project_id' => $this->projectId,
                'agency_id' => $this->agencyId,
                'run_id' => $this->runId,
                'continuation_attempt' => $this->continuationAttempt,
            ]);
            $outcome = 'failed';
        }

        $after = $progress->markProjectFinished(
            $this->agencyId,
            $this->projectId,
            $outcome,
        );

        if ($after === null) {
            return;
        }

        if (($after['pending'] ?? []) !== []) {
            return;
        }

        $this->finalizeRun(
            $progress,
            $timestamps,
            $notifier,
            $statisticsService,
            $after,
        );
    }

    public function failed(?Throwable $e): void
    {
        Log::warning('Manual refresh job permanently failed', [
            'project_id' => $this->projectId,
            'agency_id' => $this->agencyId,
            'product' => $this->product,
            'run_id' => $this->runId,
            'message' => $e?->getMessage(),
        ]);

        $progress = app(IntegrationManualRefreshProgress::class);
        $state = $progress->get($this->agencyId);

        if ($state === null
            || ($state['run_id'] ?? null) !== $this->runId
            || ($state['status'] ?? null) !== IntegrationManualRefreshProgress::STATUS_RUNNING
        ) {
            return;
        }

        $after = $progress->markProjectFinished(
            $this->agencyId,
            $this->projectId,
            'failed',
        );

        if ($after === null) {
            return;
        }

        if (($after['pending'] ?? []) !== []) {
            return;
        }

        $this->finalizeRun(
            $progress,
            app(IntegrationManualRefreshTimestamp::class),
            app(IntegrationManualRefreshNotifier::class),
            app(StatisticsService::class),
            $after,
        );
    }

    /**
     * Старые задания в очереди могли быть сериализованы без новых полей.
     */
    private function ensureLegacyQueueDefaults(): void
    {
        if (! isset($this->continuationAttempt)) {
            $this->continuationAttempt = 0;
        }

        if (! isset($this->completedCollectorKeys)) {
            $this->completedCollectorKeys = [];
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function finalizeRun(
        IntegrationManualRefreshProgress $progress,
        IntegrationManualRefreshTimestamp $timestamps,
        IntegrationManualRefreshNotifier $notifier,
        StatisticsService $statisticsService,
        array $state,
    ): void {
        if ($this->recalculateBonuses && $this->product === 'statistics') {
            $from = Carbon::parse($this->periodFrom)->startOfMonth()->startOfDay();
            $to = Carbon::parse($this->periodTo)->startOfMonth()->startOfDay();

            if ($from->equalTo($to)) {
                $progress->setCurrentStep(
                    $this->agencyId,
                    $this->projectId,
                    'bonuses',
                    (int) ($state['total'] ?? $this->projectIndex),
                );

                $allIds = array_values(array_map(
                    static fn ($id): int => (int) $id,
                    $state['updated_ids'] ?? [],
                ));

                if ($allIds !== []) {
                    $statisticsService->recalculateMonthlyBonuses(
                        $allIds,
                        $from,
                        $this->includeVat,
                    );
                }
            }
        }

        $progress->markDone($this->agencyId);
        $timestamps->record($this->agencyId);

        $notifier->notifyAgency(
            agencyId: $this->agencyId,
            fallbackUserId: $this->userId,
            startedProduct: $this->product,
            runId: $this->runId,
            updated: (int) ($state['updated'] ?? 0),
            failed: (int) ($state['failed'] ?? 0),
            skipped: (int) ($state['skipped'] ?? 0),
        );
    }
}
