<?php

namespace Src\Infrastructure\Persistence\Eloquent;

use App\Enums\MetrikaStatsGrain;
use App\Models\YandexMetrikaGoalConversion as EloquentYandexMetrikaGoalConversion;
use App\Models\YandexMetrikaGoalDirectCampaign as EloquentYandexMetrikaGoalDirectCampaign;
use App\Models\YandexMetrikaGoalDirectSummary as EloquentYandexMetrikaGoalDirectSummary;
use App\Models\YandexMetrikaGoalUtm as EloquentYandexMetrikaGoalUtm;
use App\Models\YandexMetrikaSearchEngineGoal as EloquentYandexMetrikaSearchEngineGoal;
use App\Models\YandexMetrikaSearchEnginesStats as EloquentYandexMetrikaSearchEnginesStats;
use App\Models\YandexMetrikaVisitsGeo as EloquentYandexMetrikaVisitsGeo;
use App\Models\YandexMetrikaVisitsPeriodTotal as EloquentYandexMetrikaVisitsPeriodTotal;
use App\Models\YandexMetrikaVisitsSearchQueries as EloquentYandexMetrikaVisitsSearchQueries;
use Carbon\Carbon;
use Src\Domain\ValueObjects\DateTimeRange;
use Src\Domain\YandexMetrika\YandexMetrikaGoalConversion;
use Src\Domain\YandexMetrika\YandexMetrikaGoalDirectCampaign;
use Src\Domain\YandexMetrika\YandexMetrikaGoalDirectSummary;
use Src\Domain\YandexMetrika\YandexMetrikaGoalUtm;
use Src\Domain\YandexMetrika\YandexMetrikaRepositoryInterface;
use Src\Domain\YandexMetrika\YandexMetrikaSearchEngineGoal;
use Src\Domain\YandexMetrika\YandexMetrikaSearchEnginesStats;
use Src\Domain\YandexMetrika\YandexMetrikaVisitsGeo;
use Src\Domain\YandexMetrika\YandexMetrikaVisitsSearchQueries;

class EloquentYandexMetrikaRepository implements YandexMetrikaRepositoryInterface
{
    /**
     * {@inheritdoc}
     */
    public function getSearchEnginesStats(int $projectId, DateTimeRange $period): array
    {
        return $this->getSearchEnginesStatsForProjects([$projectId], $period);
    }

    /**
     * {@inheritdoc}
     */
    public function getSearchEnginesStatsForProjects(array $projectIds, DateTimeRange $period): array
    {
        $projectIds = array_values(array_unique(array_map('intval', $projectIds)));
        if ($projectIds === []) {
            return [];
        }

        $query = EloquentYandexMetrikaSearchEnginesStats::query()
            ->whereIn('project_id', $projectIds);

        if ($period->start !== null) {
            $query->where('month', '>=', $period->start->format('Y-m-d'));
        }

        if ($period->end !== null) {
            $query->where('month', '<=', $period->end->format('Y-m-d'));
        }

        return $query->get()
            ->map(fn (EloquentYandexMetrikaSearchEnginesStats $stats) => $this->mapSearchEnginesStatsToEntity($stats))
            ->toArray();
    }

    /**
     * {@inheritdoc}
     */
    public function getGoalUtmStats(int $projectId, DateTimeRange $period): array
    {
        return $this->getGoalUtmStatsForProjects([$projectId], $period);
    }

    /**
     * {@inheritdoc}
     */
    public function getGoalUtmStatsForProjects(array $projectIds, DateTimeRange $period): array
    {
        $projectIds = array_values(array_unique(array_map('intval', $projectIds)));
        if ($projectIds === []) {
            return [];
        }

        $query = EloquentYandexMetrikaGoalUtm::query()
            ->whereIn('project_id', $projectIds);

        if ($period->start !== null) {
            $query->where('achieved_date', '>=', $period->start->format('Y-m-d'));
        }

        if ($period->end !== null) {
            $query->where('achieved_date', '<=', $period->end->format('Y-m-d'));
        }

        return $query->get()
            ->map(fn (EloquentYandexMetrikaGoalUtm $model) => $this->mapGoalUtmToEntity($model))
            ->toArray();
    }

