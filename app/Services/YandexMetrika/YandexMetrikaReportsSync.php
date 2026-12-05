<?php

namespace App\Services\YandexMetrika;

use App\Data\IntegrationSettings\YandexMetrikaIntegrationSettingsData;
use App\Enums\YandexMetrikaSearchEngine;
use App\Repositories\IntegrationRepository;
use App\Services\IntegrationSync\YandexMetrikaSyncPeriod;
use App\Services\YandexMetrikaAuthService;
use App\Services\YandexMetrikaService;
use App\Support\YandexMetrikaTimezone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Src\Domain\YandexMetrika\YandexMetrikaRepositoryInterface;
use Src\Domain\YandexMetrika\YandexMetrikaSearchEnginesStats;
use Throwable;

/**
 * Съём отчётов Метрики в БД. Общий код для ночного collector и ручной команды metrika:sync.
 */
class YandexMetrikaReportsSync
{
    public const GOALS_SEARCH_ENGINES = 'goals_search_engines';

    public const GOALS_UTM = 'goals_utm';

    public const GOALS_CONVERSIONS = 'goals_conversions';

    public const GOALS_DIRECT_SUMMARY = 'goals_direct_summary';

    public const VISITS_SEARCH_ENGINES = 'visits_search_engines';

    public const VISITS_SEARCH_QUERIES = 'visits_search_queries';

    public const VISITS_GEO = 'visits_geo';

    public const REPORTS = [
        self::GOALS_SEARCH_ENGINES,
        self::GOALS_UTM,
        self::GOALS_CONVERSIONS,
        self::GOALS_DIRECT_SUMMARY,
        self::VISITS_SEARCH_ENGINES,
        self::VISITS_SEARCH_QUERIES,
        self::VISITS_GEO,
    ];

    private const GOAL_REPORTS = [
        self::GOALS_SEARCH_ENGINES,
        self::GOALS_UTM,
        self::GOALS_CONVERSIONS,
        self::GOALS_DIRECT_SUMMARY,
    ];

    public function __construct(
        private readonly YandexMetrikaService $metrikaService,
        private readonly YandexMetrikaRepositoryInterface $repository,
        private readonly IntegrationRepository $integrationRepository,
        private readonly YandexMetrikaSyncPeriod $syncPeriod,
        private readonly YandexMetrikaAuthService $authService = new YandexMetrikaAuthService,
    ) {}

    /** @param  array<string, mixed>  $settings */
    public function confirmCounterTimezone(int $projectId, array $settings): array
    {
        $counterId = (int) $settings['counter_id'];
        $token = (string) $settings['oauth_token'];

        try {
            $timezone = $this->authService->counterTimezone($token, $counterId);
        } catch (Throwable $e) {
            throw new \RuntimeException('Не удалось подтвердить часовой пояс счётчика Яндекс Метрики', previous: $e);
        }

        return DB::transaction(function () use ($projectId, $counterId, $token, $timezone): array {
            $integration = $this->integrationRepository->findEnabledProjectIntegration($projectId, 'yandex_metrika', forUpdate: true);
            $current = $this->integrationRepository->normalizeSettings($integration?->settings);
            if ((int) ($current['counter_id'] ?? 0) !== $counterId
                || (string) ($current['oauth_token'] ?? '') !== $token) {
                throw new \RuntimeException('Счётчик или авторизация Яндекс Метрики изменились во время сбора');
            }

            if (($current['counter_time_zone'] ?? null) !== $timezone) {
                $current['counter_time_zone'] = $timezone;
                $integration->settings = $current;
                $integration->save();
            }

            return $current;
        });
    }

