<?php

namespace Src\Domain\YandexMetrika;

use DateTimeInterface;

final class SearchEngineMonthlyFacts
{
    /**
     * @param  list<YandexMetrikaSearchEnginesStats>  $rows
     * @param  'visits'|'conversions'  $metric
     * @return array<string, array<string, int>>
     */
    public static function byMonth(array $rows, string $metric, DateTimeInterface $from, DateTimeInterface $to, bool $allowLegacy = true): array
    {
        $daily = [];
        $legacy = [];
        foreach ($rows as $row) {
            $date = $row->getMonth();
            if ($date->format('Y-m-d') < $from->format('Y-m-d') || $date->format('Y-m-d') > $to->format('Y-m-d')) {
                continue;
            }

            $available = $metric === 'visits' ? $row->hasVisits() : $row->hasConversions();
            if (! $available) {
                continue;
            }

            $month = $date->format('Y-m');
            $engine = $row->getSearchEngine();
            $value = $metric === 'visits' ? $row->getVisits() : $row->getConversions();
            if ($row->getGrain() === 'month') {
                if ($allowLegacy && $from->format('Y-m-d') <= $month.'-01' && $to->format('Y-m-d') >= $date->format('Y-m-t')) {
                    $legacy[$month][$engine] = ($legacy[$month][$engine] ?? 0) + $value;
                }

                continue;
            }

            $daily[$month][$engine] = ($daily[$month][$engine] ?? 0) + $value;
        }

        return $daily + $legacy;
    }

    /** @param array<string, array<string, int>> $months */
    public static function total(array $months): ?int
    {
        return $months === [] ? null : array_sum(array_map('array_sum', $months));
    }
}
