<?php

namespace App\Jobs;

use App\Data\IntegrationSync\IntegrationSyncCollectContext;
use App\Data\IntegrationSync\IntegrationSyncResult;
use App\Enums\IntegrationSyncItemStatus;
use App\Enums\IntegrationSyncRunStatus;
use App\Events\Notifications\IntegrationSyncFailed;
use App\Models\IntegrationSyncItem;
use App\Models\IntegrationSyncRun;
use App\Services\IntegrationSync\IntegrationSyncDispatcher;
use App\Services\IntegrationSync\IntegrationSyncIssueStatus;
use App\Support\SafeLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessIntegrationSyncItem implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Retries управляем в integration_sync_items; job не должен сам ретраиться бесконечно.
     */
    public int $tries = 1;

    public int $timeout = 600;

    /**
     * Пока job в очереди или на delay - второй с тем же item не ставим.
     * UntilProcessing: замок сбрасывается в начале handle, чтобы defer/requeue могли поставить следующий.
     */
    public int $uniqueFor = 43200;

    public function __construct(
        public int $itemId,
    ) {}

    public function uniqueId(): string
    {
        return 'integration-sync-item:'.$this->itemId;
    }

    public function handle(
        IntegrationSyncDispatcher $dispatcher,
        IntegrationSyncIssueStatus $syncIssueStatus,
    ): void {
        $item = IntegrationSyncItem::query()->find($this->itemId);

        if ($item === null) {
            return;
        }

        if ($item->status === IntegrationSyncItemStatus::Done
            || $item->status === IntegrationSyncItemStatus::Failed
        ) {
            $this->maybeFinishRun($item->run_id);

            return;
        }

        // Атомарный захват: два воркера не должны одновременно слать searchAsync.
        $claimed = IntegrationSyncItem::query()
            ->whereKey($this->itemId)
            ->where('status', IntegrationSyncItemStatus::Pending)
            ->update([
                'status' => IntegrationSyncItemStatus::Processing,
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            return;
        }

        $item->refresh();

        $collector = $dispatcher->collector($item->collector);

        if ($collector === null) {
            $this->markFailedAndNotify($item, 'Unknown collector: '.$item->collector, $syncIssueStatus);
            $this->maybeFinishRun($item->run_id);

            return;
        }

        $run = $item->run;

        $jobDeadline = now()->addSeconds(max(1, $this->timeout - 60));

        try {
            $result = $collector->collect(new IntegrationSyncCollectContext(
                projectId: (int) $item->project_id,
                targetDate: $run->target_date->copy(),
                jobDeadline: $jobDeadline,
            ));
        } catch (Throwable $e) {
            $message = SafeLogger::publicMessage($e);
            SafeLogger::warning('Integration sync: collect threw', [
                'item_id' => $item->id,
                'project_id' => $item->project_id,
                'collector' => $item->collector,
                'message' => $message,
            ]);

            $result = IntegrationSyncResult::failure(
                filled($message) ? $message : 'Ошибка съёма данных',
                requeue: false,
            );
        }

        if ($result->ok) {
            $item->update([
                'status' => IntegrationSyncItemStatus::Done,
                'last_error' => null,
            ]);
            $syncIssueStatus->recordSuccess((int) $item->project_id, (string) $item->collector);
            $this->maybeFinishRun($item->run_id);

            return;
        }

        if ($result->deferRetry) {
            $this->deferWithoutBurningAttempt($item, $result->error, $result->deferSeconds);

            return;
        }

        $shouldRequeue = $result->requeue
            && $item->attempts < IntegrationSyncDispatcher::MAX_ATTEMPTS;

        if ($shouldRequeue) {
            $this->requeueToEnd($item, $result->error);
            ProcessIntegrationSyncItem::dispatch($item->id);

            return;
        }

        $this->markFailedAndNotify($item, $result->error, $syncIssueStatus);
        $this->maybeFinishRun($item->run_id);
    }

    public function failed(?Throwable $e): void
    {
        $item = IntegrationSyncItem::query()->find($this->itemId);

        if ($item === null) {
            return;
        }

        if ($item->status === IntegrationSyncItemStatus::Done
            || $item->status === IntegrationSyncItemStatus::Failed
        ) {
            $this->maybeFinishRun($item->run_id);

            return;
        }

        $this->markFailedAndNotify(
            $item,
            filled($e?->getMessage()) ? SafeLogger::publicMessage($e) : 'Ошибка съёма данных',
            app(IntegrationSyncIssueStatus::class),
        );
        $this->maybeFinishRun($item->run_id);
    }

    private function markFailedAndNotify(
        IntegrationSyncItem $item,
        ?string $error,
        IntegrationSyncIssueStatus $syncIssueStatus,
    ): void {
        $message = filled($error) ? $error : 'Ошибка съёма данных';

        $item->update([
            'status' => IntegrationSyncItemStatus::Failed,
            'last_error' => $message,
        ]);

        $syncIssueStatus->recordFailure(
            (int) $item->project_id,
            (string) $item->collector,
            $message,
        );

        event(new IntegrationSyncFailed(
            projectId: (int) $item->project_id,
            error: $message,
            collector: (string) $item->collector,
        ));
    }

    private function deferWithoutBurningAttempt(
        IntegrationSyncItem $item,
        ?string $error,
        int $deferSeconds,
    ): void {
        $item->update([
            'status' => IntegrationSyncItemStatus::Pending,
            'attempts' => max(0, (int) $item->attempts - 1),
            'last_error' => $error,
        ]);

        SafeLogger::info('Integration sync item deferred', [
            'item_id' => $item->id,
            'project_id' => $item->project_id,
            'defer_seconds' => $deferSeconds,
            'attempts' => $item->fresh()->attempts,
        ]);

        ProcessIntegrationSyncItem::dispatch($item->id)
            ->delay(now()->addSeconds(max(30, $deferSeconds)));
    }

    private function requeueToEnd(IntegrationSyncItem $item, ?string $error): void
    {
        DB::transaction(function () use ($item, $error) {
            $maxPosition = (int) IntegrationSyncItem::query()
                ->where('run_id', $item->run_id)
                ->max('position');

            $item->update([
                'status' => IntegrationSyncItemStatus::Pending,
                'position' => $maxPosition + 1,
                'last_error' => $error,
            ]);
        });

        SafeLogger::info('Integration sync item requeued', [
            'item_id' => $item->id,
            'project_id' => $item->project_id,
            'attempts' => $item->fresh()->attempts,
        ]);
    }

    private function maybeFinishRun(int $runId): void
    {
        $hasOpen = IntegrationSyncItem::query()
            ->where('run_id', $runId)
            ->whereIn('status', [
                IntegrationSyncItemStatus::Pending->value,
                IntegrationSyncItemStatus::Processing->value,
            ])
            ->exists();

        if ($hasOpen) {
            return;
        }

        $hasFailed = IntegrationSyncItem::query()
            ->where('run_id', $runId)
            ->where('status', IntegrationSyncItemStatus::Failed)
            ->exists();

        IntegrationSyncRun::query()->whereKey($runId)->update([
            'status' => $hasFailed
                ? IntegrationSyncRunStatus::Failed
                : IntegrationSyncRunStatus::Completed,
            'finished_at' => now(),
        ]);
    }
}
