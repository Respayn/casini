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
    public static function byMonth(array $rows, string $metric, DateTimeInterface $from, DateTimeInterface $to, bool $allowLegacy = true, bool $requireFullMonths = false): array
    {
        $daily = [];
        $coveredDates = [];
        $legacy = [];
        $start = $from->format('Y-m-d');
        $end = $to->format('Y-m-d');
        foreach ($rows as $row) {
            $date = $row->getMonth();
            $day = $date->format('Y-m-d');
            if ($day < $start || $day > $end) {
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
                if ($allowLegacy && $start <= $month.'-01' && $end >= $date->format('Y-m-t')) {
                    $legacy[$month][$engine] = ($legacy[$month][$engine] ?? 0) + $value;
                }

                continue;
            }

            $coveredDates[$month][$day] = (int) $date->format('t');
            $daily[$month][$engine] = ($daily[$month][$engine] ?? 0) + $value;
        }

        if ($requireFullMonths) {
            foreach ($coveredDates as $month => $days) {
                $dayCount = reset($days);
                $last = $month.'-'.$dayCount;
                if ($start <= $month.'-01' && $end >= $last && count($days) !== $dayCount) {
                    unset($daily[$month]);
                }
            }
        }

        return $daily + $legacy;
    }

    /** @param array<string, array<string, int>> $months */
    public static function total(array $months): ?int
    {
        return $months === [] ? null : array_sum(array_map('array_sum', $months));
    }
}
