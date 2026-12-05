<?php

namespace Tests\Unit\Infrastructure\Reports;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Src\Domain\Reports\ReportColumnGrouping;
use Src\Domain\Reports\ReportPeriodBuckets;
use Src\Domain\ValueObjects\DateTimeRange;
use Src\Domain\YandexMetrika\YandexMetrikaSearchEngineGoal;
use Src\Infrastructure\Reports\YandexMetrikaSearchEngineGoals;

class YandexMetrikaSearchEngineGoalsTest extends TestCase
{
    public function test_added_goal_requires_confirmation_per_engine_and_zero_counts(): void
    {
        $period = new DateTimeRange(new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-11-30'));
        $buckets = ReportPeriodBuckets::make($period);
        $stats = [
            $this->goal('yandex', 1, 'Заявка', 8, '2026-11-01'),
            $this->goal('google', 1, 'Заявка', 5, '2026-11-01'),
            $this->goal('google', 2, 'Звонок', 0, '2026-11-01'),
        ];

        $yandex = YandexMetrikaSearchEngineGoals::summarize($stats, 'yandex', [1, 2], $period, $buckets);
        $this->assertSame('', $yandex['total']);
        $this->assertSame([''], $yandex['series']);
        $this->assertSame(['8', ''], array_column($yandex['pairs'], 'position'));
        $this->assertSame('5', YandexMetrikaSearchEngineGoals::summarize($stats, 'google', [1, 2], $period, $buckets)['total']);
        $this->assertSame('8', YandexMetrikaSearchEngineGoals::summarize($stats, 'yandex', [1], $period, $buckets)['total']);

        $stats[] = $this->goal('yandex', 2, 'Звонок', 0, '2026-11-01');
        $this->assertSame(['8'], YandexMetrikaSearchEngineGoals::summarize($stats, 'yandex', [1, 2], $period, $buckets)['series']);
        $this->assertSame('', YandexMetrikaSearchEngineGoals::summarize($stats, 'yandex', [], $period, $buckets)['total']);
    }

    public function test_names_and_grouped_values_use_goal_ids(): void
    {
        $period = new DateTimeRange(new DateTimeImmutable('2026-10-01'), new DateTimeImmutable('2026-11-30'));
        $stats = [
            $this->goal('yandex', 1, 'Старое название', 10, '2026-10-01'),
            $this->goal('yandex', 1, 'Заявка', 5, '2026-11-01'),
            $this->goal('yandex', 2, 'Заявка', 3, '2026-11-01'),
            $this->goal('yandex', 3, 'Удалённая', 100, '2026-10-01'),
        ];

        foreach ([ReportColumnGrouping::Quarters, ReportColumnGrouping::Years] as $grouping) {
            $buckets = ReportPeriodBuckets::make($period, $grouping);
            $result = YandexMetrikaSearchEngineGoals::summarize($stats, 'yandex', [1, 2], $period, $buckets);
            $this->assertSame('', $result['total']);
            $this->assertSame([''], $result['series']);
            $this->assertSame([
                ['phrase' => 'Заявка (#1)', 'position' => '15', 'series' => ['15']],
                ['phrase' => 'Заявка (#2)', 'position' => '', 'series' => ['']],
            ], $result['pairs']);
        }
    }

    public function test_pair_tag_matching(): void
    {
        $this->assertTrue(YandexMetrikaSearchEngineGoals::isPairTag('ym.goals_yandex.name#1'));
        $this->assertTrue(YandexMetrikaSearchEngineGoals::isPairTag('ym.goals_google.value'));
        $this->assertFalse(YandexMetrikaSearchEngineGoals::isPairTag('ym.goals_yandex.total'));
        $this->assertFalse(YandexMetrikaSearchEngineGoals::isPairTag('ym.table.goals_search_engines.yandex'));
    }

    private function goal(
        string $engine,
        int $goalId,
        string $name,
        int $conversions,
        string $month = '2026-09-01',
    ): YandexMetrikaSearchEngineGoal {
        return YandexMetrikaSearchEngineGoal::restore([
            'project_id' => 1,
            'search_engine' => $engine,
            'goal_id' => $goalId,
            'goal_name' => $name,
            'month' => $month,
            'conversions' => $conversions,
        ]);
    }
}
