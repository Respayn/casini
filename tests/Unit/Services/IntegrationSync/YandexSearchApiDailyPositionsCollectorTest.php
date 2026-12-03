<?php

namespace Tests\Unit\Services\IntegrationSync;

use App\Models\Agency;
use App\Models\Integration;
use App\Models\IntegrationProject;
use App\Models\Project;
use App\Models\SerpPosition;
use App\Models\YandexSearchApiDailyTopPercent;
use App\Models\YandexSearchApiIncompleteDay;
use App\Services\IntegrationSync\Collectors\YandexSearchApiDailyPositionsCollector;
use App\Services\YandexSearchApi\YandexSearchApiAuthException;
use App\Services\YandexSearchApi\YandexSearchApiCollectInterrupted;
use App\Services\YandexSearchApi\YandexSearchApiRateLimitedException;
use App\Services\YandexSearchApi\YandexSearchApiSerpSyncService;
use App\Services\YandexSearchApiService;
use Database\Seeders\IntegrationSeeder;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class YandexSearchApiDailyPositionsCollectorTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('agencies')
            || ! Schema::hasTable('integrations')
            || ! Schema::hasTable('serp_tasks')
            || ! Schema::hasTable('yandex_search_api_incomplete_days')
        ) {
            $this->markTestSkipped('Нужна схема БД с agencies, integrations, serp_tasks и incomplete_days');
        }

        $this->seed(IntegrationSeeder::class);

        if (Agency::query()->doesntExist()) {
            Agency::factory()->create(['time_zone' => 'UTC']);
        }
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_supports_project_requires_enabled_search_api_and_credentials(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
        ]);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['купить холодильник']],
                ],
            ],
        ]);

        $collector = app(YandexSearchApiDailyPositionsCollector::class);

        $this->assertTrue($collector->supportsProject($project->id));
    }

    public function test_collect_range_for_past_day_skips_api_and_recalculates_from_positions(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'Asia/Yekaterinburg']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один', 'фраза два']],
                ],
            ],
        ]);

        $serpSync = app(YandexSearchApiSerpSyncService::class);
        $taskIds = $serpSync->syncFromSettings($project->id, [
            ['code' => 213, 'phrases' => ['фраза один', 'фраза два']],
        ]);

        $pastDate = Carbon::parse('2026-08-01');
        foreach ($taskIds as $index => $taskId) {
            SerpPosition::query()->create([
                'serp_task_id' => $taskId,
                'check_date' => $pastDate->toDateString(),
                'position' => $index === 0 ? 3 : 20,
                'url' => $index === 0 ? 'https://example.com' : null,
            ]);
        }

        Http::fake();

        $collector = app(YandexSearchApiDailyPositionsCollector::class);
        $result = $collector->collectRange($project->id, $pastDate->copy(), $pastDate->copy());

        $this->assertTrue($result->ok);
        Http::assertNothingSent();

        $row = YandexSearchApiDailyTopPercent::query()
            ->where('project_id', $project->id)
            ->whereDate('date', $pastDate->toDateString())
            ->first();

        $this->assertNotNull($row);
        $this->assertSame(50.0, (float) $row->top_10_percent);
        $this->assertSame(2, (int) $row->phrases_count);
    }

    public function test_collect_range_fails_with_requeue_when_rate_lock_busy(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.collect_time_budget_seconds' => 540,
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'UTC']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один']],
                ],
            ],
        ]);

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andThrow(new LockTimeoutException('lock wait exceeded'));
        $searchApi->shouldNotReceive('resolvePositionForDomain');

        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $collector = app(YandexSearchApiDailyPositionsCollector::class);
        $result = $collector->collectRange(
            $project->id,
            Carbon::parse('2026-12-01', 'UTC'),
            Carbon::parse('2026-12-01', 'UTC'),
        );

        $this->assertFalse($result->ok);
        $this->assertTrue($result->requeue);
        $this->assertStringContainsString('занят', (string) $result->error);
        $this->assertSame(0, SerpPosition::query()->count());
    }

    public function test_collect_range_stops_on_time_budget_and_resumes_from_cursor(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.base_url' => 'https://searchapi.test/v2/web/search',
            'services.yandex_search_api.min_interval_ms' => 0,
            'services.yandex_search_api.collect_time_budget_seconds' => 5,
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'UTC']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один', 'фраза два', 'фраза три']],
                ],
            ],
        ]);

        $callCount = 0;
        Http::fake(function () use (&$callCount) {
            $callCount++;

            // Первая фраза: один 429, затем успех и сдвиг часов за бюджет.
            if ($callCount === 1) {
                return Http::response(['message' => 'rate quota limit exceed'], 429);
            }

            if ($callCount === 2) {
                Carbon::setTestNow(Carbon::now()->addSeconds(10));

                return Http::response([
                    'groups' => [
                        ['documents' => [['url' => 'https://example.com', 'title' => 'Example']]],
                    ],
                ], 200);
            }

            return Http::response([
                'groups' => [
                    ['documents' => [['url' => 'https://example.com', 'title' => 'Example']]],
                ],
            ], 200);
        });

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $day = Carbon::parse('2026-12-01', 'UTC');
        $collector = app(YandexSearchApiDailyPositionsCollector::class);

        $first = $collector->collectRange($project->id, $day->copy(), $day->copy());
        $this->assertFalse($first->ok);
        $this->assertTrue($first->requeue);
        $this->assertStringContainsString('лимиту времени', (string) $first->error);
        $this->assertSame(1, SerpPosition::query()->count());
        $this->assertSame(2, $callCount);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:10:00', 'UTC'));
        $second = $collector->collectRange($project->id, $day->copy(), $day->copy());
        $this->assertTrue($second->ok);
        $this->assertSame(3, SerpPosition::query()->count());
        $this->assertSame(4, $callCount);

        Carbon::setTestNow();
    }

    public function test_collect_range_keeps_previous_top_percent_when_lock_busy_after_first_phrase(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.collect_time_budget_seconds' => 540,
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'UTC']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один', 'фраза два']],
                ],
            ],
        ]);

        $day = Carbon::parse('2026-12-01', 'UTC');
        YandexSearchApiDailyTopPercent::upsertDaily($project->id, $day->toDateString(), 40.0, 5);

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andReturn([
                ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
            ]);
        $searchApi->shouldReceive('resolvePositionForDomain')
            ->once()
            ->andReturn(1);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andThrow(new LockTimeoutException('lock wait exceeded'));

        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $collector = app(YandexSearchApiDailyPositionsCollector::class);

        $first = $collector->collectRange($project->id, $day->copy(), $day->copy());
        $this->assertFalse($first->ok);
        $this->assertTrue($first->requeue);
        $this->assertSame(1, SerpPosition::query()->count());

        $rowAfterFail = YandexSearchApiDailyTopPercent::query()
            ->where('project_id', $project->id)
            ->whereDate('date', $day->toDateString())
            ->first();
        $this->assertNotNull($rowAfterFail);
        $this->assertSame(40.0, (float) $rowAfterFail->top_10_percent);
        $this->assertSame(5, (int) $rowAfterFail->phrases_count);

        $searchApiResume = Mockery::mock(YandexSearchApiService::class);
        $searchApiResume->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApiResume->shouldReceive('searchWeb')
            ->once()
            ->andReturn([
                ['position' => 20, 'url' => 'https://other.ru', 'title' => 'Two'],
            ]);
        $searchApiResume->shouldReceive('resolvePositionForDomain')
            ->once()
            ->andReturn(20);
        $this->app->instance(YandexSearchApiService::class, $searchApiResume);

        $second = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy());
        $this->assertTrue($second->ok);
        $this->assertSame(2, SerpPosition::query()->count());

        $rowAfterOk = YandexSearchApiDailyTopPercent::query()
            ->where('project_id', $project->id)
            ->whereDate('date', $day->toDateString())
            ->first();
        $this->assertNotNull($rowAfterOk);
        $this->assertSame(50.0, (float) $rowAfterOk->top_10_percent);
        $this->assertSame(2, (int) $rowAfterOk->phrases_count);
    }

    public function test_collect_range_requeues_on_connection_timeout_and_resumes_failed_phrase(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.collect_time_budget_seconds' => 540,
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'UTC']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один', 'фраза два']],
                ],
            ],
        ]);

        $day = Carbon::parse('2026-12-01', 'UTC');
        $phrasesSeen = [];

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->withArgs(function (string $phrase) use (&$phrasesSeen) {
                $phrasesSeen[] = $phrase;

                return $phrase === 'фраза один';
            })
            ->andReturn([
                ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
            ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->withArgs(function (string $phrase) use (&$phrasesSeen) {
                $phrasesSeen[] = $phrase;

                return $phrase === 'фраза два';
            })
            ->andThrow(new ConnectionException('cURL error 28: Connection timed out'));

        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $first = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy());

        $this->assertFalse($first->ok);
        $this->assertTrue($first->requeue);
        $this->assertSame(1, SerpPosition::query()->count());
        $this->assertSame(['фраза один', 'фраза два'], $phrasesSeen);

        $phrasesSeen = [];
        $searchApiResume = Mockery::mock(YandexSearchApiService::class);
        $searchApiResume->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApiResume->shouldReceive('searchWeb')
            ->once()
            ->withArgs(function (string $phrase) use (&$phrasesSeen) {
                $phrasesSeen[] = $phrase;

                return $phrase === 'фраза два';
            })
            ->andReturn([
                ['position' => 2, 'url' => 'https://example.com/two', 'title' => 'Two'],
            ]);
        $searchApiResume->shouldReceive('resolvePositionForDomain')->once()->andReturn(2);
        $this->app->instance(YandexSearchApiService::class, $searchApiResume);

        $second = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy());

        $this->assertTrue($second->ok);
        $this->assertSame(2, SerpPosition::query()->count());
        $this->assertSame(['фраза два'], $phrasesSeen);
    }

    public function test_collect_range_skips_finished_day_on_retry_of_period(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.collect_time_budget_seconds' => 540,
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'UTC']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один']],
                ],
            ],
        ]);

        $yesterday = Carbon::parse('2026-11-30', 'UTC');
        $today = Carbon::parse('2026-12-01', 'UTC');
        $apiCalls = 0;

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('searchWeb')
            ->twice()
            ->andReturnUsing(function () use (&$apiCalls) {
                $apiCalls++;

                if ($apiCalls === 1) {
                    return [
                        ['position' => 1, 'url' => 'https://example.com', 'title' => 'Yesterday'],
                    ];
                }

                throw new ConnectionException('cURL error 28: Connection timed out');
            });
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $first = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $yesterday->copy(), $today->copy());

        $this->assertFalse($first->ok);
        $this->assertTrue($first->requeue);
        $this->assertSame(2, $apiCalls);
        $this->assertSame(1, SerpPosition::query()->count());

        $apiCalls = 0;
        $searchApiResume = Mockery::mock(YandexSearchApiService::class);
        $searchApiResume->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApiResume->shouldReceive('searchWeb')
            ->once()
            ->andReturnUsing(function () use (&$apiCalls) {
                $apiCalls++;

                return [
                    ['position' => 2, 'url' => 'https://example.com/today', 'title' => 'Today'],
                ];
            });
        $searchApiResume->shouldReceive('resolvePositionForDomain')->once()->andReturn(2);
        $this->app->instance(YandexSearchApiService::class, $searchApiResume);

        $second = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $yesterday->copy(), $today->copy());

        $this->assertTrue($second->ok);
        $this->assertSame(1, $apiCalls);
        $this->assertSame(2, SerpPosition::query()->count());
    }

    public function test_collect_range_stops_on_auth_error_without_requeue(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.collect_time_budget_seconds' => 540,
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'UTC']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один', 'фраза два']],
                ],
            ],
        ]);

        $day = Carbon::parse('2026-12-01', 'UTC');
        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andThrow(new YandexSearchApiAuthException('Yandex Search API: ошибка авторизации HTTP 401'));
        $searchApi->shouldNotReceive('resolvePositionForDomain');
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $result = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy());

        $this->assertFalse($result->ok);
        $this->assertFalse($result->requeue);
        $this->assertStringContainsString('авторизации', (string) $result->error);
        $this->assertSame(0, SerpPosition::query()->count());
    }

    public function test_historical_recalc_keeps_previous_aggregate_when_day_incomplete(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.collect_time_budget_seconds' => 540,
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'UTC']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один', 'фраза два']],
                ],
            ],
        ]);

        $day = Carbon::parse('2026-12-01', 'UTC');
        YandexSearchApiDailyTopPercent::upsertDaily($project->id, $day->toDateString(), 40.0, 5);

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andReturn([
                ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
            ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andThrow(new ConnectionException('cURL error 28: Connection timed out'));
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $first = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy());
        $this->assertFalse($first->ok);
        $this->assertTrue($first->requeue);
        $this->assertTrue(
            YandexSearchApiIncompleteDay::query()
                ->where('project_id', $project->id)
                ->whereDate('date', $day->toDateString())
                ->exists()
        );

        Cache::flush();
        // Два полуночи: 1 декабря уже старше «вчера», API не зовут.
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'UTC'));
        Http::fake();

        $second = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy());

        $this->assertTrue($second->ok);
        Http::assertNothingSent();

        $row = YandexSearchApiDailyTopPercent::query()
            ->where('project_id', $project->id)
            ->whereDate('date', $day->toDateString())
            ->first();
        $this->assertNotNull($row);
        $this->assertSame(40.0, (float) $row->top_10_percent);
        $this->assertSame(5, (int) $row->phrases_count);
    }

    public function test_historical_recalc_skips_aggregate_when_incomplete_without_previous(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.collect_time_budget_seconds' => 540,
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'UTC']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один', 'фраза два']],
                ],
            ],
        ]);

        $day = Carbon::parse('2026-12-01', 'UTC');
        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andReturn([
                ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
            ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andThrow(new ConnectionException('cURL error 28: Connection timed out'));
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy());

        $this->assertSame(
            0,
            YandexSearchApiDailyTopPercent::query()->where('project_id', $project->id)->count()
        );

        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'UTC'));
        Http::fake();

        $result = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy());

        $this->assertTrue($result->ok);
        $this->assertSame(
            0,
            YandexSearchApiDailyTopPercent::query()->where('project_id', $project->id)->count()
        );
    }

    public function test_collect_range_respects_earlier_job_deadline(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.collect_time_budget_seconds' => 540,
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'UTC']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один', 'фраза два']],
                ],
            ],
        ]);

        $jobStartedAt = Carbon::parse('2026-12-01 12:00:00', 'UTC');
        $jobDeadline = $jobStartedAt->copy()->addSeconds(540);
        $workerKillAt = $jobStartedAt->copy()->addSeconds(600);

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andReturnUsing(function () use ($jobDeadline) {
                Carbon::setTestNow($jobDeadline->copy()->addSecond());

                return [
                    ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
                ];
            });
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow($jobStartedAt->copy()->addSeconds(90));
        $day = Carbon::parse('2026-12-01', 'UTC');
        $result = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy(), $jobDeadline);

        $this->assertFalse($result->ok);
        $this->assertTrue($result->requeue);
        $this->assertStringContainsString('лимиту времени', (string) $result->error);
        $this->assertSame(1, SerpPosition::query()->count());
        $this->assertTrue(Carbon::now()->lt($workerKillAt));
        $this->assertTrue(
            YandexSearchApiIncompleteDay::query()
                ->where('project_id', $project->id)
                ->whereDate('date', $day->toDateString())
                ->exists()
        );
    }

    public function test_settings_change_invalidates_day_done_and_cursor(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.collect_time_budget_seconds' => 540,
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'UTC']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        $link = IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один']],
                ],
            ],
        ]);

        $yesterday = Carbon::parse('2026-11-30', 'UTC');
        $today = Carbon::parse('2026-12-01', 'UTC');
        $apiCalls = 0;

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('searchWeb')
            ->twice()
            ->andReturnUsing(function () use (&$apiCalls) {
                $apiCalls++;

                if ($apiCalls === 1) {
                    return [
                        ['position' => 1, 'url' => 'https://example.com', 'title' => 'Yesterday'],
                    ];
                }

                throw new ConnectionException('cURL error 28: Connection timed out');
            });
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $first = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $yesterday->copy(), $today->copy());
        $this->assertFalse($first->ok);
        $this->assertSame(2, $apiCalls);

        $link->update([
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один', 'фраза два']],
                ],
            ],
        ]);

        $apiCalls = 0;
        $searchApiResume = Mockery::mock(YandexSearchApiService::class);
        $searchApiResume->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApiResume->shouldReceive('searchWeb')
            ->times(4)
            ->andReturnUsing(function () use (&$apiCalls) {
                $apiCalls++;

                return [
                    ['position' => $apiCalls, 'url' => 'https://example.com/'.$apiCalls, 'title' => 'P'.$apiCalls],
                ];
            });
        $searchApiResume->shouldReceive('resolvePositionForDomain')
            ->times(4)
            ->andReturnUsing(fn () => 1);
        $this->app->instance(YandexSearchApiService::class, $searchApiResume);

        $second = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $yesterday->copy(), $today->copy());

        $this->assertTrue($second->ok);
        $this->assertSame(4, $apiCalls);
        $this->assertSame(4, SerpPosition::query()->count());
    }

    public function test_collect_range_keeps_incomplete_day_after_exhausted_429(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.collect_time_budget_seconds' => 540,
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'UTC']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один', 'фраза два']],
                ],
            ],
        ]);

        $day = Carbon::parse('2026-12-01', 'UTC');
        YandexSearchApiDailyTopPercent::upsertDaily($project->id, $day->toDateString(), 80.0, 5);

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andReturn([
                ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
            ]);
        $searchApi->shouldReceive('resolvePositionForDomain')
            ->once()
            ->andReturn(1);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andThrow(new YandexSearchApiRateLimitedException(
                'Яндекс ограничил частоту запросов Search API. Съём продолжится со следующей попытки.'
            ));

        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $result = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy());

        $this->assertFalse($result->ok);
        $this->assertTrue($result->requeue);
        $this->assertFalse($result->continueManual);
        $this->assertSame(1, SerpPosition::query()->count());
        $this->assertTrue(
            YandexSearchApiIncompleteDay::query()
                ->where('project_id', $project->id)
                ->whereDate('date', $day->toDateString())
                ->exists()
        );

        $row = YandexSearchApiDailyTopPercent::query()
            ->where('project_id', $project->id)
            ->whereDate('date', $day->toDateString())
            ->first();
        $this->assertNotNull($row);
        $this->assertSame(80.0, (float) $row->top_10_percent);
        $this->assertSame(5, (int) $row->phrases_count);
    }

    public function test_collect_range_marks_continue_manual_on_time_budget(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.collect_time_budget_seconds' => 540,
        ]);

        Agency::query()->orderBy('id')->first()
            ?->update(['time_zone' => 'UTC']);

        $integration = Integration::query()->where('code', 'yandex_search_api')->firstOrFail();
        $project = Project::factory()->create([
            'is_active' => true,
            'domain' => 'example.com',
        ]);

        IntegrationProject::query()->create([
            'project_id' => $project->id,
            'integration_id' => $integration->id,
            'is_enabled' => true,
            'settings' => [
                'regions' => [
                    ['code' => 213, 'phrases' => ['фраза один', 'фраза два']],
                ],
            ],
        ]);

        $day = Carbon::parse('2026-12-01', 'UTC');

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andReturn([
                ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
            ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $searchApi->shouldReceive('searchWeb')
            ->once()
            ->andThrow(new YandexSearchApiCollectInterrupted(
                'Съём Search API остановлен по лимиту времени. Продолжение со следующей попытки.'
            ));

        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $result = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy());

        $this->assertFalse($result->ok);
        $this->assertTrue($result->requeue);
        $this->assertTrue($result->continueManual);
        $this->assertSame(1, SerpPosition::query()->count());
    }
}
