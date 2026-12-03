<?php

namespace Tests\Unit\Services\IntegrationSync;

use App\Data\IntegrationSync\IntegrationSyncCollectContext;
use App\Enums\YandexSearchApiDeferredOrderStatus;
use App\Models\Agency;
use App\Models\Integration;
use App\Models\IntegrationProject;
use App\Models\Project;
use App\Models\SerpPosition;
use App\Models\YandexSearchApiDailyTopPercent;
use App\Models\YandexSearchApiDeferredOrder;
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
            || ! Schema::hasTable('yandex_search_api_deferred_orders')
        ) {
            $this->markTestSkipped('Нужна схема БД с agencies, integrations, serp_tasks, incomplete_days и deferred_orders');
        }

        $this->seed(IntegrationSeeder::class);

        if (Agency::query()->doesntExist()) {
            Agency::factory()->create(['time_zone' => 'UTC']);
        }

        config([
            'services.yandex_search_api.async_url' => 'https://searchapi.test/v2/web/searchAsync',
            'services.yandex_search_api.operations_base_url' => 'https://operation.test/operations',
            'services.yandex_search_api.deferred_min_wait_seconds' => 0,
            'services.yandex_search_api.deferred_order_window_force_open' => true,
            'services.yandex_search_api.min_interval_ms' => 0,
        ]);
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
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->andThrow(new LockTimeoutException('lock wait exceeded'));
        $searchApi->shouldNotReceive('resolvePositionForDomain');

        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $collector = app(YandexSearchApiDailyPositionsCollector::class);
        $result = $collector->collectRange(
            $project->id,
            Carbon::parse('2026-12-01', 'UTC'),
            Carbon::parse('2026-12-01', 'UTC'),
            requireCompleteSnapshot: true,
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
            'services.yandex_search_api.collect_time_budget_seconds' => 540,
            'services.yandex_search_api.deferred_min_wait_seconds' => 0,
            'services.yandex_search_api.deferred_order_window_force_open' => true,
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

        $day = Carbon::parse('2026-12-01', 'UTC');

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->once()->andReturn('op-1');
        $searchApi->shouldReceive('fetchAsyncSearchResults')->once()->andReturn([
            ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
        ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $searchApi->shouldReceive('searchWebAsync')
            ->once()
            ->andThrow(new YandexSearchApiCollectInterrupted(
                'Съём Search API остановлен по лимиту времени. Продолжение со следующей попытки.'
            ));
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $first = app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            $day->copy(),
            $day->copy(),
            requireCompleteSnapshot: true,
        );
        $this->assertFalse($first->ok);
        $this->assertTrue($first->deferRetry);
        $this->assertStringContainsString('лимиту времени', (string) $first->error);
        $this->assertSame(1, SerpPosition::query()->count());

        $searchApiResume = Mockery::mock(YandexSearchApiService::class);
        $searchApiResume->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApiResume->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApiResume->shouldReceive('searchWebAsync')->twice()->andReturn('op-2', 'op-3');
        $searchApiResume->shouldReceive('fetchAsyncSearchResults')->twice()->andReturn(
            [['position' => 2, 'url' => 'https://example.com/2', 'title' => 'Two']],
            [['position' => 3, 'url' => 'https://example.com/3', 'title' => 'Three']],
        );
        $searchApiResume->shouldReceive('resolvePositionForDomain')->twice()->andReturn(2, 3);
        $this->app->instance(YandexSearchApiService::class, $searchApiResume);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:10:00', 'UTC'));
        $second = app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            $day->copy(),
            $day->copy(),
            requireCompleteSnapshot: true,
        );
        $this->assertTrue($second->ok);
        $this->assertSame(3, SerpPosition::query()->count());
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
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->once()->andReturn('op-1');
        $searchApi->shouldReceive('fetchAsyncSearchResults')->once()->andReturn([
            ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
        ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $searchApi->shouldReceive('searchWebAsync')
            ->once()
            ->andThrow(new LockTimeoutException('lock wait exceeded'));
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $first = app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            $day->copy(),
            $day->copy(),
            requireCompleteSnapshot: true,
        );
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
        $searchApiResume->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApiResume->shouldReceive('searchWebAsync')->once()->andReturn('op-2');
        $searchApiResume->shouldReceive('fetchAsyncSearchResults')->once()->andReturn([
            ['position' => 20, 'url' => 'https://other.ru', 'title' => 'Two'],
        ]);
        $searchApiResume->shouldReceive('resolvePositionForDomain')->once()->andReturn(20);
        $this->app->instance(YandexSearchApiService::class, $searchApiResume);

        $second = app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            $day->copy(),
            $day->copy(),
            requireCompleteSnapshot: true,
        );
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
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')
            ->once()
            ->withArgs(function (string $phrase) use (&$phrasesSeen) {
                $phrasesSeen[] = $phrase;

                return $phrase === 'фраза один';
            })
            ->andReturn('op-1');
        $searchApi->shouldReceive('fetchAsyncSearchResults')->once()->andReturn([
            ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
        ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $searchApi->shouldReceive('searchWebAsync')
            ->once()
            ->withArgs(function (string $phrase) use (&$phrasesSeen) {
                $phrasesSeen[] = $phrase;

                return $phrase === 'фраза два';
            })
            ->andThrow(new ConnectionException('cURL error 28: Connection timed out'));

        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $first = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy(),
                requireCompleteSnapshot: true,
            );

        $this->assertFalse($first->ok);
        $this->assertTrue($first->requeue);
        $this->assertSame(1, SerpPosition::query()->count());
        $this->assertSame(['фраза один', 'фраза два'], $phrasesSeen);

        $phrasesSeen = [];
        $searchApiResume = Mockery::mock(YandexSearchApiService::class);
        $searchApiResume->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApiResume->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApiResume->shouldReceive('searchWebAsync')
            ->once()
            ->withArgs(function (string $phrase) use (&$phrasesSeen) {
                $phrasesSeen[] = $phrase;

                return $phrase === 'фраза два';
            })
            ->andReturn('op-2');
        $searchApiResume->shouldReceive('fetchAsyncSearchResults')->once()->andReturn([
            ['position' => 2, 'url' => 'https://example.com/two', 'title' => 'Two'],
        ]);
        $searchApiResume->shouldReceive('resolvePositionForDomain')->once()->andReturn(2);
        $this->app->instance(YandexSearchApiService::class, $searchApiResume);

        $second = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy(),
                requireCompleteSnapshot: true,
            );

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
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')
            ->andReturnUsing(function () use (&$apiCalls) {
                $apiCalls++;

                if ($apiCalls === 1) {
                    return 'op-1';
                }

                throw new ConnectionException('cURL error 28: Connection timed out');
            });
        $searchApi->shouldReceive('fetchAsyncSearchResults')->andReturn([
            ['position' => 1, 'url' => 'https://example.com', 'title' => 'Yesterday'],
        ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $first = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $yesterday->copy(), $today->copy(),
                requireCompleteSnapshot: true,
            );

        $this->assertFalse($first->ok);
        $this->assertTrue($first->requeue);
        $this->assertSame(2, $apiCalls);
        $this->assertSame(1, SerpPosition::query()->count());

        $apiCalls = 0;
        $searchApiResume = Mockery::mock(YandexSearchApiService::class);
        $searchApiResume->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApiResume->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApiResume->shouldReceive('searchWebAsync')->andReturnUsing(function () use (&$apiCalls) {
            $apiCalls++;

            return 'op-today';
        });
        $searchApiResume->shouldReceive('fetchAsyncSearchResults')->andReturn([
            ['position' => 2, 'url' => 'https://example.com/today', 'title' => 'Today'],
        ]);
        $searchApiResume->shouldReceive('resolvePositionForDomain')->once()->andReturn(2);
        $this->app->instance(YandexSearchApiService::class, $searchApiResume);

        $second = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $yesterday->copy(), $today->copy(),
                requireCompleteSnapshot: true,
            );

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
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->andThrow(new YandexSearchApiAuthException('Yandex Search API: ошибка авторизации HTTP 401'));
        $searchApi->shouldNotReceive('resolvePositionForDomain');
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $result = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy(),
                requireCompleteSnapshot: true,
            );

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
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->once()->andReturn('op-1');
        $searchApi->shouldReceive('fetchAsyncSearchResults')->once()->andReturn([
            ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
        ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $searchApi->shouldReceive('searchWebAsync')
            ->once()
            ->andThrow(new ConnectionException('cURL error 28: Connection timed out'));
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $first = app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            $day->copy(),
            $day->copy(),
            requireCompleteSnapshot: true,
        );
        $this->assertFalse($first->ok);
        $this->assertTrue($first->requeue);
        $this->assertTrue(
            YandexSearchApiIncompleteDay::query()
                ->where('project_id', $project->id)
                ->whereDate('date', $day->toDateString())
                ->exists()
        );

        Cache::flush();
        // Backfill: 1 декабря уже старше «вчера», операции не трогаем, прежний ТОП оставляем.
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
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->once()->andReturn('op-1');
        $searchApi->shouldReceive('fetchAsyncSearchResults')->once()->andReturn([
            ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
        ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $searchApi->shouldReceive('searchWebAsync')
            ->once()
            ->andThrow(new ConnectionException('cURL error 28: Connection timed out'));
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            $day->copy(),
            $day->copy(),
            requireCompleteSnapshot: true,
        );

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
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')
            ->once()
            ->andReturnUsing(function () use ($jobDeadline) {
                Carbon::setTestNow($jobDeadline->copy()->addSecond());

                return 'op-deadline';
            });
        $searchApi->shouldReceive('fetchAsyncSearchResults')->andReturn([
            ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
        ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->zeroOrMoreTimes()->andReturn(1);
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow($jobStartedAt->copy()->addSeconds(90));
        $day = Carbon::parse('2026-12-01', 'UTC');
        $result = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy(), $jobDeadline,
                requireCompleteSnapshot: true,
            );

        $this->assertFalse($result->ok);
        $this->assertTrue($result->deferRetry);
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
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')
            ->andReturnUsing(function () use (&$apiCalls) {
                $apiCalls++;

                if ($apiCalls === 1) {
                    return 'op-1';
                }

                throw new ConnectionException('cURL error 28: Connection timed out');
            });
        $searchApi->shouldReceive('fetchAsyncSearchResults')->andReturn([
            ['position' => 1, 'url' => 'https://example.com', 'title' => 'Yesterday'],
        ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $first = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $yesterday->copy(), $today->copy(),
                requireCompleteSnapshot: true,
            );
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
        $searchApiResume->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApiResume->shouldReceive('searchWebAsync')
            ->andReturnUsing(function () use (&$apiCalls) {
                $apiCalls++;

                return 'op-'.$apiCalls;
            });
        $searchApiResume->shouldReceive('fetchAsyncSearchResults')
            ->andReturnUsing(function () use (&$apiCalls) {
                return [
                    ['position' => $apiCalls, 'url' => 'https://example.com/'.$apiCalls, 'title' => 'P'.$apiCalls],
                ];
            });
        $searchApiResume->shouldReceive('resolvePositionForDomain')
            ->andReturnUsing(fn () => 1);
        $this->app->instance(YandexSearchApiService::class, $searchApiResume);

        $second = app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            $yesterday->copy(),
            $today->copy(),
            requireCompleteSnapshot: true,
        );

        $this->assertTrue($second->ok);
        // После смены списка фраз day_done/cursor сбрасываются: заказываем недостающие фразы за оба дня.
        $this->assertGreaterThanOrEqual(3, $apiCalls);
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
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->once()->andReturn('op-1');
        $searchApi->shouldReceive('fetchAsyncSearchResults')->once()->andReturn([
            ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
        ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $searchApi->shouldReceive('searchWebAsync')->once()->andThrow(new YandexSearchApiRateLimitedException(
            'Яндекс ограничил частоту запросов Search API. Съём продолжится со следующей попытки.'
        ));
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $result = app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            $day->copy(),
            $day->copy(),
            requireCompleteSnapshot: true,
        );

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
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')
            ->once()
            ->andReturn('op-1');
        $searchApi->shouldReceive('fetchAsyncSearchResults')
            ->once()
            ->andReturn([
                ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
            ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $searchApi->shouldReceive('searchWebAsync')
            ->once()
            ->andThrow(new YandexSearchApiCollectInterrupted(
                'Съём Search API остановлен по лимиту времени. Продолжение со следующей попытки.'
            ));

        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $result = app(YandexSearchApiDailyPositionsCollector::class)
            ->collectRange($project->id, $day->copy(), $day->copy(),
                requireCompleteSnapshot: true,
            );

        $this->assertFalse($result->ok);
        $this->assertTrue($result->deferRetry);
        $this->assertFalse($result->continueManual);
        $this->assertSame(1, SerpPosition::query()->count());
    }

    public function test_stale_day_still_polls_existing_ordered_operation(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.deferred_min_wait_seconds' => 0,
            'services.yandex_search_api.deferred_order_window_force_open' => true,
        ]);

        Agency::query()->orderBy('id')->first()?->update(['time_zone' => 'UTC']);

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

        $taskIds = app(YandexSearchApiSerpSyncService::class)->syncFromSettings($project->id, [
            ['code' => 213, 'phrases' => ['фраза один']],
        ]);
        $taskId = (int) $taskIds[0];
        $staleDate = '2026-11-30';

        YandexSearchApiIncompleteDay::query()->create([
            'project_id' => $project->id,
            'date' => $staleDate,
        ]);
        // now = 2 декабря 08:00 → «вчера» = 1 декабря; заказ ещё в TTL 12 ч.
        YandexSearchApiDeferredOrder::query()->create([
            'project_id' => $project->id,
            'serp_task_id' => $taskId,
            'check_date' => $staleDate,
            'operation_id' => 'op-stale-1',
            'status' => YandexSearchApiDeferredOrderStatus::Ordered,
            'ordered_at' => Carbon::parse('2026-12-01 22:00:00', 'UTC'),
        ]);

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->never();
        $searchApi->shouldReceive('fetchAsyncSearchResults')
            ->once()
            ->with('op-stale-1', Mockery::any())
            ->andReturn([
                ['position' => 1, 'url' => 'https://example.com', 'title' => 'One'],
            ]);
        $searchApi->shouldReceive('resolvePositionForDomain')->once()->andReturn(1);
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        // Целевой день 30 ноября старше «вчера» (1 декабря) - новые заказы запрещены, опрос ещё можно.
        Carbon::setTestNow(Carbon::parse('2026-12-02 08:00:00', 'UTC'));
        $result = app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            Carbon::parse($staleDate, 'UTC'),
            Carbon::parse($staleDate, 'UTC'),
            requireCompleteSnapshot: true,
        );

        $this->assertTrue($result->ok);
        $this->assertSame(1, SerpPosition::query()->whereDate('check_date', $staleDate)->count());
        $this->assertFalse(
            YandexSearchApiIncompleteDay::query()
                ->where('project_id', $project->id)
                ->whereDate('date', $staleDate)
                ->exists()
        );
    }

    public function test_stale_day_without_orders_fails_instead_of_false_success(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.deferred_order_window_force_open' => true,
        ]);

        Agency::query()->orderBy('id')->first()?->update(['time_zone' => 'UTC']);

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

        YandexSearchApiIncompleteDay::query()->create([
            'project_id' => $project->id,
            'date' => '2026-11-30',
        ]);

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->never();
        $searchApi->shouldReceive('fetchAsyncSearchResults')->never();
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-02 08:00:00', 'UTC'));
        $result = app(YandexSearchApiDailyPositionsCollector::class)->collect(
            new IntegrationSyncCollectContext(
                projectId: $project->id,
                targetDate: Carbon::parse('2026-11-30', 'UTC'),
            )
        );

        $this->assertFalse($result->ok);
        $this->assertFalse($result->requeue);
        $this->assertStringContainsString('истёк', (string) $result->error);
        $this->assertSame(0, SerpPosition::query()->count());
    }

    public function test_first_stale_night_run_without_orders_or_incomplete_fails(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.deferred_order_window_force_open' => true,
        ]);

        Agency::query()->orderBy('id')->first()?->update(['time_zone' => 'UTC']);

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
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->never();
        $searchApi->shouldReceive('fetchAsyncSearchResults')->never();
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        // Ночной collect() после смены даты: нет заказов и нет incomplete.
        Carbon::setTestNow(Carbon::parse('2026-12-02 08:00:00', 'UTC'));
        $result = app(YandexSearchApiDailyPositionsCollector::class)->collect(
            new IntegrationSyncCollectContext(
                projectId: $project->id,
                targetDate: Carbon::parse('2026-11-30', 'UTC'),
            )
        );

        $this->assertFalse($result->ok);
        $this->assertFalse($result->requeue);
        $this->assertStringContainsString('истёк', (string) $result->error);
        $this->assertSame(0, SerpPosition::query()->count());
        $this->assertTrue(
            YandexSearchApiIncompleteDay::query()
                ->where('project_id', $project->id)
                ->whereDate('date', '2026-11-30')
                ->exists()
        );
    }

    public function test_backfill_range_skips_incomplete_day_and_recalculates_next(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.deferred_order_window_force_open' => true,
        ]);

        Agency::query()->orderBy('id')->first()?->update(['time_zone' => 'UTC']);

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

        $taskIds = app(YandexSearchApiSerpSyncService::class)->syncFromSettings($project->id, [
            ['code' => 213, 'phrases' => ['фраза один']],
        ]);
        $taskId = (int) $taskIds[0];
        $incompleteDay = '2026-11-29';
        $completeDay = '2026-11-30';

        YandexSearchApiIncompleteDay::query()->create([
            'project_id' => $project->id,
            'date' => $incompleteDay,
        ]);
        YandexSearchApiDailyTopPercent::upsertDaily($project->id, $incompleteDay, 40.0, 5);

        SerpPosition::query()->create([
            'serp_task_id' => $taskId,
            'check_date' => $completeDay,
            'position' => 2,
            'url' => 'https://example.com',
        ]);

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->never();
        $searchApi->shouldReceive('fetchAsyncSearchResults')->never();
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-02 08:00:00', 'UTC'));
        $result = app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            Carbon::parse($incompleteDay, 'UTC'),
            Carbon::parse($completeDay, 'UTC'),
        );

        $this->assertTrue($result->ok);

        $kept = YandexSearchApiDailyTopPercent::query()
            ->where('project_id', $project->id)
            ->whereDate('date', $incompleteDay)
            ->first();
        $this->assertNotNull($kept);
        $this->assertSame(40.0, (float) $kept->top_10_percent);
        $this->assertSame(5, (int) $kept->phrases_count);

        $recalculated = YandexSearchApiDailyTopPercent::query()
            ->where('project_id', $project->id)
            ->whereDate('date', $completeDay)
            ->first();
        $this->assertNotNull($recalculated);
        $this->assertSame(100.0, (float) $recalculated->top_10_percent);
        $this->assertSame(1, (int) $recalculated->phrases_count);
    }

    public function test_backfill_range_skips_expired_ordered_and_recalculates_next(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.deferred_result_ttl_hours' => 12,
            'services.yandex_search_api.deferred_order_window_force_open' => true,
        ]);

        Agency::query()->orderBy('id')->first()?->update(['time_zone' => 'UTC']);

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

        $taskIds = app(YandexSearchApiSerpSyncService::class)->syncFromSettings($project->id, [
            ['code' => 213, 'phrases' => ['фраза один']],
        ]);
        $taskId = (int) $taskIds[0];
        $expiredDay = '2026-11-29';
        $completeDay = '2026-11-30';

        YandexSearchApiIncompleteDay::query()->create([
            'project_id' => $project->id,
            'date' => $expiredDay,
        ]);
        YandexSearchApiDailyTopPercent::upsertDaily($project->id, $expiredDay, 40.0, 5);
        YandexSearchApiDeferredOrder::query()->create([
            'project_id' => $project->id,
            'serp_task_id' => $taskId,
            'check_date' => $expiredDay,
            'operation_id' => 'op-expired',
            'status' => YandexSearchApiDeferredOrderStatus::Ordered,
            'ordered_at' => Carbon::parse('2026-11-29 01:00:00', 'UTC'),
        ]);

        SerpPosition::query()->create([
            'serp_task_id' => $taskId,
            'check_date' => $completeDay,
            'position' => 2,
            'url' => 'https://example.com',
        ]);

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->never();
        $searchApi->shouldReceive('fetchAsyncSearchResults')->never();
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-02 08:00:00', 'UTC'));
        $result = app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            Carbon::parse($expiredDay, 'UTC'),
            Carbon::parse($completeDay, 'UTC'),
        );

        $this->assertTrue($result->ok);

        $kept = YandexSearchApiDailyTopPercent::query()
            ->where('project_id', $project->id)
            ->whereDate('date', $expiredDay)
            ->first();
        $this->assertNotNull($kept);
        $this->assertSame(40.0, (float) $kept->top_10_percent);
        $this->assertSame(5, (int) $kept->phrases_count);

        $order = YandexSearchApiDeferredOrder::query()
            ->where('serp_task_id', $taskId)
            ->whereDate('check_date', $expiredDay)
            ->first();
        $this->assertNotNull($order);
        $this->assertSame(YandexSearchApiDeferredOrderStatus::Ordered, $order->status);
        $this->assertSame('op-expired', $order->operation_id);

        $recalculated = YandexSearchApiDailyTopPercent::query()
            ->where('project_id', $project->id)
            ->whereDate('date', $completeDay)
            ->first();
        $this->assertNotNull($recalculated);
        $this->assertSame(100.0, (float) $recalculated->top_10_percent);
        $this->assertSame(1, (int) $recalculated->phrases_count);
    }

    public function test_backfill_collect_range_recalculates_top_when_phrases_grew(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.deferred_order_window_force_open' => true,
        ]);

        Agency::query()->orderBy('id')->first()?->update(['time_zone' => 'UTC']);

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

        $taskIds = app(YandexSearchApiSerpSyncService::class)->syncFromSettings($project->id, [
            ['code' => 213, 'phrases' => ['фраза один', 'фраза два']],
        ]);
        $pastDate = '2026-11-30';

        // История: позиция только по первой фразе; вторую добавили позже.
        SerpPosition::query()->create([
            'serp_task_id' => $taskIds[0],
            'check_date' => $pastDate,
            'position' => 3,
            'url' => 'https://example.com',
        ]);
        YandexSearchApiDailyTopPercent::upsertDaily($project->id, $pastDate, 100.0, 1);

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->never();
        $searchApi->shouldReceive('fetchAsyncSearchResults')->never();
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-02 08:00:00', 'UTC'));

        $night = app(YandexSearchApiDailyPositionsCollector::class)->collect(
            new IntegrationSyncCollectContext(
                projectId: $project->id,
                targetDate: Carbon::parse($pastDate, 'UTC'),
            )
        );
        $this->assertFalse($night->ok);
        $this->assertStringContainsString('истёк', (string) $night->error);

        YandexSearchApiIncompleteDay::query()
            ->where('project_id', $project->id)
            ->whereDate('date', $pastDate)
            ->delete();

        $backfill = app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            Carbon::parse($pastDate, 'UTC'),
            Carbon::parse($pastDate, 'UTC'),
        );

        $this->assertTrue($backfill->ok);
        $this->assertFalse(
            YandexSearchApiIncompleteDay::query()
                ->where('project_id', $project->id)
                ->whereDate('date', $pastDate)
                ->exists()
        );

        $row = YandexSearchApiDailyTopPercent::query()
            ->where('project_id', $project->id)
            ->whereDate('date', $pastDate)
            ->first();
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->phrases_count);
        $this->assertSame(100.0, (float) $row->top_10_percent);
    }

    public function test_poll_429_keeps_existing_operation_id(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.deferred_min_wait_seconds' => 0,
            'services.yandex_search_api.deferred_order_window_force_open' => true,
        ]);

        Agency::query()->orderBy('id')->first()?->update(['time_zone' => 'UTC']);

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

        $taskIds = app(YandexSearchApiSerpSyncService::class)->syncFromSettings($project->id, [
            ['code' => 213, 'phrases' => ['фраза один']],
        ]);
        $taskId = (int) $taskIds[0];
        $day = '2026-12-01';

        YandexSearchApiDeferredOrder::query()->create([
            'project_id' => $project->id,
            'serp_task_id' => $taskId,
            'check_date' => $day,
            'operation_id' => 'op-keep-me',
            'status' => YandexSearchApiDeferredOrderStatus::Ordered,
            'ordered_at' => Carbon::parse('2026-12-01 01:00:00', 'UTC'),
        ]);

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->never();
        $searchApi->shouldReceive('fetchAsyncSearchResults')
            ->once()
            ->andThrow(new YandexSearchApiRateLimitedException('rate limited'));
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        $result = app(YandexSearchApiDailyPositionsCollector::class)->collectRange(
            $project->id,
            Carbon::parse($day, 'UTC'),
            Carbon::parse($day, 'UTC'),
            requireCompleteSnapshot: true,
        );

        $this->assertFalse($result->ok);
        $this->assertTrue($result->requeue);
        $order = YandexSearchApiDeferredOrder::query()
            ->where('serp_task_id', $taskId)
            ->whereDate('check_date', $day)
            ->first();
        $this->assertNotNull($order);
        $this->assertSame(YandexSearchApiDeferredOrderStatus::Ordered, $order->status);
        $this->assertSame('op-keep-me', $order->operation_id);
    }

    public function test_night_collect_two_passes_order_then_poll_after_min_wait(): void
    {
        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'folder',
            'services.yandex_search_api.deferred_min_wait_seconds' => 60,
            'services.yandex_search_api.deferred_order_window_force_open' => true,
        ]);

        Agency::query()->orderBy('id')->first()?->update(['time_zone' => 'UTC']);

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

        $day = Carbon::parse('2026-12-01', 'UTC');

        $searchApi = Mockery::mock(YandexSearchApiService::class);
        $searchApi->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApi->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApi->shouldReceive('searchWebAsync')->once()->andReturn('op-two-pass');
        $searchApi->shouldReceive('fetchAsyncSearchResults')->never();
        $this->app->instance(YandexSearchApiService::class, $searchApi);

        Carbon::setTestNow(Carbon::parse('2026-12-01 01:00:00', 'UTC'));
        $first = app(YandexSearchApiDailyPositionsCollector::class)->collect(
            new IntegrationSyncCollectContext(
                projectId: $project->id,
                targetDate: $day->copy(),
            )
        );

        $this->assertFalse($first->ok);
        $this->assertTrue($first->deferRetry);
        $this->assertSame(0, SerpPosition::query()->count());
        $this->assertDatabaseHas('yandex_search_api_deferred_orders', [
            'project_id' => $project->id,
            'operation_id' => 'op-two-pass',
            'status' => YandexSearchApiDeferredOrderStatus::Ordered->value,
        ]);

        $searchApiPoll = Mockery::mock(YandexSearchApiService::class);
        $searchApiPoll->shouldReceive('hasPlatformCredentials')->andReturn(true);
        $searchApiPoll->shouldReceive('isDeferredOrderWindowOpen')->andReturn(true);
        $searchApiPoll->shouldReceive('searchWebAsync')->never();
        $searchApiPoll->shouldReceive('fetchAsyncSearchResults')
            ->once()
            ->with('op-two-pass', Mockery::any())
            ->andReturn([
                ['position' => 3, 'url' => 'https://example.com', 'title' => 'One'],
            ]);
        $searchApiPoll->shouldReceive('resolvePositionForDomain')->once()->andReturn(3);
        $this->app->instance(YandexSearchApiService::class, $searchApiPoll);

        Carbon::setTestNow(Carbon::parse('2026-12-01 01:02:00', 'UTC'));
        $second = app(YandexSearchApiDailyPositionsCollector::class)->collect(
            new IntegrationSyncCollectContext(
                projectId: $project->id,
                targetDate: $day->copy(),
            )
        );

        $this->assertTrue($second->ok);
        $this->assertSame(1, SerpPosition::query()->whereDate('check_date', $day->toDateString())->count());
    }
}
