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

class YandexMetrikaDirectSummaryGoalsTest extends TestCase
{
    #[Test]
    public function test_fetch_applies_direct_filter_and_sums_metrics(): void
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
                'total_rows' => 3,
                'data' => [
                    [
                        'dimensions' => [['id' => '111', 'name' => 'Заявка'], ['name' => '2026-08-18']],
                        'metrics' => [10, 5],
                    ],
                    [
                        'dimensions' => [['id' => '222', 'name' => 'Звонок'], ['name' => '2026-08-18']],
                        'metrics' => [3],
                    ],
                    [
                        'dimensions' => [['id' => '999', 'name' => 'Чужая цель'], ['name' => '2026-08-18']],
                        'metrics' => [100],
                    ],
                ],
            ]);

        $service = $this->makeService($client);
        $rows = $service->fetchDirectSummaryGoalsStats(
            Carbon::parse('2026-08-18'),
            Carbon::parse('2026-08-18'),
            [111, 222],
            null,
            YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
            'automatic'
        );

        $this->assertSame('ym:s:goal111reaches,ym:s:goal222reaches', $captured['metrics']);
        $this->assertSame('ym:s:goal,ym:s:date', $captured['dimensions']);
        $this->assertStringContainsString('ym:s:<attribution>DirectClickOrder!n', (string) $captured['filters']);

        $byGoal = [];
        foreach ($rows as $row) {
            $byGoal[$row['goal_name']] = $row;
            $this->assertSame('2026-08-18', $row['month']);
        }

        $this->assertSame(15, $byGoal['Заявка']['value']);
        $this->assertSame(3, $byGoal['Звонок']['value']);
        $this->assertArrayNotHasKey('Чужая цель', $byGoal);
    }

    #[Test]
    public function test_fetch_uses_date_dimension_per_month_slice(): void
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
                            'dimensions' => [['id' => '333', 'name' => 'Заявка'], ['name' => '2026-07-20']],
                            'metrics' => [4],
                        ],
                    ],
                ],
                [
                    'total_rows' => 1,
                    'data' => [
                        [
                            'dimensions' => [['id' => '333', 'name' => 'Заявка'], ['name' => '2026-08-03']],
                            'metrics' => [9],
                        ],
                    ],
                ],
            );

        $service = $this->makeService($client);
        $rows = $service->fetchDirectSummaryGoalsStats(
            Carbon::parse('2026-07-01'),
            Carbon::parse('2026-08-18'),
            [333],
        );

        $this->assertCount(2, $captured);
        $this->assertSame('ym:s:goal333reaches', $captured[1]['metrics']);
        $this->assertSame('ym:s:goal,ym:s:date', $captured[1]['dimensions']);
        $this->assertStringContainsString('ym:s:<attribution>DirectClickOrder!n', (string) $captured[1]['filters']);

        $this->assertCount(2, $rows);
        $this->assertSame('2026-07-20', $rows[0]['month']);
        $this->assertSame(4, $rows[0]['value']);
        $this->assertSame('2026-08-03', $rows[1]['month']);
        $this->assertSame(9, $rows[1]['value']);
    }

    #[Test]
    public function test_fetch_by_campaign_uses_direct_order_dimension(): void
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
                'total_rows' => 3,
                'data' => [
                    [
                        'dimensions' => [
                            ['id' => '111', 'name' => 'Заявка'],
                            ['id' => '100', 'name' => 'Кампания А'],
                        ],
                        'metrics' => [5],
                    ],
                    [
                        'dimensions' => [
                            ['id' => '111', 'name' => 'Заявка'],
                            ['id' => '200', 'name' => 'Кампания Б'],
                        ],
                        'metrics' => [2],
                    ],
                    [
                        'dimensions' => [
                            ['id' => '999', 'name' => 'Чужая'],
                            ['id' => '100', 'name' => 'Кампания А'],
                        ],
                        'metrics' => [50],
                    ],
                ],
            ]);

        $service = $this->makeService($client);
        $rows = $service->fetchDirectSummaryGoalsByCampaignStats(
            Carbon::parse('2026-10-01'),
            Carbon::parse('2026-10-15'),
            [111],
            null,
            YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
            ' last_yandex_direct_click '
        );

        $this->assertSame('automatic', $captured['attribution']);
        $this->assertSame('ym:s:goal111reaches', $captured['metrics']);
        $this->assertSame('ym:s:goal,ym:s:<attribution>DirectClickOrder', $captured['dimensions']);
        $this->assertStringContainsString('ym:s:<attribution>DirectClickOrder!n', (string) $captured['filters']);
        $this->assertCount(2, $rows);
        $this->assertSame('Заявка', $rows[0]['goal_name']);
        $this->assertSame(100, $rows[0]['campaign_id']);
        $this->assertSame(5, $rows[0]['value']);
        $this->assertSame(200, $rows[1]['campaign_id']);
        $this->assertSame(2, $rows[1]['value']);
    }

    #[Test]
    public function test_count_for_date_sums_all_goals(): void
    {
        $client = Mockery::mock(YandexMetrikaClientInterface::class);
        $client->shouldReceive('getVisitsReport')->once()->andReturn([
            'total_rows' => 2,
            'data' => [
                ['dimensions' => [['id' => '111', 'name' => 'Заявка'], ['name' => '2026-08-18']], 'metrics' => [7]],
                ['dimensions' => [['id' => '222', 'name' => 'Звонок'], ['name' => '2026-08-18']], 'metrics' => [2]],
            ],
        ]);

        $count = $this->makeService($client)->countDirectSummaryGoalsForDate([
            'oauth_token' => 'token',
            'oauth_yandex_login' => 'login',
            'counter_id' => 123,
            'goals' => [111, 222],
            'goals_metric' => 'target_visits',
            'data_mode' => 'with_robots',
            'attribution_model' => 'lastsign',
        ], Carbon::parse('2026-08-18'));

        $this->assertSame(9, $count);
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