    /**
     * {@inheritdoc}
     */
    public function getGoalConversionsStats(int $projectId, DateTimeRange $period): array
    {
        $query = EloquentYandexMetrikaGoalConversion::query()
            ->where('project_id', '=', $projectId);

        if ($period->start !== null) {
            $query->where('month', '>=', $period->start->format('Y-m-01'));
        }

        if ($period->end !== null) {
            $query->where('month', '<=', $period->end->format('Y-m-01'));
        }

        return $query->get()
            ->map(fn (EloquentYandexMetrikaGoalConversion $model) => $this->mapGoalConversionToEntity($model))
            ->toArray();
    }

    /**
     * {@inheritdoc}
     */
    public function getVisitsGeoStats(int $projectId, DateTimeRange $period): array
    {
        $query = EloquentYandexMetrikaVisitsGeo::query()
            ->where('project_id', '=', $projectId);

        if ($period->start !== null) {
            $query->where('month', '>=', $period->start->format('Y-m-01'));
        }

        if ($period->end !== null) {
            $query->where('month', '<=', $period->end->format('Y-m-01'));
        }

        return $query->get()
            ->map(fn (EloquentYandexMetrikaVisitsGeo $model) => $this->mapVisitsGeoToEntity($model))
            ->toArray();
    }

    /**
     * {@inheritdoc}
     */
    public function getVisitsSearchQueriesStats(int $projectId, DateTimeRange $period): array
    {
        $query = EloquentYandexMetrikaVisitsSearchQueries::query()
            ->where('project_id', '=', $projectId);

        if ($period->start !== null) {
            $query->where('month', '>=', $period->start->format('Y-m-01'));
        }

        if ($period->end !== null) {
            $query->where('month', '<=', $period->end->format('Y-m-01'));
        }

        return $query->get()
            ->map(fn (EloquentYandexMetrikaVisitsSearchQueries $model) => $this->mapVisitsSearchQueriesToEntity($model))
            ->toArray();
    }

    /**
     * {@inheritdoc}
     */
    public function getSearchEngineGoals(int $projectId, DateTimeRange $period): array
    {
        $query = EloquentYandexMetrikaSearchEngineGoal::query()
            ->where('project_id', '=', $projectId);

        if ($period->start !== null) {
            $query->where('month', '>=', $period->start->format('Y-m-01'));
        }

        if ($period->end !== null) {
            $query->where('month', '<=', $period->end->format('Y-m-01'));
        }

        return $query->get()
            ->map(fn (EloquentYandexMetrikaSearchEngineGoal $model) => $this->mapSearchEngineGoalToEntity($model))
            ->toArray();
    }

