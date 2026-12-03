<?php

namespace App\Services;

use App\Contracts\YandexMetrikaClientInterface;
use App\Data\IntegrationSettings\YandexMetrikaIntegrationSettingsData;
use App\Data\YandexMetrika\GoalDTO;
use App\Data\YandexMetrika\VisitReportDTO;
use App\Enums\YandexMetrikaSearchEngine;
use App\Factories\YandexMetrikaClientFactory;
use App\Repositories\AgencyRepository;
use App\Support\YandexMetrikaTimezone;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Log;
use Src\Domain\YandexMetrika\SearchEnginesDisplayList;
use Src\Domain\YandexMetrika\SearchPhraseNormalizer;
use Src\Domain\YandexMetrika\SearchQueriesMinusList;
use Src\Domain\YandexMetrika\YandexMetrikaFiltersBuilder;
use Src\Domain\YandexMetrika\YandexMetrikaUtmFilterBuilder;

class YandexMetrikaService
{
    private ?YandexMetrikaClientInterface $client = null;

    public function __construct(
        private readonly YandexMetrikaClientFactory $clientFactory,
        private readonly YandexMetrikaFiltersBuilder $filtersBuilder,
        private readonly AgencyRepository $agencyRepository,
        private readonly YandexMetrikaUtmFilterBuilder $utmFilterBuilder = new YandexMetrikaUtmFilterBuilder
    ) {}

    /**
     * Инициализация клиента с токеном и ID счетчика
     */
    public function setupClient(string $token, string $clientLogin, ?int $counterId = null): void
    {
        $this->client = $this->clientFactory->create($token, $clientLogin, $counterId);
    }

    private function getClient(): YandexMetrikaClientInterface
    {
        if ($this->client === null) {
            throw new \RuntimeException('YandexMetrikaClient not initialized. Call setupClient() first.');
        }

        return $this->client;
    }

