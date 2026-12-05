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

class YandexMetrikaSearchEnginesVisitsTest extends TestCase
{
    #[Test]
    public function test_fetch_uses_visits_metric_and_root_ids(): void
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
                'total_rows' => 2,
                'data' => [
                    [
                        'dimensions' => [['id' => 'yandex', 'name' => 'Яндекс'], ['name' => '2026-08-18']],
                        'metrics' => [12],
                    ],
                    [
                        'dimensions' => [['id' => 'google', 'name' => 'Google'], ['name' => '2026-08-18']],
                        'metrics' => [4],
                    ],
                ],
            ]);

        $service = $this->makeService($client);
        $rows = $service->fetchSearchEnginesVisitsStats(
            Carbon::parse('2026-08-18'),
            Carbon::parse('2026-08-18'),
            YandexMetrikaIntegrationSettingsData::VISITS_METRIC_VISITS
        );

        $this->assertSame('ym:s:visits', $captured['metrics']);
        $this->assertSame('ym:s:<attribution>SearchEngineRoot,ym:s:date', $captured['dimensions']);
        $this->assertStringContainsString("ym:s:<attribution>TrafficSource=='organic'", (string) ($captured['filters'] ?? ''));
        $this->assertStringNotContainsString('SearchEngineRoot=@', (string) ($captured['filters'] ?? ''));
        $this->assertSame('yandex', $rows[0]['search_engine']);
        $this->assertSame('Яндекс', $rows[0]['search_engine_label']);
        $this->assertSame(12, $rows[0]['value']);
        $this->assertSame('2026-08-18', $rows[0]['month']);
        $this->assertSame('google', $rows[1]['search_engine']);
        $this->assertSame(4, $rows[1]['value']);
    }

    #[Test]
    public function test_fetch_uses_users_metric_and_date_dimension_per_month_slice(): void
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
                            'dimensions' => [['id' => 'yandex', 'name' => 'Яндекс'], ['name' => '2026-07-15']],
                            'metrics' => [8],
                        ],
                    ],
                ],
                [
                    'total_rows' => 1,
                    'data' => [
                        [
                            'dimensions' => [['id' => 'yandex', 'name' => 'Яндекс'], ['name' => '2026-08-10']],
                            'metrics' => [11],
                        ],
                    ],
                ],
            );

        $service = $this->makeService($client);
        $rows = $service->fetchSearchEnginesVisitsStats(
            Carbon::parse('2026-07-01'),
            Carbon::parse('2026-08-18'),
            YandexMetrikaIntegrationSettingsData::VISITS_METRIC_USERS
        );

        $this->assertCount(2, $captured);
        $this->assertSame('ym:s:users', $captured[1]['metrics']);
        $this->assertSame('ym:s:<attribution>SearchEngineRoot,ym:s:date', $captured[1]['dimensions']);
        $this->assertCount(2, $rows);
        $this->assertSame('2026-07-15', $rows[0]['month']);
        $this->assertSame(8, $rows[0]['value']);
        $this->assertSame('2026-08-10', $rows[1]['month']);
        $this->assertSame(11, $rows[1]['value']);
    }

    #[Test]
    public function test_fetch_applies_search_engine_root_filter(): void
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
                'total_rows' => 1,
                'data' => [
                    ['dimensions' => [['id' => 'yandex', 'name' => 'Яндекс'], ['name' => '2026-08-18']], 'metrics' => [10]],
                ],
            ]);

        $rows = $this->makeService($client)->fetchSearchEnginesVisitsStats(
            Carbon::parse('2026-08-18'),
            Carbon::parse('2026-08-18'),
            YandexMetrikaIntegrationSettingsData::VISITS_METRIC_VISITS,
            null,
            YandexMetrikaIntegrationSettingsData::DEFAULT_DATA_MODE,
            YandexMetrikaIntegrationSettingsData::DEFAULT_ATTRIBUTION_MODEL,
            null,
            null,
            false,
            ['yandex']
        );

        $this->assertStringContainsString("ym:s:<attribution>SearchEngineRoot=@'yandex'", (string) ($captured['filters'] ?? ''));
        $this->assertCount(1, $rows);
        $this->assertSame('yandex', $rows[0]['search_engine']);
        $this->assertSame(10, $rows[0]['value']);
    }

    #[Test]
    public function test_list_search_engine_root_options(): void
    {
        $client = Mockery::mock(YandexMetrikaClientInterface::class);
        $client->shouldReceive('getVisitsReport')->once()->andReturn([
            'data' => [
                ['dimensions' => [['id' => 'google', 'name' => 'Google']], 'metrics' => [2]],
                ['dimensions' => [['id' => 'yandex', 'name' => 'Яндекс']], 'metrics' => [5]],
            ],
        ]);

        $options = $this->makeService($client)->listSearchEngineRootOptions(
            Carbon::parse('2026-07-20'),
            Carbon::parse('2026-08-18')
        );

        $this->assertSame([
            ['id' => 'google', 'name' => 'Google'],
            ['id' => 'yandex', 'name' => 'Яндекс'],
        ], $options);
    }

    #[Test]
    public function test_count_for_date_sums_all_engines(): void
    {
        config(['app.timezone' => 'Asia/Yekaterinburg']);
        $client = Mockery::mock(YandexMetrikaClientInterface::class);
        $client->shouldReceive('getVisitsReport')->twice()
            ->with(Mockery::on(fn (array $params): bool => ! array_key_exists('timezone', $params)
                && $params['date1'] === '2026-08-18' && $params['date2'] === '2026-08-18'
                && $params['attribution'] === 'cross_device_last_significant'))
            ->andReturn([
            'total_rows' => 2,
            'data' => [
                ['dimensions' => [['id' => 'yandex', 'name' => 'Яндекс'], ['name' => '2026-08-18']], 'metrics' => [7]],
                ['dimensions' => [['id' => 'google', 'name' => 'Google'], ['name' => '2026-08-18']], 'metrics' => [2]],
            ],
        ]);

        $service = $this->makeService($client);
        $date = Carbon::parse('2026-08-18', 'Europe/Moscow');
        $count = $service->countSearchEnginesVisitsForDate([
            'oauth_token' => 'token',
            'oauth_yandex_login' => 'login',
            'counter_id' => 123,
            'counter_time_zone' => 'Europe/Moscow',
            'visits_metric' => 'visits',
            'data_mode' => 'with_robots',
            'attribution_model' => 'lastsign',
            'search_engines_all' => true,
        ], $date);
        $rows = $service->fetchSearchEnginesVisitsStats($date, $date, 'visits', null, 'with_robots', 'lastsign', 'Europe/Moscow', 'Europe/Moscow');
        $this->assertSame($count, array_sum(array_column($rows, 'value')));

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