    /**
     * {@inheritdoc}
     */
    public function zeroSearchEnginesConversionsInRange(int $projectId, string $dateFrom, string $dateTo): void
    {
        EloquentYandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $projectId)
            ->where('grain', MetrikaStatsGrain::Day->value)
            ->whereBetween('month', [
                Carbon::parse($dateFrom)->toDateString(),
                Carbon::parse($dateTo)->toDateString(),
            ])
            ->update(['conversions' => 0]);
    }

    /**
     * {@inheritdoc}
     */
    public function zeroSearchEnginesVisitsInRange(int $projectId, string $dateFrom, string $dateTo): void
    {
        EloquentYandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $projectId)
            ->where('grain', MetrikaStatsGrain::Day->value)
            ->whereBetween('month', [
                Carbon::parse($dateFrom)->toDateString(),
                Carbon::parse($dateTo)->toDateString(),
            ])
            ->update(['visits' => 0]);
    }

    /**
     * {@inheritdoc}
     */
    public function deleteGoalDirectSummaryInRange(int $projectId, string $dateFrom, string $dateTo): void
    {
        EloquentYandexMetrikaGoalDirectSummary::query()
            ->where('project_id', $projectId)
            ->where('grain', MetrikaStatsGrain::Day->value)
            ->whereBetween('month', [
                Carbon::parse($dateFrom)->toDateString(),
                Carbon::parse($dateTo)->toDateString(),
            ])
            ->delete();
    }

    /**
     * {@inheritdoc}
     */
    public function getVisitsPeriodTotal(int $projectId, string $report, string $periodFrom, string $periodTo): ?int
    {
        $value = EloquentYandexMetrikaVisitsPeriodTotal::query()
            ->where('project_id', $projectId)
            ->where('report', $report)
            ->whereDate('period_from', $periodFrom)
            ->whereDate('period_to', $periodTo)
            ->value('value');

        return $value === null ? null : (int) $value;
    }

    public function getVisitsPeriodTotalsForProjects(array $projectIds, string $report, DateTimeRange $period): array
    {
        if ($projectIds === []) {
            return [];
        }

        $rows = EloquentYandexMetrikaVisitsPeriodTotal::query()
            ->whereIn('project_id', $projectIds)
            ->where('report', $report)
            ->when($period->start, fn ($query, $date) => $query->where('period_from', '>=', $date->format('Y-m-d')))
            ->when($period->end, fn ($query, $date) => $query->where('period_to', '<=', $date->format('Y-m-d')))
            ->get(['project_id', 'period_from', 'period_to', 'value']);

        $totals = [];
        foreach ($rows as $row) {
            $totals[(int) $row->project_id][$row->period_from->toDateString()][$row->period_to->toDateString()] = (int) $row->value;
        }

        return $totals;
    }

    /**
     * {@inheritdoc}
     */
    public function upsertVisitsPeriodTotal(
        int $projectId,
        string $report,
        string $periodFrom,
        string $periodTo,
        int $value
    ): void {
        EloquentYandexMetrikaVisitsPeriodTotal::query()->updateOrCreate(
            [
                'project_id' => $projectId,
                'report' => $report,
                'period_from' => $periodFrom,
                'period_to' => $periodTo,
            ],
            ['value' => $value],
        );
    }

    /**
     * {@inheritdoc}
     */
    public function upsertSearchEnginesConversions(int $projectId, string $searchEngine, string $month, int $conversions): void
    {
        $dayKey = Carbon::parse($month)->startOfDay()->format('Y-m-d');
        $grain = MetrikaStatsGrain::Day->value;

        $existing = EloquentYandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $projectId)
            ->where('search_engine', $searchEngine)
            ->where('month', $dayKey)
            ->where('grain', $grain)
            ->first();

        if ($existing !== null) {
            $existing->conversions = $conversions;
            $existing->save();

            return;
        }

        EloquentYandexMetrikaSearchEnginesStats::query()->create([
            'project_id' => $projectId,
            'search_engine' => $searchEngine,
            'month' => $dayKey,
            'grain' => $grain,
            'visits' => 0,
            'conversions' => $conversions,
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function upsertSearchEngineGoal(
        int $projectId,
        string $searchEngine,
        int $goalId,
        string $goalName,
        string $month,
        int $conversions
    ): void {
        $monthKey = Carbon::parse($month)->startOfMonth()->format('Y-m-d');

        EloquentYandexMetrikaSearchEngineGoal::query()->updateOrCreate(
            [
                'project_id' => $projectId,
                'search_engine' => $searchEngine,
                'goal_id' => $goalId,
                'month' => $monthKey,
            ],
            [
                'goal_name' => $goalName,
                'conversions' => $conversions,
            ]
        );
    }

    /**
     * {@inheritdoc}
     */
    public function upsertSearchEnginesVisits(int $projectId, string $searchEngine, string $month, int $visits): void
    {
        $dayKey = Carbon::parse($month)->startOfDay()->format('Y-m-d');
        $grain = MetrikaStatsGrain::Day->value;

        $existing = EloquentYandexMetrikaSearchEnginesStats::query()
            ->where('project_id', $projectId)
            ->where('search_engine', $searchEngine)
            ->where('month', $dayKey)
            ->where('grain', $grain)
            ->first();

        if ($existing !== null) {
            $existing->visits = $visits;
            $existing->save();

            return;
        }

        EloquentYandexMetrikaSearchEnginesStats::query()->create([
            'project_id' => $projectId,
            'search_engine' => $searchEngine,
            'month' => $dayKey,
            'grain' => $grain,
            'visits' => $visits,
            'conversions' => 0,
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function upsertSearchQueriesVisits(
        int $projectId,
        string $phrase,
        string $month,
        string $visitsMetric,
        int $value
    ): void {
        $monthKey = Carbon::parse($month)->startOfMonth()->format('Y-m-d');
        $isUsers = $visitsMetric === 'users';

        $existing = EloquentYandexMetrikaVisitsSearchQueries::query()
            ->where('project_id', $projectId)
            ->where('phrase', $phrase)
            ->where('month', $monthKey)
            ->first();

        if ($existing !== null) {
            if ($isUsers) {
                $existing->visitors = $value;
            } else {
                $existing->visits = $value;
            }
            $existing->save();

            return;
        }

        EloquentYandexMetrikaVisitsSearchQueries::query()->create([
            'project_id' => $projectId,
            'phrase' => $phrase,
            'month' => $monthKey,
            'visits' => $isUsers ? 0 : $value,
            'visitors' => $isUsers ? $value : 0,
            'goal_reaches' => 0,
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function upsertVisitsGeo(
        int $projectId,
        string $city,
        string $month,
        string $visitsMetric,
        int $value
    ): void {
        $monthKey = Carbon::parse($month)->startOfMonth()->format('Y-m-d');
        $isUsers = $visitsMetric === 'users';

        $existing = EloquentYandexMetrikaVisitsGeo::query()
            ->where('project_id', $projectId)
            ->where('city', $city)
            ->where('month', $monthKey)
            ->first();

        if ($existing !== null) {
            if ($isUsers) {
                $existing->visitors = $value;
            } else {
                $existing->visits = $value;
            }
            $existing->save();

            return;
        }

        EloquentYandexMetrikaVisitsGeo::query()->create([
            'project_id' => $projectId,
            'city' => $city,
            'month' => $monthKey,
            'visits' => $isUsers ? 0 : $value,
            'visitors' => $isUsers ? $value : 0,
            'goal_reaches' => 0,
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function replaceGoalUtmRows(int $projectId, string $dateFrom, string $dateTo, array $rows): void
    {
        EloquentYandexMetrikaGoalUtm::query()
            ->where('project_id', $projectId)
            ->where('achieved_date', '>=', $dateFrom)
            ->where('achieved_date', '<=', $dateTo)
            ->delete();

        if ($rows === []) {
            return;
        }

        $now = now();
        $inserts = array_map(fn (array $row) => [
            'project_id' => $projectId,
            'goal_name' => $row['goal_name'],
            'achieved_date' => $row['achieved_date'],
            'utm_source' => $row['utm_source'] ?? null,
            'utm_medium' => $row['utm_medium'] ?? null,
            'utm_campaign' => $row['utm_campaign'] ?? null,
            'utm_content' => $row['utm_content'] ?? null,
            'utm_term' => $row['utm_term'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $rows);

        foreach (array_chunk($inserts, 500) as $chunk) {
            EloquentYandexMetrikaGoalUtm::query()->insert($chunk);
        }
    }

    public function upsertGoalConversions(int $projectId, array $rows): void
    {
        foreach ($rows as $row) {
            EloquentYandexMetrikaGoalConversion::query()->updateOrCreate(
                [
                    'project_id' => $projectId,
                    'goal_name' => $row['goal_name'],
                    'month' => $row['month'],
                ],
                [
                    'conversions' => $row['conversions'],
                ]
            );
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getGoalDirectSummaryStats(int $projectId, DateTimeRange $period): array
    {
        return $this->getGoalDirectSummaryStatsForProjects([$projectId], $period);
    }

    /**
     * {@inheritdoc}
     */
    public function getGoalDirectSummaryStatsForProjects(array $projectIds, DateTimeRange $period): array
    {
        $projectIds = array_values(array_unique(array_map('intval', $projectIds)));
        if ($projectIds === []) {
            return [];
        }

        $query = EloquentYandexMetrikaGoalDirectSummary::query()
            ->whereIn('project_id', $projectIds);

        if ($period->start !== null) {
            $query->where('month', '>=', $period->start->format('Y-m-d'));
        }

        if ($period->end !== null) {
            $query->where('month', '<=', $period->end->format('Y-m-d'));
        }

        return $query->get()
            ->map(fn (EloquentYandexMetrikaGoalDirectSummary $model) => $this->mapGoalDirectSummaryToEntity($model))
            ->toArray();
    }

    /**
     * {@inheritdoc}
     */
    public function upsertGoalDirectSummary(int $projectId, array $rows): void
    {
        foreach ($rows as $row) {
            EloquentYandexMetrikaGoalDirectSummary::query()->updateOrCreate(
                [
                    'project_id' => $projectId,
                    'goal_name' => $row['goal_name'],
                    'month' => $row['month'],
                    'grain' => MetrikaStatsGrain::Day->value,
                ],
                [
                    'conversions' => $row['conversions'],
                ]
            );
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getGoalDirectCampaignStats(int $projectId, DateTimeRange $period): array
    {
        $query = EloquentYandexMetrikaGoalDirectCampaign::query()
            ->where('project_id', '=', $projectId);

        if ($period->start !== null) {
            $query->where('month', '>=', $period->start->format('Y-m-01'));
        }

        if ($period->end !== null) {
            $query->where('month', '<=', $period->end->format('Y-m-01'));
        }

        return $query->get()
            ->map(fn (EloquentYandexMetrikaGoalDirectCampaign $model) => $this->mapGoalDirectCampaignToEntity($model))
            ->toArray();
    }

    /**
     * {@inheritdoc}
     */
    public function upsertGoalDirectCampaigns(int $projectId, array $rows): void
    {
        foreach ($rows as $row) {
            EloquentYandexMetrikaGoalDirectCampaign::query()->updateOrCreate(
                [
                    'project_id' => $projectId,
                    'goal_name' => $row['goal_name'],
                    'campaign_id' => $row['campaign_id'],
                    'month' => $row['month'],
                ],
                [
                    'campaign_name' => $row['campaign_name'],
                    'conversions' => $row['conversions'],
                ]
            );
        }
    }

    private function mapSearchEnginesStatsToEntity(EloquentYandexMetrikaSearchEnginesStats $stats): YandexMetrikaSearchEnginesStats
    {
        return YandexMetrikaSearchEnginesStats::restore($stats->toArray());
    }

    private function mapSearchEngineGoalToEntity(EloquentYandexMetrikaSearchEngineGoal $model): YandexMetrikaSearchEngineGoal
    {
        return YandexMetrikaSearchEngineGoal::restore($model->toArray());
    }

    private function mapGoalUtmToEntity(EloquentYandexMetrikaGoalUtm $model): YandexMetrikaGoalUtm
    {
        return YandexMetrikaGoalUtm::restore($model->toArray());
    }

    private function mapGoalConversionToEntity(EloquentYandexMetrikaGoalConversion $model): YandexMetrikaGoalConversion
    {
        return YandexMetrikaGoalConversion::restore($model->toArray());
    }

    private function mapGoalDirectSummaryToEntity(EloquentYandexMetrikaGoalDirectSummary $model): YandexMetrikaGoalDirectSummary
    {
        return YandexMetrikaGoalDirectSummary::restore($model->toArray());
    }

    private function mapGoalDirectCampaignToEntity(EloquentYandexMetrikaGoalDirectCampaign $model): YandexMetrikaGoalDirectCampaign
    {
        return YandexMetrikaGoalDirectCampaign::restore($model->toArray());
    }

    private function mapVisitsGeoToEntity(EloquentYandexMetrikaVisitsGeo $model): YandexMetrikaVisitsGeo
    {
        return YandexMetrikaVisitsGeo::restore($model->toArray());
    }

    private function mapVisitsSearchQueriesToEntity(EloquentYandexMetrikaVisitsSearchQueries $model): YandexMetrikaVisitsSearchQueries
    {
        return YandexMetrikaVisitsSearchQueries::restore($model->toArray());
    }
}
