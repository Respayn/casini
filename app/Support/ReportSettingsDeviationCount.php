<?php

namespace App\Support;

use App\Domain\Statistics\Enums\StatisticsReportDetailLevel;
use App\Enums\ChannelReportGrouping;

/**
 * Сколько пунктов модалки «Настроить отчет» отличаются от значений по умолчанию.
 */
final class ReportSettingsDeviationCount
{
    public static function forChannels(string $grouping, bool $roundKopecks): int
    {
        return self::count([
            self::groupingDiffers($grouping),
            ! $roundKopecks,
        ]);
    }

    public static function forStatistics(
        string $grouping,
        bool $roundKopecks,
        string $detailLevel,
        string $accumulateData,
        string $highlightUnmetKpi,
        string $treatMissingPlanAsUnmet,
    ): int {
        return self::count([
            self::groupingDiffers($grouping),
            ! $roundKopecks,
            $detailLevel !== StatisticsReportDetailLevel::BY_WEEK->value,
            ($accumulateData === 'Y' ? 'Y' : 'N') !== 'Y',
            ($highlightUnmetKpi === 'Y' ? 'Y' : 'N') !== 'N',
            ($treatMissingPlanAsUnmet === 'Y' ? 'Y' : 'N') !== 'Y',
        ]);
    }

    public static function forGroupingOnly(string $grouping): int
    {
        return self::groupingDiffers($grouping) ? 1 : 0;
    }

    private static function groupingDiffers(string $grouping): bool
    {
        return SharedProductFilters::normalizeGrouping($grouping) !== ChannelReportGrouping::NONE->value;
    }

    /**
     * @param  list<bool>  $deviations
     */
    private static function count(array $deviations): int
    {
        return count(array_filter($deviations));
    }
}
