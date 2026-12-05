<?php

namespace Tests\Unit\Services;

use App\Contracts\YandexMetrikaClientInterface;
use App\Data\IntegrationSettings\YandexMetrikaIntegrationSettingsData;
use App\Factories\YandexMetrikaClientFactory;
use App\Repositories\AgencyRepository;
use App\Services\YandexMetrikaService;
use Carbon\Carbon;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Src\Domain\YandexMetrika\YandexMetrikaFiltersBuilder;
use Tests\TestCase;

class YandexMetrikaSearchEnginesGoalsTest extends TestCase
{
    #[Test]
    public function test_fetch_sums_goal_metrics_and_normalizes_engines(): void
    {
        $captured = [];
        $client = Mockery::mock(YandexMetrikaClientInterface::class);
        $client->shouldReceive('getVisitsReport')
            ->once()
            ->with(Mockery::on(function (array $params) use (&$captured) {
                $captured = $params;

                return true;
            }))
            ->andReturn([
                'total_rows' => 4,
                'data' => [
                    [
                        'dimensions' => [['name' => 'Yandex'], ['name' => '2026-08-18']],
                        'metrics' => [10, 5],
                    ],
                    [
                        'dimensions' => [['name' => 'Яндекс'], ['name' => '2026-08-18']],
                        'metrics' => [2],
                    ],
                    [
                        'dimensions' => [['name' => 'Google'], ['name' => '2026-08-18']],
                        'metrics' => [3],
                    ],
                    [
                        'dimensions' => [['name' => 'Bing'], ['name' => '2026-08-18']],
                        'metrics' => [1],
                    ],
                ],
            ]);

        $service = $this->makeService($client);
        $rows = $service->fetchSearchEnginesGoalsStats(
            Carbon::parse('2026-08-18'),
            Carbon::parse('2026-08-18'),
            [111, 222],
            null,
            YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
            'automatic'
        );

        $this->assertSame('ym:s:goal111reaches,ym:s:goal222reaches', $captured['metrics']);
        $this->assertSame('ym:s:<attribution>SearchEngineRoot,ym:s:date', $captured['dimensions']);
        $this->assertSame('automatic', $captured['attribution']);
        $this->assertStringContainsString("ym:s:<attribution>TrafficSource=='organic'", (string) $captured['filters']);
        $this->assertStringContainsString("ym:s:isRobot=='No'", (string) $captured['filters']);

        $byEngineGoal = [];
        $engineTotals = [];
        foreach ($rows as $row) {
            $byEngineGoal[$row['search_engine']][$row['goal_id']] = ($byEngineGoal[$row['search_engine']][$row['goal_id']] ?? 0) + $row['value'];
            $engineTotals[$row['search_engine']] = ($engineTotals[$row['search_engine']] ?? 0) + $row['value'];
            $this->assertSame('2026-08-18', $row['month']);
        }

        $this->assertSame(12, $byEngineGoal['yandex'][111]);
        $this->assertSame(5, $byEngineGoal['yandex'][222]);
        $this->assertSame(17, $engineTotals['yandex']);
        $this->assertSame(3, $engineTotals['google']);
        $this->assertSame(1, $engineTotals['other']);
        $this->assertArrayNotHasKey(222, $byEngineGoal['google'] ?? []);
    }

    #[Test]
    public function test_fetch_uses_reaches_metrics_and_date_dimension_per_month_slice(): void
    {
        $captured = [];
        $client = Mockery::mock(YandexMetrikaClientInterface::class);
        $client->shouldReceive('getVisitsReport')
            ->twice()
            ->with(Mockery::on(function (array $params) use (&$captured) {
                $captured[] = $params;

                return true;
            }))
            ->andReturn(
                [
                    'total_rows' => 1,
                    'data' => [
                        [
                            'dimensions' => [['name' => 'Yandex'], ['name' => '2026-07-12']],
                            'metrics' => [4],
                        ],
                    ],
                ],
                [
                    'total_rows' => 1,
                    'data' => [
                        [
                            'dimensions' => [['name' => 'Yandex'], ['name' => '2026-08-05']],
                            'metrics' => [9],
                        ],
                    ],
                ],
            );

        $service = $this->makeService($client);
        $rows = $service->fetchSearchEnginesGoalsStats(
            Carbon::parse('2026-07-01'),
            Carbon::parse('2026-08-18'),
            [333],
        );

        $this->assertCount(2, $captured);
        $this->assertSame('ym:s:goal333reaches', $captured[1]['metrics']);
        $this->assertSame('ym:s:<attribution>SearchEngineRoot,ym:s:date', $captured[1]['dimensions']);
        $this->assertStringContainsString("ym:s:<attribution>TrafficSource=='organic'", (string) $captured[1]['filters']);

        $this->assertCount(2, $rows);
        $this->assertSame('2026-07-12', $rows[0]['month']);
        $this->assertSame(333, $rows[0]['goal_id']);
        $this->assertSame(4, $rows[0]['value']);
        $this->assertSame('2026-08-05', $rows[1]['month']);
        $this->assertSame(333, $rows[1]['goal_id']);
        $this->assertSame(9, $rows[1]['value']);
    }

    #[Test]
    public function test_count_for_date_uses_reaches_with_legacy_settings(): void
    {
        $client = Mockery::mock(YandexMetrikaClientInterface::class);
        $client->shouldReceive('getVisitsReport')->once()
            ->with(Mockery::on(fn (array $params) => $params['metrics'] === 'ym:s:goal111reaches'))
            ->andReturn([
                'total_rows' => 2,
                'data' => [
                    ['dimensions' => [['name' => 'Yandex'], ['name' => '2026-08-18']], 'metrics' => [7]],
                    ['dimensions' => [['name' => 'Google'], ['name' => '2026-08-18']], 'metrics' => [2]],
                ],
            ]);

        $count = $this->makeService($client)->countSearchEnginesGoalsForDate([
            'oauth_token' => 'token',
            'oauth_yandex_login' => 'login',
            'counter_id' => 123,
            'goals' => [111],
            'goals_metric' => 'target_visits',
            'data_mode' => 'with_robots',
            'attribution_model' => 'lastsign',
        ], Carbon::parse('2026-08-18'));

        $this->assertSame(9, $count);
    }

    #[Test]
    public function test_list_goal_options_skips_invalid_ids(): void
    {
        $client = Mockery::mock(YandexMetrikaClientInterface::class);
        $client->shouldReceive('getGoals')->once()->andReturn([
            'goals' => [
                ['id' => 10, 'name' => 'Заявка'],
                ['id' => 0, 'name' => 'skip'],
                ['id' => 20],
            ],
        ]);

        $options = $this->makeService($client)->listGoalOptions();

        $this->assertSame([
            ['id' => 10, 'name' => 'Заявка'],
            ['id' => 20, 'name' => 'Цель 20'],
        ], $options);
    }

    private function makeService(YandexMetrikaClientInterface $client): YandexMetrikaService
    {
        $factory = Mockery::mock(YandexMetrikaClientFactory::class);
        $factory->shouldReceive('create')->andReturn($client);

        $service = new YandexMetrikaService($factory, new YandexMetrikaFiltersBuilder, $this->createStub(AgencyRepository::class));
        $service->setupClient('token', 'login', 123);

        return $service;
    }
}
