<?php

namespace App\Services\IntegrationSync\Collectors;

use App\Contracts\IntegrationSyncCollector;
use App\Data\IntegrationSync\IntegrationSyncCollectContext;
use App\Data\IntegrationSync\IntegrationSyncResult;
use App\Models\Project;
use App\Models\SerpPosition;
use App\Models\SerpTask;
use App\Models\YandexSearchApiDailyTopPercent;
use App\Repositories\AgencyRepository;
use App\Services\IntegrationSync\IntegrationProjectCredentials;
use App\Services\YandexSearchApi\YandexSearchApiCollectInterrupted;
use App\Services\YandexSearchApi\YandexSearchApiSerpSyncService;
use App\Services\YandexSearchApiService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class YandexSearchApiDailyPositionsCollector implements IntegrationSyncCollector
{
    public const KEY = 'yandex_search_api_daily_positions';

    public const INTEGRATION_CODE = 'yandex_search_api';

    private const CURSOR_CACHE_PREFIX = 'yandex_search_api.collect_cursor';

    private const DAY_DONE_CACHE_PREFIX = 'yandex_search_api.day_done';

    public function __construct(
        private readonly IntegrationProjectCredentials $credentials,
        private readonly YandexSearchApiService $searchApiService,
        private readonly YandexSearchApiSerpSyncService $serpSyncService,
        private readonly AgencyRepository $agencyRepository,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function integrationCode(): string
    {
        return self::INTEGRATION_CODE;
    }

    public function supportsProject(int $projectId): bool
    {
        if (! Project::query()->whereKey($projectId)->where('is_active', true)->exists()) {
            return false;
        }

        if (! $this->searchApiService->hasPlatformCredentials()) {
            return false;
        }

        $settings = $this->credentials->yandexSearchApi($projectId);

        return $settings !== null;
    }

    public function collect(IntegrationSyncCollectContext $context): IntegrationSyncResult
    {
        return $this->collectRange(
            $context->projectId,
            $context->targetDate->copy()->startOfDay(),
            $context->targetDate->copy()->startOfDay(),
        );
    }

    public function collectRange(int $projectId, Carbon $from, Carbon $to): IntegrationSyncResult
    {
        $settings = $this->credentials->yandexSearchApi($projectId);

        if ($settings === null) {
            return IntegrationSyncResult::failure(
                'Нет настроенной интеграции Yandex Search API',
                requeue: false,
            );
        }

        if (! $this->searchApiService->hasPlatformCredentials()) {
            return IntegrationSyncResult::failure(
                'Yandex Search API не настроен на сервере',
                requeue: false,
            );
        }

        $project = Project::query()->find($projectId);
        if ($project === null) {
            return IntegrationSyncResult::failure('Клиенто-проект не найден', requeue: false);
        }

        $domain = trim((string) ($project->domain ?? ''));
        if ($domain === '') {
            return IntegrationSyncResult::failure(
                'У клиенто-проекта не заполнен домен',
                requeue: false,
            );
        }

        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();

        try {
            $taskIds = $this->serpSyncService->syncFromSettings(
                $projectId,
                $settings['regions']
            );
        } catch (\Throwable $e) {
            return IntegrationSyncResult::failure(
                'Не удалось синхронизировать фразы Search API: '.$e->getMessage(),
                requeue: false,
            );
        }

        if ($taskIds === []) {
            return IntegrationSyncResult::failure(
                'Нет активных фраз для съёма Search API',
                requeue: false,
            );
        }

        $timezone = $this->agencyRepository->getPrimaryTimeZone();
        $todayLocal = Carbon::now($timezone)->startOfDay();
        $yesterdayLocal = $todayLocal->copy()->subDay();
        $maxPhrases = (int) config('services.yandex_search_api.max_phrases_per_run', 200);
        $deadline = $this->resolveDeadline();
        $dateKeys = [];

        try {
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $dateKey = $day->toDateString();
                $dateKeys[] = $dateKey;
                $canFetchApi = $day->copy()->startOfDay()->gte($yesterdayLocal);

                if ($canFetchApi && ! $this->isDayDone($projectId, $dateKey)) {
                    $this->fetchPositionsForDay(
                        $projectId,
                        $taskIds,
                        $dateKey,
                        $domain,
                        $maxPhrases,
                        $deadline,
                    );
                    $this->markDayDone($projectId, $dateKey);
                }

                $this->upsertDailyAggregate($projectId, $dateKey);
            }

            $this->forgetDayDoneMarkers($projectId, $dateKeys);

            return IntegrationSyncResult::success();
        } catch (LockTimeoutException $e) {
            Log::warning('Integration sync: Yandex Search API rate lock busy', [
                'project_id' => $projectId,
                'message' => $e->getMessage(),
            ]);

            return IntegrationSyncResult::failure(
                'Yandex Search API временно занят паузой другого съёма',
                requeue: true,
            );
        } catch (ConnectionException $e) {
            Log::warning('Integration sync: Yandex Search API connection error', [
                'project_id' => $projectId,
                'message' => $e->getMessage(),
            ]);

            return IntegrationSyncResult::failure(
                'Yandex Search API временно недоступен: '.$e->getMessage(),
                requeue: true,
            );
        } catch (RequestException $e) {
            Log::warning('Integration sync: Yandex Search API rate/server error', [
                'project_id' => $projectId,
                'message' => $e->getMessage(),
            ]);

            return IntegrationSyncResult::failure(
                'Yandex Search API временно недоступен: '.$e->getMessage(),
                requeue: true,
            );
        } catch (YandexSearchApiCollectInterrupted $e) {
            Log::warning('Integration sync: Yandex Search API collect interrupted', [
                'project_id' => $projectId,
                'message' => $e->getMessage(),
            ]);

            return IntegrationSyncResult::failure(
                $e->getMessage(),
                requeue: true,
            );
        } catch (\Throwable $e) {
            Log::warning('Integration sync: Yandex Search API range failed', [
                'project_id' => $projectId,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'message' => $e->getMessage(),
            ]);

            return IntegrationSyncResult::failure(
                'Не удалось снять позиции Search API: '.$e->getMessage(),
                requeue: true,
            );
        }
    }

    /**
     * @param  list<int>  $taskIds
     */
    private function fetchPositionsForDay(
        int $projectId,
        array $taskIds,
        string $dateKey,
        string $domain,
        int $maxPhrases,
        Carbon $deadline,
    ): void {
        $tasks = SerpTask::query()
            ->with(['keyword', 'region'])
            ->where('project_id', $projectId)
            ->where('is_active', true)
            ->whereIn('id', $taskIds)
            ->orderBy('id')
            ->get();

        if ($tasks->count() > $maxPhrases) {
            Log::warning('Yandex Search API: phrase cap reached', [
                'project_id' => $projectId,
                'tasks' => $tasks->count(),
                'cap' => $maxPhrases,
            ]);
            $tasks = $tasks->take($maxPhrases);
        }

        $cursorTaskId = $this->readCursor($projectId, $dateKey);
        if ($cursorTaskId !== null) {
            $tasks = $tasks->where('id', '>', $cursorTaskId)->values();
        }

        if ($tasks->isEmpty()) {
            $this->forgetCursor($projectId, $dateKey);

            return;
        }

        foreach ($tasks as $task) {
            if (Carbon::now()->gte($deadline)) {
                throw new YandexSearchApiCollectInterrupted(
                    'Съём Search API остановлен по лимиту времени. Продолжение со следующей попытки.',
                );
            }

            $phrase = (string) ($task->keyword?->phrase ?? '');
            $regionId = (int) ($task->region?->geo_id ?? 0);

            if ($phrase === '' || $regionId <= 0) {
                continue;
            }

            try {
                $results = $this->searchApiService->searchWeb($phrase, $regionId, deadline: $deadline);
                $position = $this->searchApiService->resolvePositionForDomain($results, $domain);
                $matchedUrl = null;

                if ($position !== null) {
                    foreach ($results as $item) {
                        if ((int) ($item['position'] ?? 0) === $position) {
                            $matchedUrl = (string) ($item['url'] ?? '');
                            break;
                        }
                    }
                }

                SerpPosition::query()->updateOrCreate(
                    [
                        'serp_task_id' => $task->id,
                        'check_date' => $dateKey,
                    ],
                    [
                        'position' => $position,
                        'url' => $matchedUrl !== '' ? $matchedUrl : null,
                    ]
                );

                $task->update(['last_check_at' => now()]);
                $this->writeCursor($projectId, $dateKey, (int) $task->id);
            } catch (RequestException|ConnectionException|LockTimeoutException|YandexSearchApiCollectInterrupted $e) {
                throw $e;
            } catch (\Throwable $e) {
                Log::warning('Yandex Search API: phrase fetch failed', [
                    'project_id' => $projectId,
                    'task_id' => $task->id,
                    'phrase' => $phrase,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $this->forgetCursor($projectId, $dateKey);
    }

    private function resolveDeadline(): Carbon
    {
        $budgetSeconds = max(1, (int) config('services.yandex_search_api.collect_time_budget_seconds', 540));

        return Carbon::now()->addSeconds($budgetSeconds);
    }

    private function cursorCacheKey(int $projectId, string $dateKey): string
    {
        return self::CURSOR_CACHE_PREFIX.".{$projectId}.{$dateKey}";
    }

    private function dayDoneCacheKey(int $projectId, string $dateKey): string
    {
        return self::DAY_DONE_CACHE_PREFIX.".{$projectId}.{$dateKey}";
    }

    private function readCursor(int $projectId, string $dateKey): ?int
    {
        $value = Cache::get($this->cursorCacheKey($projectId, $dateKey));

        if ($value === null || $value === '') {
            return null;
        }

        $taskId = (int) $value;

        return $taskId > 0 ? $taskId : null;
    }

    private function writeCursor(int $projectId, string $dateKey, int $taskId): void
    {
        Cache::put(
            $this->cursorCacheKey($projectId, $dateKey),
            $taskId,
            now()->addDay(),
        );
    }

    private function forgetCursor(int $projectId, string $dateKey): void
    {
        Cache::forget($this->cursorCacheKey($projectId, $dateKey));
    }

    private function isDayDone(int $projectId, string $dateKey): bool
    {
        return (bool) Cache::get($this->dayDoneCacheKey($projectId, $dateKey));
    }

    private function markDayDone(int $projectId, string $dateKey): void
    {
        Cache::put(
            $this->dayDoneCacheKey($projectId, $dateKey),
            1,
            now()->addDay(),
        );
    }

    /**
     * @param  list<string>  $dateKeys
     */
    private function forgetDayDoneMarkers(int $projectId, array $dateKeys): void
    {
        foreach ($dateKeys as $dateKey) {
            Cache::forget($this->dayDoneCacheKey($projectId, $dateKey));
        }
    }

    private function upsertDailyAggregate(int $projectId, string $dateKey): void
    {
        $positions = SerpPosition::query()
            ->whereDate('check_date', $dateKey)
            ->whereHas('task', function ($q) use ($projectId) {
                $q->where('project_id', $projectId)->where('is_active', true);
            })
            ->get(['position']);

        if ($positions->isEmpty()) {
            return;
        }

        $total = $positions->count();
        $top10 = $positions->whereNotNull('position')->filter(fn ($row) => (int) $row->position <= 10)->count();
        $percent = $total > 0 ? round($top10 / $total * 100, 1) : 0.0;

        YandexSearchApiDailyTopPercent::upsertDaily($projectId, $dateKey, $percent, $total);
    }
}
