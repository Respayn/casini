<?php

namespace Src\Infrastructure\Reports;

use DateTimeImmutable;
use Src\Domain\ValueObjects\DateTimeRange;
use Src\Domain\YandexMetrika\SearchEngineMonthlyFacts;
use Src\Domain\YandexMetrika\YandexMetrikaSearchEnginesStats;

final class YandexMetrikaSearchVisits
{
    /**
     * Сумма переходов из отчёта «Поисковые системы» за период.
     * Нулевые visits (строки целей в той же таблице) в сумму не входят.
     * Есть дневные строки - только они; иначе старый месячный grain=month.
     *
     * @param  list<YandexMetrikaSearchEnginesStats>  $stats
     * @return array{yandex: int, google: int, other: int, total: int}
     */
    public static function totals(array $stats, ?DateTimeRange $period = null): array
    {
        $yandex = 0;
        $google = 0;
        $total = 0;
        foreach (self::monthly($stats, $period) as $engines) {
            $yandex += $engines['yandex'] ?? 0;
            $google += $engines['google'] ?? 0;
            $total += array_sum($engines);
        }
        $other = $total - $yandex - $google;

        return [
            'yandex' => $yandex,
            'google' => $google,
            'other' => $other,
            'total' => $yandex + $google + $other,
        ];
    }

    public static function monthly(array $stats, ?DateTimeRange $period, string $metric = 'visits'): array
    {
        return SearchEngineMonthlyFacts::byMonth(
            $stats,
            $metric,
            $period?->start ?? new DateTimeImmutable('0001-01-01'),
            $period?->end ?? new DateTimeImmutable('9999-12-31'),
            requireFullMonths: $period !== null,
        );
    }

    /**
     * % выполнения: факт / план × 100, как в Статистике. Нет плана или план 0 → пустая ячейка.
     */
    public static function performancePercent(int $fact, int $plan): string
    {
        if ($plan <= 0) {
            return '';
        }

        return ((int) round(($fact / $plan) * 100)).'%';
    }

    /**
     * @param  list<YandexMetrikaSearchEnginesStats>  $stats
     * @return array<string, string>
     */
    public static function tagValues(array $stats, int $plan = 0, ?DateTimeRange $period = null): array
    {
        $totals = self::totals($stats, $period);
        $fact = $totals['total'];
        $missing = $period !== null && array_diff($period->monthKeys(), array_keys(self::monthly($stats, $period))) !== [];

        return [
            'ym.search_visits.yandex' => $missing ? '' : (string) $totals['yandex'],
            'ym.search_visits.google' => $missing ? '' : (string) $totals['google'],
            'ym.search_visits.other' => $missing ? '' : (string) $totals['other'],
            'ym.search_visits.total' => $missing ? '' : (string) $fact,
            'ym.search_visits.plan' => (string) $plan,
            'ym.search_visits.fact' => $missing ? '' : (string) $fact,
            'ym.search_visits.performance' => $missing ? '' : self::performancePercent($fact, $plan),
        ];
    }
}
