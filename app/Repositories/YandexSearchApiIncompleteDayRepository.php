<?php

namespace App\Repositories;

use App\Models\YandexSearchApiIncompleteDay;

class YandexSearchApiIncompleteDayRepository
{
    public function mark(int $projectId, string $date): void
    {
        YandexSearchApiIncompleteDay::query()->updateOrCreate(
            [
                'project_id' => $projectId,
                'date' => $date,
            ],
            [],
        );
    }

    public function clear(int $projectId, string $date): void
    {
        YandexSearchApiIncompleteDay::query()
            ->where('project_id', $projectId)
            ->whereDate('date', $date)
            ->delete();
    }

    public function isIncomplete(int $projectId, string $date): bool
    {
        return YandexSearchApiIncompleteDay::query()
            ->where('project_id', $projectId)
            ->whereDate('date', $date)
            ->exists();
    }
}
