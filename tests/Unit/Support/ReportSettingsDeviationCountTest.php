<?php

namespace Tests\Unit\Support;

use App\Domain\Statistics\Enums\StatisticsReportDetailLevel;
use App\Enums\ChannelReportGrouping;
use App\Support\ReportSettingsDeviationCount;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReportSettingsDeviationCountTest extends TestCase
{
    #[Test]
    public function channels_zero_when_defaults(): void
    {
        $this->assertSame(0, ReportSettingsDeviationCount::forChannels(
            ChannelReportGrouping::NONE->value,
            true,
        ));
    }

    #[Test]
    public function channels_counts_grouping_and_round_kopecks(): void
    {
        $this->assertSame(2, ReportSettingsDeviationCount::forChannels(
            ChannelReportGrouping::CLIENTS->value,
            false,
        ));
    }

    #[Test]
    public function statistics_zero_when_defaults(): void
    {
        $this->assertSame(0, ReportSettingsDeviationCount::forStatistics(
            ChannelReportGrouping::NONE->value,
            true,
            StatisticsReportDetailLevel::BY_WEEK->value,
            'Y',
            'N',
            'Y',
        ));
    }

    #[Test]
    public function statistics_counts_each_changed_field(): void
    {
        $this->assertSame(6, ReportSettingsDeviationCount::forStatistics(
            ChannelReportGrouping::PROJECT_TYPE->value,
            false,
            StatisticsReportDetailLevel::BY_DAY->value,
            'N',
            'Y',
            'N',
        ));
    }

    #[Test]
    public function grouping_only_counts_non_default(): void
    {
        $this->assertSame(0, ReportSettingsDeviationCount::forGroupingOnly(
            ChannelReportGrouping::NONE->value,
        ));
        $this->assertSame(1, ReportSettingsDeviationCount::forGroupingOnly(
            ChannelReportGrouping::CLIENTS->value,
        ));
    }
}