    /**
     * Получить список целей счетчика
     *
     * @return Collection<GoalDTO>
     *
     * @throws \Exception
     */
    public function getGoals(): Collection
    {
        try {
            $response = $this->getClient()->getGoals();

            return collect($response['goals'] ?? [])
                ->map(fn ($goal) => new GoalDTO(
                    $goal['id'],
                    $goal['name'],
                    $goal['type'],
                    $goal['default_price'],
                    $goal['is_retargeting'],
                    $goal['goal_source'],
                    $goal['is_favorite'],
                    $goal['status'],
                    $goal['depth'],
                ));

        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e);
            throw new \Exception('Failed to get goals', 0, $e);
        }
    }

    /**
     * Получить отчет по визитам с группировкой
     *
     * @param  array  $dimensions  Поля для группировки (например: ['ym:s:date', 'ym:s:regionCountry'])
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     *
     * @throws \Exception
     */
    public function getVisitsReport(
        Carbon $startDate,
        Carbon $endDate,
        array $dimensions = ['ym:s:date'],
        ?array $filters = null,
        string $dataMode = YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
        ?string $timezone = null,
        ?string $counterTimezone = null
    ): VisitReportDTO {
        $this->validateDateRange($startDate, $endDate);

        try {
            $params = $this->applyReportFilters([
                'date1' => $startDate->format('Y-m-d'),
                'date2' => $endDate->format('Y-m-d'),
                'metrics' => 'ym:s:visits,ym:s:users',
                'dimensions' => implode(',', $dimensions),
            ], $filters, $dataMode);
            $params = $this->applyReportTimezone($params, $timezone, $startDate, $counterTimezone);

            $response = $this->getClient()->getVisitsReport($params);

            return new VisitReportDTO(
                startDate: Carbon::parse($response['query']['date1']),
                endDate: Carbon::parse($response['query']['date2']),
                visits: (int) $response['totals'][0],
                users: (int) $response['totals'][1],
                queryParams: $response['query'],
                totals: $response['totals'],
                minValues: $response['min'],
                maxValues: $response['max']
            );

        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e, [
                'start' => $startDate->toDateString(),
                'end' => $endDate->toDateString(),
            ]);
            throw new \Exception('Failed to get visits report', 0, $e);
        }
    }

    /**
     * Получить данные по достижениям цели
     *
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     *
     * @throws \Exception
     */
    public function getGoalAchievements(
        int $goalId,
        array $params = [],
        ?array $filters = null,
        string $dataMode = YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
        ?string $timezone = null,
        ?string $counterTimezone = null
    ): array {
        try {
            $params = $this->applyReportFilters($params, $filters, $dataMode);
            $at = isset($params['date1'])
                ? Carbon::parse((string) $params['date1'])
                : Carbon::now();

            return $this->getClient()->getGoalAchievements(
                $goalId,
                $this->applyReportTimezone($params, $timezone, $at, $counterTimezone)
            );
        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e, ['goal_id' => $goalId]);
            throw new \Exception('Failed to get goal achievements', 0, $e);
        }
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function listGoalOptions(): array
    {
        $response = $this->getClient()->getGoals();
        $options = [];

        foreach ($response['goals'] ?? [] as $goal) {
            $id = (int) ($goal['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $options[] = [
                'id' => $id,
                'name' => (string) ($goal['name'] ?? ('Цель '.$id)),
            ];
        }

        return $options;
    }

    /**
     * Список корневых ПС (ym:s:searchEngineRoot) за период.
     *
     * @return list<array{id: string, name: string}>
     */
    public function listSearchEngineRootOptions(?Carbon $dateFrom = null, ?Carbon $dateTo = null): array
    {
        $dateTo ??= Carbon::yesterday();
        $dateFrom ??= $dateTo->copy()->subDays(29);

        if ($dateFrom->isAfter($dateTo)) {
            throw new \InvalidArgumentException('Start date must be before end date');
        }

        try {
            $params = $this->applyReportFilters([
                'date1' => $dateFrom->format('Y-m-d'),
                'date2' => $dateTo->format('Y-m-d'),
                'metrics' => 'ym:s:visits',
                'dimensions' => SearchEnginesDisplayList::SEARCH_ENGINE_ROOT_DIMENSION,
                'filters' => "ym:s:trafficSource=='organic'",
                'limit' => 10000,
            ], null, YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE);

            $response = $this->getClient()->getVisitsReport($params);
            $options = [];
            $seen = [];

            foreach ($response['data'] ?? [] as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $dimensions = is_array($row['dimensions'] ?? null) ? $row['dimensions'] : [];
                $dim = is_array($dimensions[0] ?? null) ? $dimensions[0] : [];
                $id = trim((string) ($dim['id'] ?? ''));
                $name = trim((string) ($dim['name'] ?? ''));

                if ($id === '' || isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;
                $options[] = [
                    'id' => $id,
                    'name' => $name !== '' ? $name : $id,
                ];
            }

            usort(
                $options,
                static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name'])
            );

            return $options;
        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e, [
                'start' => $dateFrom->toDateString(),
                'end' => $dateTo->toDateString(),
            ]);
            throw new \Exception('Failed to list search engine root options', 0, $e);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function countSearchEnginesGoalsForDate(array $settings, Carbon $date): int
    {
        $this->setupClientFromSettings($settings);

        $rows = $this->fetchSearchEnginesGoalsStats(
            $date,
            $date,
            YandexMetrikaIntegrationSettingsData::normalizeGoalIds($settings['goals'] ?? []),
            YandexMetrikaIntegrationSettingsData::normalizeGoalsMetric($settings['goals_metric'] ?? null),
            is_array($settings['filters'] ?? null) ? $settings['filters'] : null,
            (string) ($settings['data_mode'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE),
            (string) ($settings['attribution_model'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL),
            null,
            filled($settings['counter_time_zone'] ?? null) ? (string) $settings['counter_time_zone'] : null
        );

        return array_sum(array_column($rows, 'value'));
    }

    /**
     * @param  list<int|string>  $goalIds
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     * @return list<array{search_engine: string, month: string, goal_id: int, value: int}>
     */
    public function fetchSearchEnginesGoalsStats(
        Carbon $dateFrom,
        Carbon $dateTo,
        array $goalIds,
        string $goalsMetric = YandexMetrikaIntegrationSettingsData::DEFAULT_GOALS_METRIC,
        ?array $filters = null,
        string $dataMode = YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
        string $attributionModel = YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL,
        ?string $timezone = null,
        ?string $counterTimezone = null
    ): array {
        if ($dateFrom->isAfter($dateTo)) {
            throw new \InvalidArgumentException('Start date must be before end date');
        }

        $normalizedGoalIds = YandexMetrikaIntegrationSettingsData::normalizeGoalIds($goalIds);
        if ($normalizedGoalIds === []) {
            throw new \InvalidArgumentException('Выберите хотя бы одну цель');
        }

        $metricName = YandexMetrikaIntegrationSettingsData::normalizeGoalsMetric($goalsMetric) === YandexMetrikaIntegrationSettingsData::GOALS_METRIC_GOAL_REACHES
            ? 'reaches'
            : 'visits';
        $metrics = implode(',', array_map(
            fn (int $id) => 'ym:s:goal'.$id.$metricName,
            $normalizedGoalIds
        ));

        // Как отчёт «Поисковые системы» / preset search_engines: корень ПС + organic + день.
        $engineDimension = SearchEnginesDisplayList::SEARCH_ENGINE_ROOT_DIMENSION;
        $dimensions = $engineDimension.',ym:s:date';

        try {
            $aggregated = [];

            foreach ($this->monthSlices($dateFrom, $dateTo) as [$sliceFrom, $sliceTo]) {
                $params = $this->applyReportFilters([
                    'date1' => $sliceFrom->format('Y-m-d'),
                    'date2' => $sliceTo->format('Y-m-d'),
                    'metrics' => $metrics,
                    'dimensions' => $dimensions,
                    'filters' => "ym:s:<attribution>TrafficSource=='organic'",
                    'limit' => 10000,
                ], $filters, $dataMode);
                $params = $this->applyReportAttribution($params, $attributionModel);
                $params = $this->applyReportTimezone($params, $timezone, $sliceFrom, $counterTimezone);

                $response = $this->getClient()->getVisitsReport($params);
                foreach ($this->aggregateSearchEnginesGoalRows($response, $sliceFrom, $normalizedGoalIds) as $row) {
                    $key = $row['search_engine'].'|'.$row['month'].'|'.$row['goal_id'];
                    if (! isset($aggregated[$key])) {
                        $aggregated[$key] = $row;

                        continue;
                    }
                    $aggregated[$key]['value'] += $row['value'];
                }
            }

            return array_values($aggregated);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e, [
                'start' => $dateFrom->toDateString(),
                'end' => $dateTo->toDateString(),
                'goals' => $normalizedGoalIds,
            ]);
            throw new \Exception('Failed to get search engines goals report', 0, $e);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function countSearchEnginesVisitsForDate(array $settings, Carbon $date): int
    {
        $this->setupClientFromSettings($settings);

        [$searchEnginesAll, $searchEngineIds] = YandexMetrikaIntegrationSettingsData::resolveSearchEnginesSelection(
            collect($settings)
        );

        $rows = $this->fetchSearchEnginesVisitsStats(
            $date,
            $date,
            YandexMetrikaIntegrationSettingsData::normalizeVisitsMetric($settings['visits_metric'] ?? null),
            is_array($settings['filters'] ?? null) ? $settings['filters'] : null,
            (string) ($settings['data_mode'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE),
            (string) ($settings['attribution_model'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL),
            null,
            filled($settings['counter_time_zone'] ?? null) ? (string) $settings['counter_time_zone'] : null,
            $searchEnginesAll,
            $searchEngineIds
        );

        return array_sum(array_column($rows, 'value'));
    }

    /**
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     * @param  list<string>  $searchEngineIds
     * @return list<array{search_engine: string, search_engine_label: string, month: string, value: int}>
     */
    public function fetchSearchEnginesVisitsStats(
        Carbon $dateFrom,
        Carbon $dateTo,
        string $visitsMetric = YandexMetrikaIntegrationSettingsData::DEFAULT_VISITS_METRIC,
        ?array $filters = null,
        string $dataMode = YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
        string $attributionModel = YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL,
        ?string $timezone = null,
        ?string $counterTimezone = null,
        bool $searchEnginesAll = true,
        array $searchEngineIds = []
    ): array {
        if ($dateFrom->isAfter($dateTo)) {
            throw new \InvalidArgumentException('Start date must be before end date');
        }

        $normalizedMetric = YandexMetrikaIntegrationSettingsData::normalizeVisitsMetric($visitsMetric);
        $metrics = $normalizedMetric === YandexMetrikaIntegrationSettingsData::VISITS_METRIC_USERS
            ? 'ym:s:users'
            : 'ym:s:visits';

        $engineRootDimension = SearchEnginesDisplayList::SEARCH_ENGINE_ROOT_DIMENSION;
        $dimensions = $engineRootDimension.',ym:s:date';

        try {
            $aggregated = [];

            foreach ($this->monthSlices($dateFrom, $dateTo) as [$sliceFrom, $sliceTo]) {
                $params = [
                    'date1' => $sliceFrom->format('Y-m-d'),
                    'date2' => $sliceTo->format('Y-m-d'),
                    'metrics' => $metrics,
                    'dimensions' => $dimensions,
                    'limit' => 10000,
                ];

                $searchEngineFilter = SearchEnginesDisplayList::buildSearchEngineRootFilter(
                    $searchEnginesAll,
                    YandexMetrikaIntegrationSettingsData::normalizeSearchEngineIds($searchEngineIds)
                );
                if ($searchEngineFilter !== null) {
                    $params['filters'] = $searchEngineFilter;
                }

                $params = $this->applyReportFilters($params, $filters, $dataMode);
                $params = $this->applyReportAttribution($params, $attributionModel);
                $params = $this->applyReportTimezone($params, $timezone, $sliceFrom, $counterTimezone);

                $response = $this->getClient()->getVisitsReport($params);
                foreach ($this->aggregateSearchEnginesVisitsRows($response, $sliceFrom) as $row) {
                    $key = $row['search_engine'].'|'.$row['month'];
                    if (! isset($aggregated[$key])) {
                        $aggregated[$key] = $row;

                        continue;
                    }
                    $aggregated[$key]['value'] += $row['value'];
                }
            }

            return array_values($aggregated);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e, [
                'start' => $dateFrom->toDateString(),
                'end' => $dateTo->toDateString(),
                'visits_metric' => $normalizedMetric,
            ]);
            throw new \Exception('Failed to get search engines visits report', 0, $e);
        }
    }

    /**
     * Уникальные посетители «Поисковые системы» за весь период одним числом (не сумма дней).
     *
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     * @param  list<string>  $searchEngineIds
     */
    public function fetchSearchEnginesUsersPeriodTotal(
        Carbon $dateFrom,
        Carbon $dateTo,
        ?array $filters = null,
        string $dataMode = YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
        string $attributionModel = YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL,
        ?string $timezone = null,
        ?string $counterTimezone = null,
        bool $searchEnginesAll = true,
        array $searchEngineIds = []
    ): int {
        if ($dateFrom->isAfter($dateTo)) {
            throw new \InvalidArgumentException('Start date must be before end date');
        }

        try {
            $params = [
                'date1' => $dateFrom->format('Y-m-d'),
                'date2' => $dateTo->format('Y-m-d'),
                'metrics' => 'ym:s:users',
                'limit' => 1,
            ];

            $searchEngineFilter = SearchEnginesDisplayList::buildSearchEngineRootFilter(
                $searchEnginesAll,
                YandexMetrikaIntegrationSettingsData::normalizeSearchEngineIds($searchEngineIds)
            );
            if ($searchEngineFilter !== null) {
                $params['filters'] = $searchEngineFilter;
            }

            $params = $this->applyReportFilters($params, $filters, $dataMode);
            $params = $this->applyReportAttribution($params, $attributionModel);
            $params = $this->applyReportTimezone($params, $timezone, $dateFrom, $counterTimezone);

            $response = $this->getClient()->getVisitsReport($params);
            $totals = is_array($response['totals'] ?? null) ? $response['totals'] : [];

            return (int) ($totals[0] ?? 0);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e, [
                'start' => $dateFrom->toDateString(),
                'end' => $dateTo->toDateString(),
            ]);
            throw new \Exception('Failed to get search engines users period total', 0, $e);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function countSearchQueriesVisitsForDate(array $settings, Carbon $date): int
    {
        $this->setupClientFromSettings($settings);

        $rows = $this->fetchSearchQueriesVisitsStats(
            $date,
            $date,
            YandexMetrikaIntegrationSettingsData::normalizeVisitsMetric($settings['visits_metric'] ?? null),
            is_array($settings['filters'] ?? null) ? $settings['filters'] : null,
            (string) ($settings['data_mode'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE),
            (string) ($settings['attribution_model'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL),
            null,
            filled($settings['counter_time_zone'] ?? null) ? (string) $settings['counter_time_zone'] : null,
            (string) ($settings['search_queries_minus'] ?? '')
        );

        return array_sum(array_column($rows, 'value'));
    }

    /**
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     * @return list<array{phrase: string, month: string, visits: int, visitors: int, value: int}>
     */
    public function fetchSearchQueriesVisitsStats(
        Carbon $dateFrom,
        Carbon $dateTo,
        string $visitsMetric = YandexMetrikaIntegrationSettingsData::DEFAULT_VISITS_METRIC,
        ?array $filters = null,
        string $dataMode = YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
        string $attributionModel = YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL,
        ?string $timezone = null,
        ?string $counterTimezone = null,
        string $searchQueriesMinus = ''
    ): array {
        if ($dateFrom->isAfter($dateTo)) {
            throw new \InvalidArgumentException('Start date must be before end date');
        }

        $normalizedMetric = YandexMetrikaIntegrationSettingsData::normalizeVisitsMetric($visitsMetric);
        $metrics = $normalizedMetric === YandexMetrikaIntegrationSettingsData::VISITS_METRIC_USERS
            ? 'ym:s:users'
            : 'ym:s:visits';

        $includeMonth = $dateFrom->format('Y-m') !== $dateTo->format('Y-m');
        $phraseDimension = SearchQueriesMinusList::SEARCH_PHRASE_DIMENSION;
        $dimensions = $includeMonth
            ? $phraseDimension.',ym:s:month'
            : $phraseDimension;

        try {
            $params = [
                'date1' => $dateFrom->format('Y-m-d'),
                'date2' => $dateTo->format('Y-m-d'),
                'metrics' => $metrics,
                'dimensions' => $dimensions,
                'limit' => 10000,
            ];

            $minusFilter = SearchQueriesMinusList::buildFilter($searchQueriesMinus);
            if ($minusFilter !== null) {
                $params['filters'] = $minusFilter;
            }

            $params = $this->applyReportFilters($params, $filters, $dataMode);
            $params = $this->applyReportAttribution($params, $attributionModel);
            $params = $this->applyReportTimezone($params, $timezone, $dateFrom, $counterTimezone);

            $response = $this->getClient()->getVisitsReport($params);

            return $this->aggregateSearchQueriesVisitsRows(
                $response,
                $dateFrom,
                $includeMonth,
                $normalizedMetric
            );
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e, [
                'start' => $dateFrom->toDateString(),
                'end' => $dateTo->toDateString(),
                'visits_metric' => $normalizedMetric,
            ]);
            throw new \Exception('Failed to get search queries visits report', 0, $e);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function countGeoVisitsForDate(array $settings, Carbon $date): int
    {
        $this->setupClientFromSettings($settings);

        $rows = $this->fetchGeoVisitsStats(
            $date,
            $date,
            YandexMetrikaIntegrationSettingsData::normalizeVisitsMetric($settings['visits_metric'] ?? null),
            is_array($settings['filters'] ?? null) ? $settings['filters'] : null,
            (string) ($settings['data_mode'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE),
            (string) ($settings['attribution_model'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL),
            null,
            filled($settings['counter_time_zone'] ?? null) ? (string) $settings['counter_time_zone'] : null
        );

        return array_sum(array_column($rows, 'value'));
    }

    /**
     * Переходы из отчёта «География» (preset geo_country, группировка по городу).
     *
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     * @return list<array{city: string, month: string, visits: int, visitors: int, value: int}>
     */
    public function fetchGeoVisitsStats(
        Carbon $dateFrom,
        Carbon $dateTo,
        string $visitsMetric = YandexMetrikaIntegrationSettingsData::DEFAULT_VISITS_METRIC,
        ?array $filters = null,
        string $dataMode = YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
        string $attributionModel = YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL,
        ?string $timezone = null,
        ?string $counterTimezone = null
    ): array {
        if ($dateFrom->isAfter($dateTo)) {
            throw new \InvalidArgumentException('Start date must be before end date');
        }

        $normalizedMetric = YandexMetrikaIntegrationSettingsData::normalizeVisitsMetric($visitsMetric);
        $metrics = $normalizedMetric === YandexMetrikaIntegrationSettingsData::VISITS_METRIC_USERS
            ? 'ym:s:users'
            : 'ym:s:visits';

        $includeMonth = $dateFrom->format('Y-m') !== $dateTo->format('Y-m');
        $cityDimension = 'ym:s:regionCity';
        $dimensions = $includeMonth
            ? $cityDimension.',ym:s:month'
            : $cityDimension;

        try {
            $params = $this->applyReportFilters([
                'date1' => $dateFrom->format('Y-m-d'),
                'date2' => $dateTo->format('Y-m-d'),
                'metrics' => $metrics,
                'dimensions' => $dimensions,
                'limit' => 10000,
                'lang' => 'ru',
            ], $filters, $dataMode);
            $params = $this->applyReportAttribution($params, $attributionModel);
            $params = $this->applyReportTimezone($params, $timezone, $dateFrom, $counterTimezone);

            $response = $this->getClient()->getVisitsReport($params);

            return $this->aggregateGeoVisitsRows(
                $response,
                $dateFrom,
                $includeMonth,
                $normalizedMetric
            );
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e, [
                'start' => $dateFrom->toDateString(),
                'end' => $dateTo->toDateString(),
                'visits_metric' => $normalizedMetric,
            ]);
            throw new \Exception('Failed to get geography visits report', 0, $e);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function countUtmGoalsForDate(array $settings, Carbon $date): int
    {
        $this->setupClientFromSettings($settings);

        $rows = $this->fetchUtmGoalsStats(
            $date,
            $date,
            YandexMetrikaIntegrationSettingsData::normalizeGoalIds($settings['goals'] ?? []),
            YandexMetrikaIntegrationSettingsData::normalizeGoalsMetric($settings['goals_metric'] ?? null),
            YandexMetrikaIntegrationSettingsData::normalizeUtmFilterMode($settings['utm_filter_mode'] ?? null),
            $this->activeUtmValue($settings),
            is_array($settings['filters'] ?? null) ? $settings['filters'] : null,
            (string) ($settings['data_mode'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE),
            (string) ($settings['attribution_model'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL),
            null,
            filled($settings['counter_time_zone'] ?? null) ? (string) $settings['counter_time_zone'] : null
        );

        return array_sum(array_column($rows, 'value'));
    }

    /**
     * @param  list<int|string>  $goalIds
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     * @return list<array{utm_source: string, utm_campaign: string, date: string, value: int}>
     */
    public function fetchUtmGoalsStats(
        Carbon $dateFrom,
        Carbon $dateTo,
        array $goalIds,
        string $goalsMetric = YandexMetrikaIntegrationSettingsData::DEFAULT_GOALS_METRIC,
        string $utmFilterMode = YandexMetrikaIntegrationSettingsData::DEFAULT_UTM_FILTER_MODE,
        string $utmValue = '',
        ?array $filters = null,
        string $dataMode = YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
        string $attributionModel = YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL,
        ?string $timezone = null,
        ?string $counterTimezone = null
    ): array {
        if ($dateFrom->isAfter($dateTo)) {
            throw new \InvalidArgumentException('Start date must be before end date');
        }

        $normalizedGoalIds = YandexMetrikaIntegrationSettingsData::normalizeGoalIds($goalIds);
        if ($normalizedGoalIds === []) {
            throw new \InvalidArgumentException('Выберите хотя бы одну цель');
        }

        $metricName = YandexMetrikaIntegrationSettingsData::normalizeGoalsMetric($goalsMetric) === YandexMetrikaIntegrationSettingsData::GOALS_METRIC_GOAL_REACHES
            ? 'reaches'
            : 'visits';
        $metrics = implode(',', array_map(
            fn (int $id) => 'ym:s:goal'.$id.$metricName,
            $normalizedGoalIds
        ));

        // Цель + source + campaign: имя цели нужно для «Статистики по обращениям».
        $dimensions = 'ym:s:goal,ym:s:<attribution>UTMSource,ym:s:<attribution>UTMCampaign,ym:s:date';

        try {
            $params = $this->applyReportFilters([
                'date1' => $dateFrom->format('Y-m-d'),
                'date2' => $dateTo->format('Y-m-d'),
                'metrics' => $metrics,
                'dimensions' => $dimensions,
                'limit' => 10000,
            ], $filters, $dataMode);

            $utmFilter = $this->utmFilterBuilder->build($utmFilterMode, $utmValue);
            if ($utmFilter !== null) {
                $existing = trim((string) ($params['filters'] ?? ''));
                $params['filters'] = $existing === ''
                    ? $utmFilter
                    : '('.$existing.') AND ('.$utmFilter.')';
            }

            $params = $this->applyReportAttribution($params, $attributionModel);
            $params = $this->applyReportTimezone($params, $timezone, $dateFrom, $counterTimezone);

            $response = $this->getClient()->getVisitsReport($params);
            $response['data'] = $this->filterGoalDimensionRowsByIds(
                is_array($response['data'] ?? null) ? $response['data'] : [],
                $normalizedGoalIds
            );

            return $this->aggregateUtmGoalRows($response);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e, [
                'start' => $dateFrom->toDateString(),
                'end' => $dateTo->toDateString(),
                'goals' => $normalizedGoalIds,
                'utm_mode' => $utmFilterMode,
            ]);
            throw new \Exception('Failed to get UTM goals report', 0, $e);
        }
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<array{goal_name: string, utm_source: string, utm_campaign: string, date: string, value: int}>
     */
    private function aggregateUtmGoalRows(array $response): array
    {
        $aggregated = [];

        foreach ($response['data'] ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $dimensions = is_array($row['dimensions'] ?? null) ? $row['dimensions'] : [];
            $goalDim = is_array($dimensions[0] ?? null) ? $dimensions[0] : [];
            $goalName = trim((string) ($goalDim['name'] ?? ''));
            if ($goalName === '') {
                $goalId = trim((string) ($goalDim['id'] ?? ''));
                $goalName = $goalId !== '' ? 'Цель '.$goalId : 'Цель';
            }
            $sourceVal = is_array($dimensions[1] ?? null)
                ? (string) ($dimensions[1]['name'] ?? '')
                : '';
            $campaignVal = is_array($dimensions[2] ?? null)
                ? (string) ($dimensions[2]['name'] ?? '')
                : '';
            $dateVal = is_array($dimensions[3] ?? null)
                ? (string) ($dimensions[3]['name'] ?? '')
                : '';
            $metrics = is_array($row['metrics'] ?? null) ? $row['metrics'] : [];
            $value = (int) round(array_sum(array_map('floatval', $metrics)));

            $key = $goalName.'|'.$sourceVal.'|'.$campaignVal.'|'.$dateVal;
            if (! isset($aggregated[$key])) {
                $aggregated[$key] = [
                    'goal_name' => $goalName,
                    'utm_source' => $sourceVal,
                    'utm_campaign' => $campaignVal,
                    'date' => $dateVal,
                    'value' => 0,
                ];
            }

            $aggregated[$key]['value'] += $value;
        }

        return array_values($aggregated);
    }

    private function activeUtmValue(array $settings): string
    {
        $mode = YandexMetrikaIntegrationSettingsData::normalizeUtmFilterMode($settings['utm_filter_mode'] ?? null);

        return trim((string) ($settings['utm_'.$mode] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function setupClientFromSettings(array $settings): void
    {
        $token = trim((string) ($settings['oauth_token'] ?? ''));
        $login = trim((string) ($settings['oauth_yandex_login'] ?? ''));
        $counterId = (int) ($settings['counter_id'] ?? 0);

        $this->setupClient($token, $login, $counterId > 0 ? $counterId : null);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     * @return array<string, mixed>
     */
    private function applyReportFilters(array $params, ?array $filters, string $dataMode): array
    {
        $built = $this->filtersBuilder->build($filters, $dataMode);
        if ($built === null) {
            return $params;
        }

        $existing = trim((string) ($params['filters'] ?? ''));
        $params['filters'] = $existing === ''
            ? $built
            : '('.$existing.') AND ('.$built.')';

        return $params;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function applyReportTimezone(
        array $params,
        ?string $timezone,
        Carbon $at,
        ?string $counterTimezone = null
    ): array {
        $offset = YandexMetrikaTimezone::offsetIfDiffers(
            $timezone ?? $this->resolveTimezone(),
            $counterTimezone,
            $at
        );

        if ($offset !== null) {
            $params['timezone'] = $offset;
        }

        return $params;
    }

    private function resolveTimezone(?string $timezone = null): string
    {
        if ($timezone !== null && $timezone !== '') {
            return $timezone;
        }

        $agencyId = session('current_agency_id') ?? Auth::user()?->agencies()->first()?->id;

        if ($agencyId) {
            $agencyTimezone = $this->agencyRepository->getTimeZone((int) $agencyId);

            if ($agencyTimezone !== null) {
                return $agencyTimezone;
            }
        }

        return (string) config('app.timezone', 'UTC');
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function applyReportAttribution(array $params, string $attributionModel): array
    {
        $attribution = trim($attributionModel);
        if ($attribution !== '') {
            $params['attribution'] = $attribution;
        }

        return $params;
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  list<int>  $goalIds
     * @return list<array{search_engine: string, month: string, goal_id: int, value: int}>
     */
    private function aggregateSearchEnginesGoalRows(
        array $response,
        Carbon $fallbackDate,
        array $goalIds
    ): array {
        $aggregated = [];

        foreach ($response['data'] ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $dimensions = is_array($row['dimensions'] ?? null) ? $row['dimensions'] : [];
            $engineName = is_array($dimensions[0] ?? null)
                ? (string) ($dimensions[0]['name'] ?? '')
                : '';
            $dayName = is_array($dimensions[1] ?? null)
                ? (string) ($dimensions[1]['name'] ?? $dimensions[1]['id'] ?? '')
                : '';
            $metrics = is_array($row['metrics'] ?? null) ? $row['metrics'] : [];

            $engine = YandexMetrikaSearchEngine::fromApiName($engineName)->value;
            $day = $this->parseDateDimension($dayName, $fallbackDate);

            foreach ($goalIds as $index => $goalId) {
                if (! array_key_exists($index, $metrics)) {
                    continue;
                }

                $value = (int) round((float) $metrics[$index]);
                $key = $engine.'|'.$day.'|'.$goalId;

                if (! isset($aggregated[$key])) {
                    $aggregated[$key] = [
                        'search_engine' => $engine,
                        'month' => $day,
                        'goal_id' => $goalId,
                        'value' => 0,
                    ];
                }

                $aggregated[$key]['value'] += $value;
            }
        }

        return array_values($aggregated);
    }

    /**
     * Агрегация переходов: ключ — root-ID из API, label — локализованное name.
     *
     * @param  array<string, mixed>  $response
     * @return list<array{search_engine: string, search_engine_label: string, month: string, value: int}>
     */
    private function aggregateSearchEnginesVisitsRows(array $response, Carbon $fallbackDate): array
    {
        $aggregated = [];

        foreach ($response['data'] ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $dimensions = is_array($row['dimensions'] ?? null) ? $row['dimensions'] : [];
            $engineDim = is_array($dimensions[0] ?? null) ? $dimensions[0] : [];
            $engineId = trim((string) ($engineDim['id'] ?? ''));
            $engineLabel = trim((string) ($engineDim['name'] ?? ''));
            if ($engineId === '') {
                $engineId = $engineLabel;
            }
            if ($engineLabel === '') {
                $engineLabel = $engineId;
            }

            $dayName = is_array($dimensions[1] ?? null)
                ? (string) ($dimensions[1]['name'] ?? $dimensions[1]['id'] ?? '')
                : '';
            $metrics = is_array($row['metrics'] ?? null) ? $row['metrics'] : [];
            $value = (int) round(array_sum(array_map('floatval', $metrics)));

            if ($engineId === '') {
                continue;
            }

            $day = $this->parseDateDimension($dayName, $fallbackDate);
            $key = $engineId.'|'.$day;

            if (! isset($aggregated[$key])) {
                $aggregated[$key] = [
                    'search_engine' => $engineId,
                    'search_engine_label' => $engineLabel,
                    'month' => $day,
                    'value' => 0,
                ];
            }

            $aggregated[$key]['value'] += $value;
        }

        return array_values($aggregated);
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<array{phrase: string, month: string, visits: int, visitors: int, value: int}>
     */
    private function aggregateSearchQueriesVisitsRows(
        array $response,
        Carbon $fallbackDate,
        bool $includeMonth,
        string $visitsMetric
    ): array {
        $aggregated = [];
        $isUsers = $visitsMetric === YandexMetrikaIntegrationSettingsData::VISITS_METRIC_USERS;

        foreach ($response['data'] ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $dimensions = is_array($row['dimensions'] ?? null) ? $row['dimensions'] : [];
            $phraseDim = is_array($dimensions[0] ?? null) ? $dimensions[0] : [];
            $phrase = SearchPhraseNormalizer::normalize((string) ($phraseDim['name'] ?? ''));
            if ($phrase === '') {
                $phrase = SearchPhraseNormalizer::normalize((string) ($phraseDim['id'] ?? ''));
            }

            $monthName = $includeMonth && is_array($dimensions[1] ?? null)
                ? (string) ($dimensions[1]['name'] ?? '')
                : '';
            $metrics = is_array($row['metrics'] ?? null) ? $row['metrics'] : [];
            $value = (int) round(array_sum(array_map('floatval', $metrics)));

            if ($phrase === '') {
                continue;
            }

            $month = $this->parseMonthDimension($monthName, $fallbackDate);
            $key = $phrase.'|'.$month;

            if (! isset($aggregated[$key])) {
                $aggregated[$key] = [
                    'phrase' => $phrase,
                    'month' => $month,
                    'visits' => 0,
                    'visitors' => 0,
                    'value' => 0,
                ];
            }

            if ($isUsers) {
                $aggregated[$key]['visitors'] += $value;
            } else {
                $aggregated[$key]['visits'] += $value;
            }
            $aggregated[$key]['value'] += $value;
        }

        return array_values($aggregated);
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<array{city: string, month: string, visits: int, visitors: int, value: int}>
     */
    private function aggregateGeoVisitsRows(
        array $response,
        Carbon $fallbackDate,
        bool $includeMonth,
        string $visitsMetric
    ): array {
        $aggregated = [];
        $isUsers = $visitsMetric === YandexMetrikaIntegrationSettingsData::VISITS_METRIC_USERS;

        foreach ($response['data'] ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $dimensions = is_array($row['dimensions'] ?? null) ? $row['dimensions'] : [];
            $cityDim = is_array($dimensions[0] ?? null) ? $dimensions[0] : [];
            $city = trim((string) ($cityDim['name'] ?? ''));
            if ($city === '') {
                $city = trim((string) ($cityDim['id'] ?? ''));
            }

            $monthName = $includeMonth && is_array($dimensions[1] ?? null)
                ? (string) ($dimensions[1]['name'] ?? '')
                : '';
            $metrics = is_array($row['metrics'] ?? null) ? $row['metrics'] : [];
            $value = (int) round(array_sum(array_map('floatval', $metrics)));

            if ($city === '') {
                continue;
            }

            $month = $this->parseMonthDimension($monthName, $fallbackDate);
            $key = $city.'|'.$month;

            if (! isset($aggregated[$key])) {
                $aggregated[$key] = [
                    'city' => $city,
                    'month' => $month,
                    'visits' => 0,
                    'visitors' => 0,
                    'value' => 0,
                ];
            }

            if ($isUsers) {
                $aggregated[$key]['visitors'] += $value;
            } else {
                $aggregated[$key]['visits'] += $value;
            }
            $aggregated[$key]['value'] += $value;
        }

        return array_values($aggregated);
    }

    private function parseMonthDimension(string $value, Carbon $fallback): string
    {
        $value = trim($value);
        if ($value === '') {
            return $fallback->copy()->startOfMonth()->format('Y-m-d');
        }

        try {
            if (preg_match('/^\d{4}-\d{2}$/', $value) === 1) {
                return $value.'-01';
            }

            return Carbon::parse($value)->startOfMonth()->format('Y-m-d');
        } catch (\Throwable) {
            return $fallback->copy()->startOfMonth()->format('Y-m-d');
        }
    }

    private function parseDateDimension(string $value, Carbon $fallback): string
    {
        $value = trim($value);
        if ($value === '') {
            return $fallback->copy()->startOfDay()->format('Y-m-d');
        }

        try {
            return Carbon::parse($value)->startOfDay()->format('Y-m-d');
        } catch (\Throwable) {
            return $fallback->copy()->startOfDay()->format('Y-m-d');
        }
    }

    /**
     * Куски периода по календарным месяцам (лимит строк Reporting API).
     *
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    private function monthSlices(Carbon $from, Carbon $to): array
    {
        $slices = [];
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $sliceEnd = $cursor->copy()->endOfMonth()->startOfDay();
            if ($sliceEnd->gt($end)) {
                $sliceEnd = $end->copy();
            }
            $slices[] = [$cursor->copy(), $sliceEnd->copy()];
            $cursor = $sliceEnd->copy()->addDay()->startOfDay();
        }

        return $slices;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function countConversionsGoalsForDate(array $settings, Carbon $date): int
    {
        $this->setupClientFromSettings($settings);

        $rows = $this->fetchConversionsGoalsStats(
            $date,
            $date,
            YandexMetrikaIntegrationSettingsData::normalizeGoalIds($settings['goals'] ?? []),
            YandexMetrikaIntegrationSettingsData::normalizeGoalsMetric($settings['goals_metric'] ?? null),
            is_array($settings['filters'] ?? null) ? $settings['filters'] : null,
            (string) ($settings['data_mode'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE),
            (string) ($settings['attribution_model'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL),
            null,
            filled($settings['counter_time_zone'] ?? null) ? (string) $settings['counter_time_zone'] : null
        );

        return array_sum(array_column($rows, 'value'));
    }

    /**
     * @param  list<int|string>  $goalIds
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     * @return list<array{goal_name: string, month: string, value: int}>
     */
    public function fetchConversionsGoalsStats(
        Carbon $dateFrom,
        Carbon $dateTo,
        array $goalIds,
        string $goalsMetric = YandexMetrikaIntegrationSettingsData::DEFAULT_GOALS_METRIC,
        ?array $filters = null,
        string $dataMode = YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
        string $attributionModel = YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL,
        ?string $timezone = null,
        ?string $counterTimezone = null
    ): array {
        if ($dateFrom->isAfter($dateTo)) {
            throw new \InvalidArgumentException('Start date must be before end date');
        }

        $normalizedGoalIds = YandexMetrikaIntegrationSettingsData::normalizeGoalIds($goalIds);
        if ($normalizedGoalIds === []) {
            throw new \InvalidArgumentException('Выберите хотя бы одну цель');
        }

        $metricName = YandexMetrikaIntegrationSettingsData::normalizeGoalsMetric($goalsMetric) === YandexMetrikaIntegrationSettingsData::GOALS_METRIC_GOAL_REACHES
            ? 'reaches'
            : 'visits';
        $metrics = implode(',', array_map(
            fn (int $id) => 'ym:s:goal'.$id.$metricName,
            $normalizedGoalIds
        ));

        $includeMonth = $dateFrom->format('Y-m') !== $dateTo->format('Y-m');
        $dimensions = $includeMonth
            ? 'ym:s:goal,ym:s:month'
            : 'ym:s:goal';

        try {
            $params = $this->applyReportFilters([
                'date1' => $dateFrom->format('Y-m-d'),
                'date2' => $dateTo->format('Y-m-d'),
                'metrics' => $metrics,
                'dimensions' => $dimensions,
                'limit' => 10000,
            ], $filters, $dataMode);
            $params = $this->applyReportAttribution($params, $attributionModel);
            $params = $this->applyReportTimezone($params, $timezone, $dateFrom, $counterTimezone);

            $response = $this->getClient()->getVisitsReport($params);
            $response['data'] = $this->filterGoalDimensionRowsByIds(
                is_array($response['data'] ?? null) ? $response['data'] : [],
                $normalizedGoalIds
            );

            return $this->aggregateConversionsGoalRows($response, $dateFrom, $includeMonth);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e, [
                'start' => $dateFrom->toDateString(),
                'end' => $dateTo->toDateString(),
                'goals' => $normalizedGoalIds,
            ]);
            throw new \Exception('Failed to get conversions goals report', 0, $e);
        }
    }

    /**
     * @return list<array{goal_name: string, month: string, value: int}>
     */
    private function aggregateConversionsGoalRows(
        array $response,
        Carbon $fallbackDate,
        bool $includeMonth,
        bool $byDay = false,
    ): array {
        $aggregated = [];

        foreach ($response['data'] ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $dimensions = is_array($row['dimensions'] ?? null) ? $row['dimensions'] : [];
            $goalName = is_array($dimensions[0] ?? null)
                ? (string) ($dimensions[0]['name'] ?? '')
                : '';
            $periodName = ($includeMonth || $byDay) && is_array($dimensions[1] ?? null)
                ? (string) ($dimensions[1]['name'] ?? $dimensions[1]['id'] ?? '')
                : '';
            $metrics = is_array($row['metrics'] ?? null) ? $row['metrics'] : [];
            $value = (int) round(array_sum(array_map('floatval', $metrics)));

            $periodKey = $byDay
                ? $this->parseDateDimension($periodName, $fallbackDate)
                : $this->parseMonthDimension($periodName, $fallbackDate);
            $key = $goalName.'|'.$periodKey;

            if (! isset($aggregated[$key])) {
                $aggregated[$key] = [
                    'goal_name' => $goalName,
                    'month' => $periodKey,
                    'value' => 0,
                ];
            }

            $aggregated[$key]['value'] += $value;
        }

        return array_values($aggregated);
    }

    public function countDirectSummaryGoalsForDate(array $settings, Carbon $date): int
    {
        $this->setupClientFromSettings($settings);

        $rows = $this->fetchDirectSummaryGoalsStats(
            $date,
            $date,
            YandexMetrikaIntegrationSettingsData::normalizeGoalIds($settings['goals'] ?? []),
            YandexMetrikaIntegrationSettingsData::normalizeGoalsMetric($settings['goals_metric'] ?? null),
            is_array($settings['filters'] ?? null) ? $settings['filters'] : null,
            (string) ($settings['data_mode'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE),
            (string) ($settings['attribution_model'] ?? YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL),
            null,
            filled($settings['counter_time_zone'] ?? null) ? (string) $settings['counter_time_zone'] : null
        );

        return array_sum(array_column($rows, 'value'));
    }

    /**
     * Достижения целей «Директ, сводка» в разрезе кампаний Директа.
     *
     * @param  list<int|string>  $goalIds
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     * @return list<array{goal_name: string, campaign_id: int, campaign_name: string, month: string, value: int}>
     */
    public function fetchDirectSummaryGoalsByCampaignStats(
        Carbon $dateFrom,
        Carbon $dateTo,
        array $goalIds,
        string $goalsMetric = YandexMetrikaIntegrationSettingsData::DEFAULT_GOALS_METRIC,
        ?array $filters = null,
        string $dataMode = YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
        string $attributionModel = YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL,
        ?string $timezone = null,
        ?string $counterTimezone = null
    ): array {
        if ($dateFrom->isAfter($dateTo)) {
            throw new \InvalidArgumentException('Start date must be before end date');
        }

        $normalizedGoalIds = YandexMetrikaIntegrationSettingsData::normalizeGoalIds($goalIds);
        if ($normalizedGoalIds === []) {
            throw new \InvalidArgumentException('Выберите хотя бы одну цель');
        }

        $metricName = YandexMetrikaIntegrationSettingsData::normalizeGoalsMetric($goalsMetric) === YandexMetrikaIntegrationSettingsData::GOALS_METRIC_GOAL_REACHES
            ? 'reaches'
            : 'visits';
        $metrics = implode(',', array_map(
            fn (int $id) => 'ym:s:goal'.$id.$metricName,
            $normalizedGoalIds
        ));

        $includeMonth = $dateFrom->format('Y-m') !== $dateTo->format('Y-m');
        $dimensions = $includeMonth
            ? 'ym:s:goal,ym:s:<attribution>DirectClickOrder,ym:s:month'
            : 'ym:s:goal,ym:s:<attribution>DirectClickOrder';

        try {
            $params = $this->applyReportFilters([
                'date1' => $dateFrom->format('Y-m-d'),
                'date2' => $dateTo->format('Y-m-d'),
                'metrics' => $metrics,
                'dimensions' => $dimensions,
                'limit' => 10000,
            ], $filters, $dataMode);
            $params = $this->applyReportAttribution($params, $attributionModel);
            $params = $this->applyReportTimezone($params, $timezone, $dateFrom, $counterTimezone);

            $existingFilters = $params['filters'] ?? '';
            $directFilter = 'ym:s:<attribution>DirectClickOrder!n';
            $params['filters'] = $existingFilters !== ''
                ? $existingFilters.' AND '.$directFilter
                : $directFilter;

            $response = $this->getClient()->getVisitsReport($params);
            $response['data'] = $this->filterGoalDimensionRowsByIds(
                is_array($response['data'] ?? null) ? $response['data'] : [],
                $normalizedGoalIds
            );

            return $this->aggregateDirectCampaignGoalRows($response, $dateFrom, $includeMonth);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e, [
                'start' => $dateFrom->toDateString(),
                'end' => $dateTo->toDateString(),
                'goals' => $normalizedGoalIds,
            ]);
            throw new \Exception('Failed to get direct summary goals by campaign report', 0, $e);
        }
    }

    /**
     * @return list<array{goal_name: string, campaign_id: int, campaign_name: string, month: string, value: int}>
     */
    private function aggregateDirectCampaignGoalRows(array $response, Carbon $fallbackDate, bool $includeMonth): array
    {
        $aggregated = [];

        foreach ($response['data'] ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $dimensions = is_array($row['dimensions'] ?? null) ? $row['dimensions'] : [];
            $goalDim = is_array($dimensions[0] ?? null) ? $dimensions[0] : [];
            $campaignDim = is_array($dimensions[1] ?? null) ? $dimensions[1] : [];
            $goalName = (string) ($goalDim['name'] ?? '');
            $campaignId = (int) ($campaignDim['id'] ?? 0);
            $campaignName = (string) ($campaignDim['name'] ?? '');
            if ($goalName === '' || $campaignId <= 0) {
                continue;
            }

            $monthName = $includeMonth && is_array($dimensions[2] ?? null)
                ? (string) ($dimensions[2]['name'] ?? '')
                : '';
            $metrics = is_array($row['metrics'] ?? null) ? $row['metrics'] : [];
            $value = (int) round(array_sum(array_map('floatval', $metrics)));
            $month = $this->parseMonthDimension($monthName, $fallbackDate);
            $key = $goalName.'|'.$campaignId.'|'.$month;

            if (! isset($aggregated[$key])) {
                $aggregated[$key] = [
                    'goal_name' => $goalName,
                    'campaign_id' => $campaignId,
                    'campaign_name' => $campaignName !== '' ? $campaignName : ('Кампания '.$campaignId),
                    'month' => $month,
                    'value' => 0,
                ];
            }

            $aggregated[$key]['value'] += $value;
            if ($campaignName !== '' && ($aggregated[$key]['campaign_name'] === '' || str_starts_with($aggregated[$key]['campaign_name'], 'Кампания '))) {
                $aggregated[$key]['campaign_name'] = $campaignName;
            }
        }

        return array_values($aggregated);
    }

    /**
     * @param  list<int|string>  $goalIds
     * @param  array{entry_page?: ?string, last_search_phrase?: ?string, geo?: ?string}|null  $filters
     * @return list<array{goal_name: string, month: string, value: int}>
     */
    public function fetchDirectSummaryGoalsStats(
        Carbon $dateFrom,
        Carbon $dateTo,
        array $goalIds,
        string $goalsMetric = YandexMetrikaIntegrationSettingsData::DEFAULT_GOALS_METRIC,
        ?array $filters = null,
        string $dataMode = YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
        string $attributionModel = YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL,
        ?string $timezone = null,
        ?string $counterTimezone = null
    ): array {
        if ($dateFrom->isAfter($dateTo)) {
            throw new \InvalidArgumentException('Start date must be before end date');
        }

        $normalizedGoalIds = YandexMetrikaIntegrationSettingsData::normalizeGoalIds($goalIds);
        if ($normalizedGoalIds === []) {
            throw new \InvalidArgumentException('Выберите хотя бы одну цель');
        }

        $metricName = YandexMetrikaIntegrationSettingsData::normalizeGoalsMetric($goalsMetric) === YandexMetrikaIntegrationSettingsData::GOALS_METRIC_GOAL_REACHES
            ? 'reaches'
            : 'visits';
        $metrics = implode(',', array_map(
            fn (int $id) => 'ym:s:goal'.$id.$metricName,
            $normalizedGoalIds
        ));

        $dimensions = 'ym:s:goal,ym:s:date';

        try {
            $aggregated = [];

            foreach ($this->monthSlices($dateFrom, $dateTo) as [$sliceFrom, $sliceTo]) {
                $params = $this->applyReportFilters([
                    'date1' => $sliceFrom->format('Y-m-d'),
                    'date2' => $sliceTo->format('Y-m-d'),
                    'metrics' => $metrics,
                    'dimensions' => $dimensions,
                    'limit' => 10000,
                ], $filters, $dataMode);
                $params = $this->applyReportAttribution($params, $attributionModel);
                $params = $this->applyReportTimezone($params, $timezone, $sliceFrom, $counterTimezone);

                $existingFilters = $params['filters'] ?? '';
                // Отчёт «Директ, сводка» (preset sources_direct_summary): визиты с учтённым
                // кликом Директа (yclid) — непустой DirectClickOrder под выбранную атрибуцию.
                // Не путать с AdvEngine / «Рекламные системы».
                $directFilter = 'ym:s:<attribution>DirectClickOrder!n';
                $params['filters'] = $existingFilters !== ''
                    ? $existingFilters.' AND '.$directFilter
                    : $directFilter;

                $response = $this->getClient()->getVisitsReport($params);

                // В разрезе ym:s:goal API может вернуть чужие цели с ненулевыми значениями
                // выбранной метрики — оставляем только запрошенные goal id.
                $response['data'] = $this->filterGoalDimensionRowsByIds(
                    is_array($response['data'] ?? null) ? $response['data'] : [],
                    $normalizedGoalIds
                );

                foreach ($this->aggregateConversionsGoalRows($response, $sliceFrom, true, true) as $row) {
                    $key = $row['goal_name'].'|'.$row['month'];
                    if (! isset($aggregated[$key])) {
                        $aggregated[$key] = $row;

                        continue;
                    }
                    $aggregated[$key]['value'] += $row['value'];
                }
            }

            return array_values($aggregated);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logError(__METHOD__, $e, [
                'start' => $dateFrom->toDateString(),
                'end' => $dateTo->toDateString(),
                'goals' => $normalizedGoalIds,
            ]);
            throw new \Exception('Failed to get direct summary goals report', 0, $e);
        }
    }

    /**
     * @param  list<mixed>  $rows
     * @param  list<int>  $goalIds
     * @return list<mixed>
     */
    private function filterGoalDimensionRowsByIds(array $rows, array $goalIds): array
    {
        $allowedGoalIds = array_fill_keys(array_map('strval', $goalIds), true);

        return array_values(array_filter(
            $rows,
            static function (mixed $row) use ($allowedGoalIds): bool {
                if (! is_array($row)) {
                    return false;
                }
                $dimensions = is_array($row['dimensions'] ?? null) ? $row['dimensions'] : [];
                $id = trim((string) (is_array($dimensions[0] ?? null) ? ($dimensions[0]['id'] ?? '') : ''));

                return $id !== '' && isset($allowedGoalIds[$id]);
            }
        ));
    }

    /**
     * Валидация временного диапазона
     */
    private function validateDateRange(Carbon $start, Carbon $end): void
    {
        if ($start->isAfter($end)) {
            throw new \InvalidArgumentException('Start date must be before end date');
        }

        if ($end->diffInDays($start) > 365) {
            throw new \InvalidArgumentException('Maximum date range exceeded (365 days)');
        }
    }

    /**
     * Логирование ошибок
     */
    private function logError(string $method, \Throwable $e, array $context = []): void
    {
        Log::channel('yandex_metrika')->error("[$method] {$e->getMessage()}", [
            'exception' => get_class($e),
            'trace' => $e->getTraceAsString(),
            'context' => $context,
        ]);
    }
}
