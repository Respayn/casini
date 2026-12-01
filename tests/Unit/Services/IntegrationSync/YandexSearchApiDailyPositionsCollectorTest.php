<?php

namespace Tests\Unit\Services\IntegrationSync;

use App\Models\Agency;
use App\Models\Integration;
use App\Models\IntegrationProject;
use App\Models\Project;
use App\Models\SerpPosition;
use App\Models\YandexSearchApiDailyTopPercent;
use App\Services\IntegrationSync\Collectors\YandexSearchApiDailyPositionsCollector;
use App\Services\YandexSearchApi\YandexSearchApiSerpSyncService;
use Database\Seeders\IntegrationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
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
        ) {
            $this->markTestSkipped('Нужна схема БД с agencies, integrations и serp_tasks');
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
            'services.yandex_search_api.base_url' => 'https://searchapi.test/v2/web/search',
            'services.yandex_search_api.min_interval_ms' => 100,
            'services.yandex_search_api.lock_wait_seconds' => 0,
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

        Http::fake([
            'searchapi.test/*' => Http::response([
                'groups' => [
                    ['documents' => [['url' => 'https://example.com', 'title' => 'Example']]],
                ],
            ], 200),
        ]);

        $lock = Cache::lock('yandex_search_api.rate_limit.lock', 10);
        $this->assertTrue($lock->get());

        try {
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
            Http::assertNothingSent();
            $this->assertSame(0, SerpPosition::query()->count());
        } finally {
            $lock->release();
            Carbon::setTestNow();
        }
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
}
