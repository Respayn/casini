<?php

namespace App\Repositories;

use App\Enums\YandexSearchApiDeferredOrderStatus;
use App\Models\YandexSearchApiDeferredOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class YandexSearchApiDeferredOrderRepository
{
    public function findForTaskDate(int $serpTaskId, string $checkDate): ?YandexSearchApiDeferredOrder
    {
        return YandexSearchApiDeferredOrder::query()
            ->where('serp_task_id', $serpTaskId)
            ->whereDate('check_date', $checkDate)
            ->first();
    }

    /**
     * @param  list<int>  $serpTaskIds
     * @return Collection<int, YandexSearchApiDeferredOrder>
     */
    public function forTasksOnDate(array $serpTaskIds, string $checkDate): Collection
    {
        if ($serpTaskIds === []) {
            return collect();
        }

        return YandexSearchApiDeferredOrder::query()
            ->whereIn('serp_task_id', $serpTaskIds)
            ->whereDate('check_date', $checkDate)
            ->get()
            ->keyBy(fn (YandexSearchApiDeferredOrder $order) => (int) $order->serp_task_id);
    }

    public function createOrdered(
        int $projectId,
        int $serpTaskId,
        string $checkDate,
        string $operationId,
        ?Carbon $orderedAt = null,
    ): YandexSearchApiDeferredOrder {
        return YandexSearchApiDeferredOrder::query()->create([
            'project_id' => $projectId,
            'serp_task_id' => $serpTaskId,
            'check_date' => $checkDate,
            'operation_id' => $operationId,
            'status' => YandexSearchApiDeferredOrderStatus::Ordered,
            'ordered_at' => $orderedAt ?? now(),
            'completed_at' => null,
            'last_error' => null,
        ]);
    }

    public function markDone(YandexSearchApiDeferredOrder $order): void
    {
        $order->update([
            'status' => YandexSearchApiDeferredOrderStatus::Done,
            'completed_at' => now(),
            'last_error' => null,
        ]);
    }

    public function markFailed(YandexSearchApiDeferredOrder $order, string $error): void
    {
        $order->update([
            'status' => YandexSearchApiDeferredOrderStatus::Failed,
            'completed_at' => now(),
            'last_error' => $error,
        ]);
    }

    public function resetForReorder(YandexSearchApiDeferredOrder $order): void
    {
        $order->delete();
    }

    /**
     * @return Collection<int, YandexSearchApiDeferredOrder>
     */
    public function orderedForProjectDate(int $projectId, string $checkDate): Collection
    {
        return YandexSearchApiDeferredOrder::query()
            ->where('project_id', $projectId)
            ->whereDate('check_date', $checkDate)
            ->where('status', YandexSearchApiDeferredOrderStatus::Ordered)
            ->orderBy('id')
            ->get();
    }
}
