<?php

namespace Src\Infrastructure\Reports;

use Src\Domain\Reports\ReportPeriodBuckets;
use Src\Domain\ValueObjects\DateTimeRange;
use Src\Domain\YandexMetrika\YandexMetrikaSearchEngineGoal;

final class YandexMetrikaSearchEngineGoals
{
    public const YANDEX_NAME_KEY = 'ym.goals_yandex.name';

    public const YANDEX_VALUE_KEY = 'ym.goals_yandex.value';

    public const YANDEX_TOTAL_KEY = 'ym.goals_yandex.total';

    public const GOOGLE_NAME_KEY = 'ym.goals_google.name';

    public const GOOGLE_VALUE_KEY = 'ym.goals_google.value';

    public const GOOGLE_TOTAL_KEY = 'ym.goals_google.total';

    public static function isPairTag(string $variable): bool
    {
        return str_starts_with($variable, self::YANDEX_NAME_KEY)
            || str_starts_with($variable, self::YANDEX_VALUE_KEY)
            || str_starts_with($variable, self::GOOGLE_NAME_KEY)
            || str_starts_with($variable, self::GOOGLE_VALUE_KEY);
    }

    /**
     * @param  list<YandexMetrikaSearchEngineGoal>  $stats
     * @param  list<int>  $selectedGoalIds
     * @return array{pairs: list<array{phrase: string, position: string, series: list<string>}>, total: string, series: list<string>}
     */
    public static function summarize(array $stats, string $engine, array $selectedGoalIds, DateTimeRange $period, ReportPeriodBuckets $buckets): array
    {
        $selected = array_fill_keys($selectedGoalIds, []);
        $monthKeys = $period->monthKeys();
        $months = array_fill_keys($monthKeys, []);
        $labels = [];
        foreach ($stats as $row) {
            $goalId = $row->getGoalId();
            $month = $row->getMonth()->format('Y-m');
            if ($row->getSearchEngine() !== $engine || ! isset($selected[$goalId], $months[$month])) {
                continue;
            }

            $selected[$goalId][$month] = $row->getConversions();
            $months[$month][$goalId] = $row->getConversions();

            $name = trim($row->getGoalName());
            if ($name !== '' && (! isset($labels[$goalId]) || $month > $labels[$goalId]['month'])) {
                $labels[$goalId] = ['month' => $month, 'name' => $name];
            }
        }

        $names = [];
        foreach ($selected as $goalId => $values) {
            $names[$goalId] = $labels[$goalId]['name'] ?? 'Цель '.$goalId;
        }
        $nameCounts = array_count_values($names);

        $pairs = [];
        foreach ($selected as $goalId => $values) {
            $name = $names[$goalId];
            $pairs[] = [
                'phrase' => $nameCounts[$name] > 1 ? $name.' (#'.$goalId.')' : $name,
                'position' => $monthKeys !== [] && count($values) === count($monthKeys) ? (string) array_sum($values) : '',
                'series' => $buckets->seriesFromMonthly($values, '', true, requireComplete: true),
            ];
        }
        usort($pairs, static fn (array $a, array $b): int => (int) ($a['position'] === '') <=> (int) ($b['position'] === '')
            ?: (int) $b['position'] <=> (int) $a['position']
            ?: strcasecmp($a['phrase'], $b['phrase']));

        $totals = [];
        foreach ($months as $month => $values) {
            if ($selected !== [] && count($values) === count($selected)) {
                $totals[$month] = array_sum($values);
            }
        }

        return [
            'pairs' => $pairs,
            'total' => $monthKeys !== [] && count($totals) === count($monthKeys) ? (string) array_sum($totals) : '',
            'series' => $buckets->seriesFromMonthly($totals, '', true, requireComplete: true),
        ];
    }
}
