<?php

namespace Tests\Unit\Repositories;

use App\Enums\IntegrationSyncItemStatus;
use App\Enums\IntegrationSyncRunStatus;
use App\Models\IntegrationSyncItem;
use App\Models\IntegrationSyncRun;
use App\Models\Project;
use App\Repositories\IntegrationSyncRunRepository;
use App\Services\IntegrationSync\Collectors\YandexSearchApiDailyPositionsCollector;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class IntegrationSyncRunRepositoryTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('integration_sync_runs') || ! Schema::hasTable('integration_sync_items')) {
            $this->markTestSkipped('Нужна схема integration_sync_*');
        }
    }

    public function test_has_running_ignores_search_api_only_queue(): void
    {
        $project = Project::factory()->create(['is_active' => true]);

        $run = IntegrationSyncRun::query()->create([
            'local_date' => '2026-12-02',
            'timezone' => 'UTC',
            'target_date' => '2026-12-01',
            'status' => IntegrationSyncRunStatus::Running,
            'started_at' => now(),
        ]);

        IntegrationSyncItem::query()->create([
            'run_id' => $run->id,
            'project_id' => $project->id,
            'collector' => YandexSearchApiDailyPositionsCollector::KEY,
            'status' => IntegrationSyncItemStatus::Pending,
            'attempts' => 0,
            'position' => 0,
        ]);

        $repo = app(IntegrationSyncRunRepository::class);

        $this->assertFalse($repo->hasRunning());
        $this->assertNull($repo->latestRunning());
    }

    public function test_has_running_true_when_other_collector_open(): void
    {
        $project = Project::factory()->create(['is_active' => true]);

        $run = IntegrationSyncRun::query()->create([
            'local_date' => '2026-12-02',
            'timezone' => 'UTC',
            'target_date' => '2026-12-01',
            'status' => IntegrationSyncRunStatus::Running,
            'started_at' => now(),
        ]);

        IntegrationSyncItem::query()->create([
            'run_id' => $run->id,
            'project_id' => $project->id,
            'collector' => YandexSearchApiDailyPositionsCollector::KEY,
            'status' => IntegrationSyncItemStatus::Pending,
            'attempts' => 0,
            'position' => 0,
        ]);
        IntegrationSyncItem::query()->create([
            'run_id' => $run->id,
            'project_id' => $project->id,
            'collector' => 'yandex_direct_daily_spend',
            'status' => IntegrationSyncItemStatus::Processing,
            'attempts' => 1,
            'position' => 1,
        ]);

        $repo = app(IntegrationSyncRunRepository::class);

        $this->assertTrue($repo->hasRunning());
        $this->assertNotNull($repo->latestRunning());
    }
}
