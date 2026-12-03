<?php

namespace App\Services\IntegrationSync;

use App\Contracts\IntegrationSyncCollector;
use App\Enums\IntegrationSyncItemStatus;
use App\Enums\IntegrationSyncRunStatus;
use App\Jobs\ProcessIntegrationSyncItem;
use App\Models\IntegrationSyncItem;
use App\Models\IntegrationSyncRun;
use App\Models\Project;
use App\Repositories\AgencyRepository;
use App\Services\IntegrationSync\Collectors\Bitrix24LaborCollector;
use App\Services\IntegrationSync\Collectors\Bitrix24WorksCollector;
use App\Services\IntegrationSync\Collectors\CallibriDailyLeadsCollector;
use App\Services\IntegrationSync\Collectors\GoogleSheetsSpendingsCollector;
use App\Services\IntegrationSync\Collectors\YandexDirectCampaignStatsCollector;
use App\Services\IntegrationSync\Collectors\YandexDirectDailySpendCollector;
use App\Services\IntegrationSync\Collectors\YandexMetrikaReportsCollector;
use App\Services\IntegrationSync\Collectors\YandexSearchApiDailyPositionsCollector;
use App\Services\YandexSearchApiService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class IntegrationSyncDispatcher
{
    public const MAX_ATTEMPTS = 3;

    /** Локальная минута старта ночного съёма (00:01). */
    public const DISPATCH_LOCAL_HOUR = 0;

    public const DISPATCH_LOCAL_MINUTE = 1;

    /**
     * @param  array<int, IntegrationSyncCollector>  $collectors
     */
    public function __construct(
        private readonly array $collectors,
        private readonly AgencyRepository $agencyRepository = new AgencyRepository,
    ) {}

    /**
     * Вызывается каждую минуту из schedule.
     */
    public function dispatchIfDue(?Carbon $nowUtc = null): ?IntegrationSyncRun
    {
        $timezone = $this->resolveAgencyTimezone();
        $nowLocal = ($nowUtc ?? Carbon::now('UTC'))->copy()->timezone($timezone);

        if (! $this->isDispatchWindow($nowLocal)) {
            return null;
        }

        $localDate = $nowLocal->toDateString();
        $targetDate = $nowLocal->copy()->subDay()->toDateString();

        if (IntegrationSyncRun::query()
            ->whereDate('local_date', $localDate)
            ->where('timezone', $timezone)
            ->exists()
        ) {
            return null;
        }

        return $this->startRun($localDate, $timezone, $targetDate);
    }

    /**
     * Search API: новые заказы в 00:00-06:00 МСК для local_date агентства и после 00:01 по поясу агентства.
     * До окна - ждём; после local_date 06:00 МСК без задачи - явная отметка пропуска.
     *
     * @return array{created: int, resumed: int, missed: int}
     */
    public function dispatchSearchApiIfDue(?Carbon $nowUtc = null): array
    {
        $nowUtc = $nowUtc?->copy()->timezone('UTC') ?? Carbon::now('UTC');
        $stats = ['created' => 0, 'resumed' => 0, 'missed' => 0];

        $searchApi = $this->collector(YandexSearchApiDailyPositionsCollector::KEY);
        if ($searchApi === null) {
            return $stats;
        }

        $timezone = $this->resolveAgencyTimezone();
        $nowLocal = $nowUtc->copy()->timezone($timezone);
        $moscow = $nowUtc->copy()->timezone(YandexSearchApiService::DEFERRED_ORDER_TIMEZONE);
        $agencyDayReady = $this->isDispatchWindow($nowLocal);

        if ($agencyDayReady) {
            $localDate = $nowLocal->toDateString();
            $targetDate = $nowLocal->copy()->subDay()->toDateString();

            // Окно 00:00-06:00 МСК привязано к local_date агентства, не к «сейчас час < 6».
            // Иначе Екатеринбург 00:01 (= 22:01 МСК накануне) помечал missed до открытия окна.
            $windowStart = Carbon::parse(
                $localDate.' 00:00:00',
                YandexSearchApiService::DEFERRED_ORDER_TIMEZONE,
            );
            $windowEnd = $windowStart->copy()->addHours(
                YandexSearchApiService::DEFERRED_ORDER_WINDOW_END_HOUR,
            );

            $run = IntegrationSyncRun::query()
                ->whereDate('local_date', $localDate)
                ->where('timezone', $timezone)
                ->first();

            if ($run === null) {
                $run = $this->startRun($localDate, $timezone, $targetDate);
            }

            if ($moscow->lt($windowStart)) {
                // Агентство уже после 00:01, Москва ещё накануне - ждём открытия окна.
            } elseif ($moscow->lt($windowEnd)) {
                $stats['created'] = $this->appendSearchApiItems($run, $searchApi);
            } else {
                $stats['missed'] = $this->markMissedSearchApiWindow($run, $searchApi);
            }
        }

        $stats['resumed'] = $this->resumePendingSearchApiItems();

        return $stats;
    }

    public function startRun(string $localDate, string $timezone, string $targetDate): IntegrationSyncRun
    {
        return DB::transaction(function () use ($localDate, $timezone, $targetDate) {
            $run = IntegrationSyncRun::query()->create([
                'local_date' => $localDate,
                'timezone' => $timezone,
                'target_date' => $targetDate,
                'status' => IntegrationSyncRunStatus::Running,
                'started_at' => now(),
            ]);

            $projectIds = $this->activeProjectIds();
            $position = 0;
            $itemsCreated = 0;

            foreach ($this->collectors as $collector) {
                if ($collector->key() === YandexSearchApiDailyPositionsCollector::KEY) {
                    continue;
                }

                foreach ($projectIds as $projectId) {
                    try {
                        if (! $collector->supportsProject((int) $projectId)) {
                            continue;
                        }
                    } catch (\Throwable $e) {
                        Log::warning('Integration sync: supportsProject failed', [
                            'collector' => $collector->key(),
                            'project_id' => $projectId,
                            'message' => $e->getMessage(),
                        ]);

                        continue;
                    }

                    $item = IntegrationSyncItem::query()->create([
                        'run_id' => $run->id,
                        'project_id' => $projectId,
                        'collector' => $collector->key(),
                        'status' => IntegrationSyncItemStatus::Pending,
                        'attempts' => 0,
                        'position' => $position++,
                    ]);

                    ProcessIntegrationSyncItem::dispatch($item->id);
                    $itemsCreated++;
                }
            }

            if ($itemsCreated === 0) {
                $run->update([
                    'status' => IntegrationSyncRunStatus::Completed,
                    'finished_at' => now(),
                ]);
            }

            Log::info('Integration sync run started', [
                'run_id' => $run->id,
                'local_date' => $localDate,
                'target_date' => $targetDate,
                'timezone' => $timezone,
                'projects' => $projectIds->count(),
                'items' => $itemsCreated,
            ]);

            return $run;
        });
    }

    private function appendSearchApiItems(
        IntegrationSyncRun $run,
        IntegrationSyncCollector $searchApi,
    ): int {
        $projectIds = $this->activeProjectIds();
        $position = (int) IntegrationSyncItem::query()->where('run_id', $run->id)->max('position');
        $created = 0;

        foreach ($projectIds as $projectId) {
            try {
                if (! $searchApi->supportsProject((int) $projectId)) {
                    continue;
                }
            } catch (\Throwable $e) {
                Log::warning('Integration sync: Search API supportsProject failed', [
                    'project_id' => $projectId,
                    'message' => $e->getMessage(),
                ]);

                continue;
            }

            try {
                $item = IntegrationSyncItem::query()->firstOrCreate(
                    [
                        'run_id' => $run->id,
                        'project_id' => (int) $projectId,
                        'collector' => YandexSearchApiDailyPositionsCollector::KEY,
                    ],
                    [
                        'status' => IntegrationSyncItemStatus::Pending,
                        'attempts' => 0,
                        'position' => ++$position,
                    ],
                );
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            if (! $item->wasRecentlyCreated) {
                continue;
            }

            ProcessIntegrationSyncItem::dispatch($item->id);
            $created++;
        }

        if ($created > 0 && $run->status !== IntegrationSyncRunStatus::Running) {
            $run->update([
                'status' => IntegrationSyncRunStatus::Running,
                'finished_at' => null,
            ]);
        }

        if ($created > 0) {
            Log::info('Integration sync Search API items appended', [
                'run_id' => $run->id,
                'items' => $created,
            ]);
        }

        return $created;
    }

    /**
     * Окно 00:00-06:00 МСК уже закрыто, а задачи Search API так и не поставили - явный пропуск снимка.
     */
    private function markMissedSearchApiWindow(
        IntegrationSyncRun $run,
        IntegrationSyncCollector $searchApi,
    ): int {
        $projectIds = $this->activeProjectIds();
        $position = (int) IntegrationSyncItem::query()->where('run_id', $run->id)->max('position');
        $marked = 0;
        $message = 'Окно ночных отложенных заказов Search API пропущено. Позиции за день не получены.';

        foreach ($projectIds as $projectId) {
            try {
                if (! $searchApi->supportsProject((int) $projectId)) {
                    continue;
                }
            } catch (\Throwable $e) {
                Log::warning('Integration sync: Search API supportsProject failed', [
                    'project_id' => $projectId,
                    'message' => $e->getMessage(),
                ]);

                continue;
            }

            $exists = IntegrationSyncItem::query()
                ->where('run_id', $run->id)
                ->where('project_id', (int) $projectId)
                ->where('collector', YandexSearchApiDailyPositionsCollector::KEY)
                ->exists();

            if ($exists) {
                continue;
            }

            try {
                IntegrationSyncItem::query()->create([
                    'run_id' => $run->id,
                    'project_id' => (int) $projectId,
                    'collector' => YandexSearchApiDailyPositionsCollector::KEY,
                    'status' => IntegrationSyncItemStatus::Failed,
                    'attempts' => 0,
                    'position' => ++$position,
                    'last_error' => $message,
                ]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            $marked++;
        }

        if ($marked > 0) {
            $hasOpen = IntegrationSyncItem::query()
                ->where('run_id', $run->id)
                ->whereIn('status', [
                    IntegrationSyncItemStatus::Pending->value,
                    IntegrationSyncItemStatus::Processing->value,
                ])
                ->exists();

            $run->update([
                'status' => $hasOpen
                    ? IntegrationSyncRunStatus::Running
                    : IntegrationSyncRunStatus::Failed,
                'finished_at' => $hasOpen ? null : now(),
            ]);

            Log::warning('Integration sync Search API window missed', [
                'run_id' => $run->id,
                'items' => $marked,
            ]);
        }

        return $marked;
    }

    /**
     * Незавершённые Search API задачи с прошлой ночи / ожидания выдачи.
     * Свежие (уже в delayed job) не трогаем: порог не меньше min wait / poll.
     * Зависший Processing (упавший воркер) возвращаем в Pending и ставим снова.
     */
    private function resumePendingSearchApiItems(): int
    {
        $staleSeconds = max(
            240,
            (int) config('services.yandex_search_api.deferred_min_wait_seconds', 300),
            (int) config('services.yandex_search_api.deferred_poll_interval_seconds', 60),
        );
        $stuckProcessingSeconds = max($staleSeconds, 600);

        IntegrationSyncItem::query()
            ->where('collector', YandexSearchApiDailyPositionsCollector::KEY)
            ->where('status', IntegrationSyncItemStatus::Processing)
            ->where('updated_at', '<', now()->subSeconds($stuckProcessingSeconds))
            ->update([
                'status' => IntegrationSyncItemStatus::Pending,
                'updated_at' => now(),
            ]);

        $pending = IntegrationSyncItem::query()
            ->where('collector', YandexSearchApiDailyPositionsCollector::KEY)
            ->where('status', IntegrationSyncItemStatus::Pending)
            ->where('updated_at', '<', now()->subSeconds($staleSeconds))
            ->orderBy('id')
            ->limit(500)
            ->get();

        $resumed = 0;

        foreach ($pending as $item) {
            ProcessIntegrationSyncItem::dispatch($item->id);
            $resumed++;
        }

        return $resumed;
    }

    public function resolveAgencyTimezone(): string
    {
        return $this->agencyRepository->getPrimaryTimeZone();
    }

    public function isDispatchWindow(Carbon $nowLocal): bool
    {
        $minutesFromMidnight = ((int) $nowLocal->format('G')) * 60 + (int) $nowLocal->format('i');
        $windowStart = self::DISPATCH_LOCAL_HOUR * 60 + self::DISPATCH_LOCAL_MINUTE;

        return $minutesFromMidnight >= $windowStart;
    }

    /**
     * Активные клиенто-проекты (фильтр интеграции — на collector.supportsProject).
     *
     * @return Collection<int, int>
     */
    public function activeProjectIds(): Collection
    {
        return Project::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('id');
    }

    /**
     * @deprecated use activeProjectIds + collector.supportsProject
     *
     * @return Collection<int, int>
     */
    public function candidateProjectIds(): Collection
    {
        $direct = $this->collector(YandexDirectDailySpendCollector::KEY);

        if ($direct === null) {
            return collect();
        }

        return $this->activeProjectIds()
            ->filter(fn (int $projectId) => $direct->supportsProject($projectId))
            ->values();
    }

    public function collector(string $key): ?IntegrationSyncCollector
    {
        foreach ($this->collectors as $collector) {
            if ($collector->key() === $key) {
                return $collector;
            }
        }

        return null;
    }

    /**
     * @return array<int, IntegrationSyncCollector>
     */
    public function collectors(): array
    {
        return $this->collectors;
    }

    /**
     * @return array<int, IntegrationSyncCollector>
     */
    public static function defaultCollectors(): array
    {
        $classes = [
            YandexDirectDailySpendCollector::class,
            YandexDirectCampaignStatsCollector::class,
            CallibriDailyLeadsCollector::class,
            YandexSearchApiDailyPositionsCollector::class,
            Bitrix24LaborCollector::class,
            Bitrix24WorksCollector::class,
            YandexMetrikaReportsCollector::class,
            GoogleSheetsSpendingsCollector::class,
        ];

        $collectors = [];

        foreach ($classes as $class) {
            if (class_exists($class)) {
                $collectors[] = app($class);
            }
        }

        return $collectors;
    }
}
