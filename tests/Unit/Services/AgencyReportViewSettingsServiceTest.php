<?php

namespace Tests\Unit\Services;

use App\Models\Agency;
use App\Repositories\AgencyReportViewSettingsRepository;
use App\Services\AgencyReportViewSettingsService;
use App\Support\SharedProductFilters;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AgencyReportViewSettingsServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('agency_report_view_settings')) {
            Schema::create('agency_report_view_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('agency_id')->unique();
                $table->json('settings');
                $table->timestamps();
            });
        }

        session()->forget([
            SharedProductFilters::GROUPING_KEY,
            SharedProductFilters::ROUND_KOPECKS_KEY,
        ]);
    }

    public function test_save_and_get_merge_partial_fields(): void
    {
        if (! Schema::hasTable('agencies')) {
            $this->markTestSkipped('Нет таблицы agencies');
        }

        $agencyId = Agency::factory()->create()->id;
        $repository = new AgencyReportViewSettingsRepository;
        $service = new AgencyReportViewSettingsService($repository);

        $service->save(grouping: 'clients', roundKopecks: false, agencyId: $agencyId);

        $this->assertSame(
            ['grouping' => 'clients', 'round_kopecks' => false],
            $repository->get($agencyId),
        );

        $service->save(grouping: 'project_type', agencyId: $agencyId);

        $this->assertSame(
            ['grouping' => 'project_type', 'round_kopecks' => false],
            $repository->get($agencyId),
        );
    }

    public function test_sync_session_from_agency_overwrites_session(): void
    {
        if (! Schema::hasTable('agencies')) {
            $this->markTestSkipped('Нет таблицы agencies');
        }

        $agencyId = Agency::factory()->create()->id;
        $repository = new AgencyReportViewSettingsRepository;
        $service = new AgencyReportViewSettingsService($repository);

        SharedProductFilters::rememberGrouping('none');
        SharedProductFilters::rememberRoundKopecks(true);

        $service->save(grouping: 'clients', roundKopecks: false, agencyId: $agencyId);
        $service->syncSessionFromAgency($agencyId);

        $this->assertSame('clients', SharedProductFilters::resolveGrouping('none', $agencyId));
        $this->assertFalse(SharedProductFilters::roundKopecks($agencyId));
    }

    public function test_sync_isolates_session_across_agencies_when_no_row(): void
    {
        $repository = new AgencyReportViewSettingsRepository;
        $service = new AgencyReportViewSettingsService($repository);

        session(['current_agency_id' => 10]);
        $service->save(grouping: 'clients', roundKopecks: false, agencyId: 10);
        $service->syncSessionFromAgency(10);
        $this->assertSame('clients', SharedProductFilters::resolveGrouping('none', 10));
        $this->assertFalse(SharedProductFilters::roundKopecks(10));

        // Агентство 999 без записи в БД не наследует настройки агентства 10.
        session(['current_agency_id' => 999]);
        $service->syncSessionFromAgency(999);
        $this->assertSame('none', SharedProductFilters::resolveGrouping('none', 999));
        $this->assertTrue(SharedProductFilters::roundKopecks(999));

        // Возврат на агентство 10 сохраняет контекст агентства 10.
        session(['current_agency_id' => 10]);
        $service->syncSessionFromAgency(10);
        $this->assertSame('clients', SharedProductFilters::resolveGrouping('none', 10));
        $this->assertFalse(SharedProductFilters::roundKopecks(10));
    }

    public function test_atomic_partial_updates_preserve_both_fields(): void
    {
        $repository = new AgencyReportViewSettingsRepository;
        $service = new AgencyReportViewSettingsService($repository);

        // Первое сохранение меняет только округление, второе — только группировку.
        $service->save(roundKopecks: false, agencyId: 42);
        $service->save(grouping: 'project_type', agencyId: 42);

        $this->assertSame(
            ['round_kopecks' => false, 'grouping' => 'project_type'],
            $repository->get(42),
        );
    }
}
