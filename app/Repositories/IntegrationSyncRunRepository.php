<?php

namespace App\Repositories;

use App\Enums\IntegrationSyncItemStatus;
use App\Enums\IntegrationSyncRunStatus;
use App\Models\IntegrationSyncItem;
use App\Models\IntegrationSyncRun;
use App\Services\IntegrationSync\Collectors\YandexSearchApiDailyPositionsCollector;
use Illuminate\Support\Collection;

class IntegrationSyncRunRepository
{
    /**
     * Блокирует ручное обновление, только если ещё идут «обычные» collectors.
     * Ожидание ночных отложенных заказов Search API само по себе кнопку не держит.
     */
    public function hasRunning(): bool
    {
        return IntegrationSyncItem::query()
            ->whereIn('status', [
                IntegrationSyncItemStatus::Pending->value,
                IntegrationSyncItemStatus::Processing->value,
            ])
            ->where('collector', '!=', YandexSearchApiDailyPositionsCollector::KEY)
            ->whereHas('run', static function ($query): void {
                $query->where('status', IntegrationSyncRunStatus::Running);
            })
            ->exists();
    }

    public function latestRunning(): ?IntegrationSyncRun
    {
        return IntegrationSyncRun::query()
            ->where('status', IntegrationSyncRunStatus::Running)
            ->whereHas('items', static function ($query): void {
                $query->whereIn('status', [
                    IntegrationSyncItemStatus::Pending->value,
                    IntegrationSyncItemStatus::Processing->value,
                ])->where('collector', '!=', YandexSearchApiDailyPositionsCollector::KEY);
            })
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return Collection<int, IntegrationSyncItem>
     */
    public function itemsForRunOrdered(int $runId): Collection
    {
        return IntegrationSyncItem::query()
            ->where('run_id', $runId)
            ->with(['project:id,name'])
            ->orderBy('position')
            ->get();
    }
}