    /**
     * Включённые отчёты, для которых в settings хватает данных для запроса к API.
     *
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    public function readyReports(array $settings): array
    {
        if (trim((string) ($settings['oauth_token'] ?? '')) === ''
            || (int) ($settings['counter_id'] ?? 0) <= 0
            || trim((string) ($settings['sync_enabled_at'] ?? '')) === ''
        ) {
            return [];
        }

        $reports = is_array($settings['reports'] ?? null) ? $settings['reports'] : [];
        $hasGoals = YandexMetrikaIntegrationSettingsData::normalizeGoalIds($settings['goals'] ?? []) !== [];

        return array_values(array_filter(
            self::REPORTS,
            fn (string $report) => ($reports[$report] ?? false)
                && ($hasGoals || ! in_array($report, self::GOAL_REPORTS, true)),
        ));
    }

    /**
     * Все проекты с включённым отчётом: период с месяца включения съёма по последний закрытый день счётчика.
     *
     * @return array{synced: int, skipped: int, failed: int, errors: array<int, string>}
     */
    public function syncReportForAllProjects(string $report): array
    {
        $integrations = $this->integrationRepository->getEnabledProjectIntegrationsByCode('yandex_metrika');

        $stats = ['synced' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []];

        foreach ($integrations as $integrationProject) {
            $settings = $this->integrationRepository->normalizeSettings($integrationProject->settings);

            if (! in_array($report, $this->readyReports($settings), true)) {
                $stats['skipped']++;

                continue;
            }

            try {
                $settings = $this->confirmCounterTimezone((int) $integrationProject->project_id, $settings);
                $syncEnabledAt = (string) $settings['sync_enabled_at'];
                $timezone = YandexMetrikaTimezone::calendarTimezone($settings);
                $period = $this->syncPeriod->range(Carbon::parse($syncEnabledAt, $timezone), Carbon::yesterday($timezone), $syncEnabledAt);
                if ($period === null || ! in_array($report, $this->readyReports($settings), true)) {
                    $stats['skipped']++;

                    continue;
                }

                $this->syncReport(
                    (int) $integrationProject->project_id,
                    $settings,
                    $report,
                    Carbon::instance($period->getStart()),
                    Carbon::instance($period->getEnd()),
                );
                $stats['synced']++;
            } catch (Throwable $e) {
                $stats['failed']++;
                $stats['errors'][(int) $integrationProject->project_id] = $e->getMessage();
                Log::channel('yandex_metrika')->error('Metrika report sync failed', [
                    'project_id' => $integrationProject->project_id,
                    'report' => $report,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $settings
     *
     * @throws Throwable ошибка API или записи в БД
     */
    public function syncReport(int $projectId, array $settings, string $report, Carbon $from, Carbon $to): void
    {
        $timezone = YandexMetrikaTimezone::calendarTimezone($settings);
        $from = Carbon::parse($from->toDateString(), $timezone);
        $to = Carbon::parse($to->toDateString(), $timezone)->min(Carbon::yesterday($timezone));
        if ($from->gt($to)) {
            return;
        }

        // Reporting API использует календарь счётчика, если не передавать смещение.
        $counterTimezone = $timezone;

        $filters = is_array($settings['filters'] ?? null) ? $settings['filters'] : null;
        $dataMode = (string) ($settings['data_mode'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE);
        $attributionModel = (string) ($settings['attribution_model'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL);
        $goalIds = YandexMetrikaIntegrationSettingsData::normalizeGoalIds($settings['goals'] ?? []);
        $visitsMetric = YandexMetrikaIntegrationSettingsData::VISITS_METRIC_VISITS;

        $this->metrikaService->setupClientFromSettings($settings);

        match ($report) {
            self::GOALS_SEARCH_ENGINES => $this->saveSearchEnginesGoals(
                $projectId,
                $goalIds,
                $from,
                $to,
                $this->metrikaService->fetchSearchEnginesGoalsStats(
                    $from, $to, $goalIds, $filters, $dataMode, $attributionModel, $timezone, $counterTimezone
                ),
            ),
            self::GOALS_UTM => $this->saveUtmGoals($projectId, $settings, $from, $to, $goalIds, $filters, $dataMode, $attributionModel, $timezone, $counterTimezone),
            self::GOALS_CONVERSIONS => $this->replaceGoalConversions(
                $projectId,
                $from,
                $to,
                $this->mapGoalRows($this->metrikaService->fetchConversionsGoalsStats(
                    $from->copy()->startOfMonth(), $to, $goalIds, $filters, $dataMode, $attributionModel, $timezone, $counterTimezone
                )),
            ),
            self::GOALS_DIRECT_SUMMARY => $this->saveDirectSummaryGoals(
                $projectId,
                $from,
                $to,
                $goalIds,
                $filters,
                $dataMode,
                $attributionModel,
                $timezone,
                $counterTimezone,
            ),
            self::VISITS_SEARCH_ENGINES => $this->saveSearchEnginesVisits($projectId, $settings, $from, $to, $visitsMetric, $filters, $dataMode, $attributionModel, $timezone, $counterTimezone),
            self::VISITS_SEARCH_QUERIES => $this->saveSearchQueriesVisits(
                $projectId,
                $visitsMetric,
                $from,
                $to,
                $this->metrikaService->fetchSearchQueriesVisitsStats(
                    $from->copy()->startOfMonth(), $to, $visitsMetric, $filters, $dataMode, $attributionModel, $timezone, $counterTimezone,
                    (string) ($settings['search_queries_minus'] ?? '')
                ),
            ),
            self::VISITS_GEO => $this->saveGeoVisits(
                $projectId,
                $visitsMetric,
                $from,
                $to,
                $this->metrikaService->fetchGeoVisitsStats(
                    $from->copy()->startOfMonth(), $to, $visitsMetric, $filters, $dataMode, $attributionModel, $timezone, $counterTimezone
                ),
            ),
            default => throw new \InvalidArgumentException('Неизвестный отчёт Метрики: '.$report),
        };
    }

    /**
     * @param  list<int>  $goalIds
     * @param  list<array{search_engine: string, month: string, goal_id: int, value: int}>  $rows
     */
    private function saveSearchEnginesGoals(int $projectId, array $goalIds, Carbon $from, Carbon $to, array $rows): void
    {
        $engineTotals = [];
        $byGoal = [];

        foreach ($rows as $row) {
            $day = $row['month'];
            if ($day < $from->toDateString() || $day > $to->toDateString()) {
                continue;
            }

            $monthKey = Carbon::parse($day)->startOfMonth()->toDateString();

            $engineKey = $row['search_engine'].'|'.$day;
            $engineTotals[$engineKey] = ($engineTotals[$engineKey] ?? [
                'search_engine' => $row['search_engine'],
                'month' => $day,
                'value' => 0,
            ]);
            $engineTotals[$engineKey]['value'] += $row['value'];

            // Список целей для Word остаётся одной строкой на месяц.
            $goalKey = $row['search_engine'].'|'.$monthKey.'|'.$row['goal_id'];
            $byGoal[$goalKey] = ($byGoal[$goalKey] ?? 0) + $row['value'];
        }

        DB::transaction(function () use ($projectId, $goalIds, $from, $to, $engineTotals, $byGoal): void {
            $this->repository->zeroSearchEnginesConversionsInRange(
                $projectId,
                $from->toDateString(),
                $to->toDateString(),
            );

            $coveredDays = [];
            foreach ($engineTotals as $row) {
                $coveredDays[$row['month']] = true;
                $this->repository->upsertSearchEnginesConversions(
                    $projectId,
                    $row['search_engine'],
                    $row['month'],
                    $row['value']
                );
            }

            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                if (! isset($coveredDays[$day->toDateString()])) {
                    $this->repository->upsertSearchEnginesConversions($projectId, YandexMetrikaSearchEnginesStats::COVERAGE_ENGINE, $day->toDateString(), 0);
                }
            }

            $names = $this->goalNames($goalIds);
            $engines = [YandexMetrikaSearchEngine::YANDEX->value, YandexMetrikaSearchEngine::GOOGLE->value];

            foreach ($this->monthsInRange($from, $to) as $month) {
                $lastDay = Carbon::parse($month)->endOfMonth()->toDateString();
                $this->repository->invalidateSearchEngineGoalMonth($projectId, $month);
                if ($from->toDateString() > $month || $to->toDateString() < $lastDay) {
                    continue;
                }

                foreach ($engines as $engine) {
                    foreach ($goalIds as $goalId) {
                        $this->repository->upsertSearchEngineGoal(
                            $projectId,
                            $engine,
                            $goalId,
                            $names[$goalId] ?? ('Цель '.$goalId),
                            $month,
                            $byGoal[$engine.'|'.$month.'|'.$goalId] ?? 0
                        );
                    }
                }
            }
        });
    }

    /**
     * @param  list<int>  $goalIds
     * @return array<int, string>
     */
    private function goalNames(array $goalIds): array
    {
        $names = [];
        foreach ($goalIds as $goalId) {
            $names[$goalId] = 'Цель '.$goalId;
        }

        try {
            foreach ($this->metrikaService->listGoalOptions() as $option) {
                $id = (int) ($option['id'] ?? 0);
                if (! isset($names[$id])) {
                    continue;
                }

                $name = trim((string) ($option['name'] ?? ''));
                if ($name !== '') {
                    $names[$id] = $name;
                }
            }
        } catch (Throwable) {
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    private function monthsInRange(Carbon $from, Carbon $to): array
    {
        $months = [];
        $current = $from->copy()->startOfMonth();
        $end = $to->copy()->startOfMonth();

        while ($current->lte($end)) {
            $months[] = $current->toDateString();
            $current->addMonth();
        }

        return $months;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  list<int>  $goalIds
     * @param  array<string, mixed>|null  $filters
     */
    private function saveUtmGoals(
        int $projectId,
        array $settings,
        Carbon $from,
        Carbon $to,
        array $goalIds,
        ?array $filters,
        string $dataMode,
        string $attributionModel,
        ?string $timezone,
        ?string $counterTimezone,
    ): void {
        $utmFilterMode = YandexMetrikaIntegrationSettingsData::normalizeUtmFilterMode($settings['utm_filter_mode'] ?? null);
        $utmValue = trim((string) ($settings['utm_'.$utmFilterMode] ?? ''));

        $rows = $this->metrikaService->fetchUtmGoalsStats(
            $from, $to, $goalIds, $utmFilterMode, $utmValue, $filters, $dataMode, $attributionModel, $timezone, $counterTimezone
        );

        $dbRows = [];
        foreach ($rows as $row) {
            if (($row['value'] ?? 0) <= 0) {
                continue;
            }

            $source = trim((string) ($row['utm_source'] ?? ''));
            $campaign = trim((string) ($row['utm_campaign'] ?? ''));

            $goalName = trim((string) ($row['goal_name'] ?? ''));
            $dbRow = [
                'goal_name' => $goalName !== '' ? $goalName : 'Цель',
                'achieved_date' => $row['date'],
                'utm_source' => $source !== '' ? $source : null,
                'utm_medium' => null,
                'utm_campaign' => $campaign !== '' ? $campaign : null,
                'utm_content' => null,
                'utm_term' => null,
            ];

            for ($i = 0; $i < $row['value']; $i++) {
                $dbRows[] = $dbRow;
            }
        }

        $this->repository->replaceGoalUtmRows($projectId, $from->format('Y-m-d'), $to->format('Y-m-d'), $dbRows);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>|null  $filters
     */
    private function saveSearchEnginesVisits(
        int $projectId,
        array $settings,
        Carbon $from,
        Carbon $to,
        string $visitsMetric,
        ?array $filters,
        string $dataMode,
        string $attributionModel,
        ?string $timezone,
        ?string $counterTimezone,
    ): void {
        [$searchEnginesAll, $searchEngineIds] = YandexMetrikaIntegrationSettingsData::resolveSearchEnginesSelection(collect($settings));

        $rows = $this->metrikaService->fetchSearchEnginesVisitsStats(
            $from, $to, $visitsMetric, $filters, $dataMode, $attributionModel, $timezone, $counterTimezone, $searchEnginesAll, $searchEngineIds
        );

        DB::transaction(function () use ($projectId, $from, $to, $rows): void {
            $this->repository->zeroSearchEnginesVisitsInRange($projectId, $from->toDateString(), $to->toDateString());

            $coveredDays = [];
            foreach ($rows as $row) {
                if ($row['month'] < $from->toDateString() || $row['month'] > $to->toDateString()) {
                    continue;
                }

                $this->repository->upsertSearchEnginesVisits($projectId, $row['search_engine'], $row['month'], $row['value']);
                $coveredDays[$row['month']] = true;
            }
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                if (! isset($coveredDays[$day->toDateString()])) {
                    $this->repository->upsertSearchEnginesVisits($projectId, YandexMetrikaSearchEnginesStats::COVERAGE_ENGINE, $day->toDateString(), 0);
                }
            }
        });
    }

    /**
     * @param  list<array{phrase: string, month: string, value: int}>  $rows
     */
    private function saveSearchQueriesVisits(int $projectId, string $visitsMetric, Carbon $from, Carbon $to, array $rows): void
    {
        [$fromMonth, $toMonth] = $this->monthBounds($from, $to);
        DB::transaction(function () use ($projectId, $fromMonth, $toMonth, $visitsMetric, $rows): void {
            $this->repository->zeroSearchQueriesMetricInMonths($projectId, $fromMonth, $toMonth, $visitsMetric);

            foreach ($rows as $row) {
                if ($row['month'] >= $fromMonth && $row['month'] <= $toMonth) {
                    $this->repository->upsertSearchQueriesVisits($projectId, $row['phrase'], $row['month'], $visitsMetric, $row['value']);
                }
            }
        });
    }

    /**
     * @param  list<array{city: string, month: string, value: int}>  $rows
     */
    private function saveGeoVisits(int $projectId, string $visitsMetric, Carbon $from, Carbon $to, array $rows): void
    {
        [$fromMonth, $toMonth] = $this->monthBounds($from, $to);
        DB::transaction(function () use ($projectId, $fromMonth, $toMonth, $visitsMetric, $rows): void {
            $this->repository->zeroGeoMetricInMonths($projectId, $fromMonth, $toMonth, $visitsMetric);

            foreach ($rows as $row) {
                if ($row['month'] >= $fromMonth && $row['month'] <= $toMonth) {
                    $this->repository->upsertVisitsGeo($projectId, $row['city'], $row['month'], $visitsMetric, $row['value']);
                }
            }
        });
    }

    /** @param  list<array{goal_name: string, month: string, conversions: int}>  $rows */
    private function replaceGoalConversions(int $projectId, Carbon $from, Carbon $to, array $rows): void
    {
        [$fromMonth, $toMonth] = $this->monthBounds($from, $to);
        $rows = array_values(array_filter($rows, fn (array $row): bool => $row['month'] >= $fromMonth && $row['month'] <= $toMonth));

        DB::transaction(function () use ($projectId, $fromMonth, $toMonth, $rows): void {
            $this->repository->deleteGoalConversionsInMonths($projectId, $fromMonth, $toMonth);
            $this->repository->upsertGoalConversions($projectId, $rows);
        });
    }

    /** @return array{string, string} */
    private function monthBounds(Carbon $from, Carbon $to): array
    {
        return [$from->copy()->startOfMonth()->toDateString(), $to->copy()->startOfMonth()->toDateString()];
    }

    /**
     * @param  list<int>  $goalIds
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     */
    private function saveDirectSummaryGoals(
        int $projectId,
        Carbon $from,
        Carbon $to,
        array $goalIds,
        ?array $filters,
        string $dataMode,
        string $attributionModel,
        ?string $timezone,
        ?string $counterTimezone,
    ): void {
        // Сначала оба ответа Метрики. Ошибка API не должна стирать уже сохранённые цифры.
        $summaryRows = $this->mapGoalRows($this->metrikaService->fetchDirectSummaryGoalsStats(
            $from, $to, $goalIds, $filters, $dataMode, $attributionModel, $timezone, $counterTimezone
        ));
        $summaryRows = array_values(array_filter(
            $summaryRows,
            fn (array $row): bool => $row['month'] >= $from->toDateString() && $row['month'] <= $to->toDateString(),
        ));
        $campaignRows = array_map(
            fn (array $row) => [
                'goal_name' => $row['goal_name'],
                'campaign_id' => $row['campaign_id'],
                'campaign_name' => $row['campaign_name'],
                'month' => $row['month'],
                'conversions' => $row['value'],
            ],
            $this->metrikaService->fetchDirectSummaryGoalsByCampaignStats(
                $from->copy()->startOfMonth(), $to, $goalIds, $filters, $dataMode, $attributionModel, $timezone, $counterTimezone
            ),
        );
        [$fromMonth, $toMonth] = $this->monthBounds($from, $to);
        $campaignRows = array_values(array_filter($campaignRows, fn (array $row): bool => $row['month'] >= $fromMonth && $row['month'] <= $toMonth));

        DB::transaction(function () use ($projectId, $from, $to, $fromMonth, $toMonth, $summaryRows, $campaignRows): void {
            $this->repository->deleteGoalDirectSummaryInRange(
                $projectId,
                $from->toDateString(),
                $to->toDateString(),
            );

            $this->repository->upsertGoalDirectSummary($projectId, $summaryRows);
            $this->repository->deleteGoalDirectCampaignsInMonths($projectId, $fromMonth, $toMonth);
            $this->repository->upsertGoalDirectCampaigns($projectId, $campaignRows);
        });
    }

    /**
     * @param  list<array{goal_name: string, month: string, value: int}>  $rows
     * @return list<array{goal_name: string, month: string, conversions: int}>
     */
    private function mapGoalRows(array $rows): array
    {
        return array_map(fn (array $row) => [
            'goal_name' => $row['goal_name'],
            'month' => $row['month'],
            'conversions' => $row['value'],
        ], $rows);
    }
}
