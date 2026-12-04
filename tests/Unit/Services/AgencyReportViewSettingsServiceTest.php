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

        if (! Schema::hasTable('agencies')) {
            $this->markTestSkipped('Нет таблицы agencies');
        }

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
        $agencyId = Agency::factory()->create()->id;
        $otherAgencyId = Agency::factory()->create()->id;
        $repository = new AgencyReportViewSettingsRepository;
        $service = new AgencyReportViewSettingsService($repository);

        session(['current_agency_id' => $agencyId]);
        $service->save(grouping: 'clients', roundKopecks: false, agencyId: $agencyId);
        $service->syncSessionFromAgency($agencyId);
        $this->assertSame('clients', SharedProductFilters::resolveGrouping('none', $agencyId));
        $this->assertFalse(SharedProductFilters::roundKopecks($agencyId));

        session(['current_agency_id' => $otherAgencyId]);
        $service->syncSessionFromAgency($otherAgencyId);
        $this->assertSame('none', SharedProductFilters::resolveGrouping('none', $otherAgencyId));
        $this->assertTrue(SharedProductFilters::roundKopecks($otherAgencyId));

        session(['current_agency_id' => $agencyId]);
        $service->syncSessionFromAgency($agencyId);
        $this->assertSame('clients', SharedProductFilters::resolveGrouping('none', $agencyId));
        $this->assertFalse(SharedProductFilters::roundKopecks($agencyId));
    }

    public function test_atomic_partial_updates_preserve_both_fields(): void
    {
        $agencyId = Agency::factory()->create()->id;
        $repository = new AgencyReportViewSettingsRepository;
        $service = new AgencyReportViewSettingsService($repository);

        // Первое сохранение меняет только округление, второе — только группировку.
        $service->save(roundKopecks: false, agencyId: $agencyId);
        $service->save(grouping: 'project_type', agencyId: $agencyId);

        $this->assertSame(
            ['round_kopecks' => false, 'grouping' => 'project_type'],
            $repository->get($agencyId),
        );
    }
}
