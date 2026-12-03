<?php

namespace App\Services\IntegrationSync\Collectors;

use App\Contracts\IntegrationSyncCollector;
use App\Data\IntegrationSync\IntegrationSyncCollectContext;
use App\Data\IntegrationSync\IntegrationSyncResult;
use App\Enums\YandexSearchApiDeferredOrderStatus;
use App\Models\Project;
use App\Models\SerpPosition;
use App\Models\SerpTask;
use App\Models\YandexSearchApiDailyTopPercent;
use App\Models\YandexSearchApiDeferredOrder;
use App\Repositories\AgencyRepository;
use App\Repositories\YandexSearchApiDeferredOrderRepository;
use App\Repositories\YandexSearchApiIncompleteDayRepository;
use App\Services\IntegrationSync\IntegrationProjectCredentials;
use App\Services\YandexSearchApi\YandexSearchApiAuthException;
use App\Services\YandexSearchApi\YandexSearchApiCollectInterrupted;
use App\Services\YandexSearchApi\YandexSearchApiDeferredPending;
use App\Services\YandexSearchApi\YandexSearchApiNightWindowClosed;
use App\Services\YandexSearchApi\YandexSearchApiRateLimitedException;
use App\Services\YandexSearchApi\YandexSearchApiSerpSyncService;
use App\Services\YandexSearchApiService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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
        private readonly YandexSearchApiIncompleteDayRepository $incompleteDays,
        private readonly YandexSearchApiDeferredOrderRepository $deferredOrders,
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
            $context->jobDeadline,
            requireCompleteSnapshot: true,
        );
    }

    /**
     * @param  bool  $requireCompleteSnapshot  только ночной collect(): без позиций за просроченный день - ошибка.
     *                                         Backfill / collectRange оставляют пересчёт по сохранённым позициям.
     */
    public function collectRange(
        int $projectId,
        Carbon $from,
        Carbon $to,
        ?Carbon $jobDeadline = null,
        bool $requireCompleteSnapshot = false,
    ): IntegrationSyncResult {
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
        $settingsFingerprint = $this->settingsFingerprint($settings['regions'] ?? []);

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
        $deadline = $this->resolveDeadline($jobDeadline);
        $dateKeys = [];
        $needsDefer = false;
        $deferSeconds = max(30, (int) config('services.yandex_search_api.deferred_poll_interval_seconds', 60));
        $deferMessage = 'Ожидание отложенных заказов Search API.';

        try {
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $dateKey = $day->toDateString();
                $dateKeys[] = $dateKey;
                $canOrderApi = $day->copy()->startOfDay()->gte($yesterdayLocal);
                $dayDone = $this->isDayDone($projectId, $dateKey, $settingsFingerprint);
                $isIncomplete = $this->incompleteDays->isIncomplete($projectId, $dateKey);
                $hasOpenOrders = $this->deferredOrders->orderedForProjectDate($projectId, $dateKey)->isNotEmpty();

                // Новые заказы - только за вчера/сегодня; уже принятые операции опрашиваем, пока жив TTL.
                $shouldProcess = ! $dayDone && ($canOrderApi || $isIncomplete || $hasOpenOrders);

                if ($shouldProcess) {
                    $dayResult = $this->processDeferredDay(
                        $projectId,
                        $taskIds,
                        $dateKey,
                        $domain,
                        $maxPhrases,
                        $deadline,
                        $settingsFingerprint,
                        allowNewOrders: $canOrderApi,
                    );

                    if ($dayResult['failed'] ?? false) {
                        $this->incompleteDays->mark($projectId, $dateKey);

                        return IntegrationSyncResult::failure(
                            (string) $dayResult['message'],
                            requeue: false,
                        );
                    }

                    if ($dayResult['defer']) {
                        $needsDefer = true;
                        $deferSeconds = max($deferSeconds, (int) $dayResult['defer_seconds']);
                        $deferMessage = (string) $dayResult['message'];
                    } elseif ($dayResult['complete']) {
                        $this->incompleteDays->clear($projectId, $dateKey);
                        $this->markDayDone($projectId, $dateKey, $settingsFingerprint);
                        $this->upsertDailyAggregate($projectId, $dateKey);
                    } else {
                        $this->incompleteDays->mark($projectId, $dateKey);
                    }
                } elseif (! $isIncomplete) {
                    // Только ночной collect(): первый заход после смены даты без позиций - ошибка.
                    // Backfill через collectRange пересчитывает ТОП по уже сохранённым позициям.
                    if (
                        $requireCompleteSnapshot
                        && ! $dayDone
                        && ! $canOrderApi
                        && $this->dayMissingRequiredPositions($taskIds, $dateKey, $maxPhrases)
                    ) {
                        $this->incompleteDays->mark($projectId, $dateKey);

                        return IntegrationSyncResult::failure(
                            'Срок снимка Search API истёк, позиции за день не получены.',
                            requeue: false,
                        );
                    }

                    $this->upsertDailyAggregate($projectId, $dateKey);
                }
            }

            $this->forgetDayDoneMarkers($projectId, $dateKeys, $settingsFingerprint);

            if ($needsDefer) {
                return IntegrationSyncResult::defer($deferMessage, $deferSeconds);
            }

            return IntegrationSyncResult::success();
        } catch (YandexSearchApiAuthException $e) {
            Log::warning('Integration sync: Yandex Search API authorization failed', [
                'project_id' => $projectId,
                'message' => $e->getMessage(),
            ]);

            return IntegrationSyncResult::failure(
                $e->getMessage(),
                requeue: false,
            );
        } catch (YandexSearchApiRateLimitedException $e) {
            Log::warning('Integration sync: Yandex Search API rate limited', [
                'project_id' => $projectId,
                'message' => $e->getMessage(),
            ]);

            return IntegrationSyncResult::failure(
                $e->getMessage(),
                requeue: true,
            );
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

            return IntegrationSyncResult::defer(
                $e->getMessage(),
                max(30, (int) config('services.yandex_search_api.deferred_poll_interval_seconds', 60)),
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
     * @return array{complete: bool, defer: bool, failed?: bool, defer_seconds: int, message: string}
     */
    private function processDeferredDay(
        int $projectId,
        array $taskIds,
        string $dateKey,
        string $domain,
        int $maxPhrases,
        Carbon $deadline,
        string $settingsFingerprint,
        bool $allowNewOrders = true,
    ): array {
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

        if ($tasks->isEmpty()) {
            return [
                'complete' => true,
                'defer' => false,
                'defer_seconds' => 60,
                'message' => '',
            ];
        }

        $this->incompleteDays->mark($projectId, $dateKey);

        $minWait = max(60, (int) config('services.yandex_search_api.deferred_min_wait_seconds', 300));
        $ttlHours = max(1, (int) config('services.yandex_search_api.deferred_result_ttl_hours', 12));
        $pollSeconds = max(30, (int) config('services.yandex_search_api.deferred_poll_interval_seconds', 60));
        $windowOpen = $this->searchApiService->isDeferredOrderWindowOpen();

        /** @var Collection<int, YandexSearchApiDeferredOrder> $orders */
        $orders = $this->deferredOrders->forTasksOnDate(
            $tasks->pluck('id')->map(fn ($id) => (int) $id)->all(),
            $dateKey,
        );

        $existingPositions = SerpPosition::query()
            ->whereDate('check_date', $dateKey)
            ->whereIn('serp_task_id', $tasks->pluck('id'))
            ->pluck('serp_task_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $positionTaskIds = array_fill_keys($existingPositions, true);

        $orderedPending = 0;
        $needsSubmit = 0;
        $deferSeconds = $pollSeconds;
        $message = 'Ожидание отложенных заказов Search API.';

        foreach ($tasks as $task) {
            $taskId = (int) $task->id;

            if (isset($positionTaskIds[$taskId])) {
                continue;
            }

            $order = $orders->get($taskId);

            if ($order !== null && $order->status === YandexSearchApiDeferredOrderStatus::Failed) {
                $this->deferredOrders->resetForReorder($order);
                $order = null;
            }

            if ($order !== null && $order->status === YandexSearchApiDeferredOrderStatus::Done) {
                continue;
            }

            if ($order !== null && $order->status === YandexSearchApiDeferredOrderStatus::Ordered) {
                if ($order->ordered_at !== null && $order->ordered_at->gt(now()->subSeconds($minWait))) {
                    $orderedPending++;
                    $waitLeft = $minWait - $order->ordered_at->diffInSeconds(now());
                    $deferSeconds = max($deferSeconds, max(30, $waitLeft));
                    $message = 'Ждём минимальные 5 минут до опроса отложенного заказа Search API.';

                    continue;
                }

                if ($order->ordered_at !== null && $order->ordered_at->lte(now()->subHours($ttlHours))) {
                    $this->deferredOrders->markFailed($order, 'Истёк срок хранения результата отложенного заказа');
                    $this->deferredOrders->resetForReorder($order);
                    $needsSubmit++;

                    continue;
                }

                try {
                    $results = $this->searchApiService->fetchAsyncSearchResults(
                        $order->operation_id,
                        $deadline,
                    );
                } catch (YandexSearchApiDeferredPending $e) {
                    $orderedPending++;
                    $deferSeconds = max($deferSeconds, $e->retryAfterSeconds);
                    $message = $e->getMessage();

                    continue;
                } catch (
                    YandexSearchApiAuthException|
                    YandexSearchApiRateLimitedException|
                    LockTimeoutException|
                    ConnectionException|
                    RequestException|
                    YandexSearchApiCollectInterrupted $e
                ) {
                    throw $e;
                } catch (\Throwable $e) {
                    $this->deferredOrders->markFailed($order, $e->getMessage());
                    Log::warning('Yandex Search API: deferred order failed', [
                        'project_id' => $projectId,
                        'task_id' => $taskId,
                        'operation_id' => $order->operation_id,
                        'message' => $e->getMessage(),
                    ]);
                    $needsSubmit++;

                    continue;
                }

                $this->storePositionFromResults($task, $dateKey, $domain, $results ?? []);
                $this->deferredOrders->markDone($order);
                $this->writeCursor($projectId, $dateKey, $taskId, $settingsFingerprint);
                $positionTaskIds[$taskId] = true;

                continue;
            }

            $needsSubmit++;

            if (! $allowNewOrders || ! $windowOpen) {
                continue;
            }

            if (Carbon::now()->gte($deadline)) {
                throw new YandexSearchApiCollectInterrupted(
                    'Съём Search API остановлен по лимиту времени. Продолжение со следующей попытки.',
                );
            }

            $phrase = (string) ($task->keyword?->phrase ?? '');
            $regionId = (int) ($task->region?->geo_id ?? 0);

            if ($phrase === '' || $regionId <= 0) {
                $needsSubmit--;

                continue;
            }

            try {
                $operationId = $this->searchApiService->searchWebAsync(
                    $phrase,
                    $regionId,
                    deadline: $deadline,
                );
            } catch (YandexSearchApiNightWindowClosed $e) {
                $windowOpen = false;
                $message = $e->getMessage();

                continue;
            }

            $this->deferredOrders->createOrdered($projectId, $taskId, $dateKey, $operationId);
            $needsSubmit--;
            $orders = $this->deferredOrders->forTasksOnDate(
                $tasks->pluck('id')->map(fn ($id) => (int) $id)->all(),
                $dateKey,
            );
            $order = $orders->get($taskId);

            if ($order === null || $minWait > 0) {
                $orderedPending++;
                $deferSeconds = max($deferSeconds, max(30, $minWait));
                $message = 'Отложенный заказ Search API принят, ждём выдачу.';

                continue;
            }

            try {
                $results = $this->searchApiService->fetchAsyncSearchResults(
                    $order->operation_id,
                    $deadline,
                );
            } catch (YandexSearchApiDeferredPending $e) {
                $orderedPending++;
                $deferSeconds = max($deferSeconds, $e->retryAfterSeconds);
                $message = $e->getMessage();

                continue;
            }

            $this->storePositionFromResults($task, $dateKey, $domain, $results ?? []);
            $this->deferredOrders->markDone($order);
            $this->writeCursor($projectId, $dateKey, $taskId, $settingsFingerprint);
            $positionTaskIds[$taskId] = true;
        }

        $remainingWithoutPosition = 0;
        foreach ($tasks as $task) {
            if (! isset($positionTaskIds[(int) $task->id])) {
                $remainingWithoutPosition++;
            }
        }

        if ($remainingWithoutPosition === 0) {
            $this->forgetCursor($projectId, $dateKey, $settingsFingerprint);

            return [
                'complete' => true,
                'defer' => false,
                'defer_seconds' => $pollSeconds,
                'message' => '',
            ];
        }

        if ($orderedPending > 0) {
            return [
                'complete' => false,
                'defer' => true,
                'defer_seconds' => $deferSeconds,
                'message' => $message,
            ];
        }

        if ($needsSubmit > 0 && $allowNewOrders && $windowOpen) {
            return [
                'complete' => false,
                'defer' => true,
                'defer_seconds' => $pollSeconds,
                'message' => 'Продолжаем отправку отложенных заказов Search API.',
            ];
        }

        if ($needsSubmit > 0 && $allowNewOrders && ! $windowOpen) {
            // Окно закрыто, незаказанные фразы останутся на следующую ночь.
            return [
                'complete' => false,
                'defer' => true,
                'defer_seconds' => $this->secondsUntilNextOrderWindow(),
                'message' => 'Окно ночных отложенных заказов Search API закрыто. Продолжение следующей ночью.',
            ];
        }

        if ($needsSubmit > 0 && ! $allowNewOrders) {
            return [
                'complete' => false,
                'defer' => false,
                'failed' => true,
                'defer_seconds' => $pollSeconds,
                'message' => 'Срок снимка Search API истёк, позиции за день не получены.',
            ];
        }

        return [
            'complete' => false,
            'defer' => true,
            'defer_seconds' => $pollSeconds,
            'message' => $message,
        ];
    }

    /**
     * @param  list<array{position: int, url: string, title: string}>  $results
     */
    private function storePositionFromResults(
        SerpTask $task,
        string $dateKey,
        string $domain,
        array $results,
    ): void {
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
    }

    private function secondsUntilNextOrderWindow(?Carbon $now = null): int
    {
        $moscow = ($now ?? Carbon::now('UTC'))->copy()->timezone(YandexSearchApiService::DEFERRED_ORDER_TIMEZONE);
        $nextOpen = $moscow->copy()->startOfDay();

        if ((int) $moscow->format('G') >= YandexSearchApiService::DEFERRED_ORDER_WINDOW_END_HOUR) {
            $nextOpen = $nextOpen->addDay();
        }

        return max(300, $nextOpen->diffInSeconds($moscow));
    }

    private function resolveDeadline(?Carbon $jobDeadline = null): Carbon
    {
        $budgetSeconds = max(1, (int) config('services.yandex_search_api.collect_time_budget_seconds', 540));
        $localDeadline = Carbon::now()->addSeconds($budgetSeconds);

        if ($jobDeadline === null) {
            return $localDeadline;
        }

        return $localDeadline->lt($jobDeadline) ? $localDeadline : $jobDeadline->copy();
    }

    /**
     * @param  list<array<string, mixed>>  $regions
     */
    private function settingsFingerprint(array $regions): string
    {
        $normalized = [];

        foreach ($regions as $region) {
            if (! is_array($region)) {
                continue;
            }

            $phrases = $region['phrases'] ?? [];
            if (! is_array($phrases)) {
                $phrases = [];
            }

            $normalized[] = [
                'code' => (int) ($region['code'] ?? 0),
                'phrases' => array_values(array_map(
                    static fn ($phrase): string => (string) $phrase,
                    $phrases,
                )),
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => $a['code'] <=> $b['code']);

        return substr(hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    private function cursorCacheKey(int $projectId, string $dateKey, string $settingsFingerprint): string
    {
        return self::CURSOR_CACHE_PREFIX.".{$projectId}.{$dateKey}.{$settingsFingerprint}";
    }

    private function dayDoneCacheKey(int $projectId, string $dateKey, string $settingsFingerprint): string
    {
        return self::DAY_DONE_CACHE_PREFIX.".{$projectId}.{$dateKey}.{$settingsFingerprint}";
    }

    private function writeCursor(
        int $projectId,
        string $dateKey,
        int $taskId,
        string $settingsFingerprint,
    ): void {
        Cache::put(
            $this->cursorCacheKey($projectId, $dateKey, $settingsFingerprint),
            $taskId,
            now()->addDay(),
        );
    }

    private function forgetCursor(int $projectId, string $dateKey, string $settingsFingerprint): void
    {
        Cache::forget($this->cursorCacheKey($projectId, $dateKey, $settingsFingerprint));
    }

    private function isDayDone(int $projectId, string $dateKey, string $settingsFingerprint): bool
    {
        return (bool) Cache::get($this->dayDoneCacheKey($projectId, $dateKey, $settingsFingerprint));
    }

    private function markDayDone(int $projectId, string $dateKey, string $settingsFingerprint): void
    {
        Cache::put(
            $this->dayDoneCacheKey($projectId, $dateKey, $settingsFingerprint),
            1,
            now()->addDay(),
        );
    }

    /**
     * @param  list<string>  $dateKeys
     */
    private function forgetDayDoneMarkers(
        int $projectId,
        array $dateKeys,
        string $settingsFingerprint,
    ): void {
        foreach ($dateKeys as $dateKey) {
            Cache::forget($this->dayDoneCacheKey($projectId, $dateKey, $settingsFingerprint));
        }
    }

    /**
     * @param  list<int>  $taskIds
     */
    private function dayMissingRequiredPositions(array $taskIds, string $dateKey, int $maxPhrases): bool
    {
        if ($taskIds === []) {
            return false;
        }

        $limitedIds = array_slice($taskIds, 0, max(1, $maxPhrases));
        $withPosition = SerpPosition::query()
            ->whereDate('check_date', $dateKey)
            ->whereIn('serp_task_id', $limitedIds)
            ->distinct()
            ->count('serp_task_id');

        return $withPosition < count($limitedIds);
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
