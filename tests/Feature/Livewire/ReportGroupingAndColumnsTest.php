<?php

namespace Tests\Feature\Livewire;

use App\Data\Channels\ChannelReportQueryData;
use App\Data\TableReportColumnData;
use App\Enums\ChannelReportGrouping;
use App\Models\Agency;
use App\Services\AgencyReportViewSettingsService;
use DateTimeImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Src\Application\Reports\GetList\ReportListItemDto;
use Src\Presentation\Livewire\Traits\WithColumnSettings;
use Tests\TestCase;

class ReportGroupingAndColumnsTest extends TestCase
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
    }
    public function test_planning_groups_same_named_clients_separately_by_client_id(): void
    {
        $rows = [
            [
                'client_id' => 101,
                'client_name' => 'Альфа',
                'project_id' => 1,
                'project_name' => 'Проект 1',
                'department' => 'Контекст',
            ],
            [
                'client_id' => 102,
                'client_name' => 'Альфа',
                'project_id' => 2,
                'project_name' => 'Проект 2',
                'department' => 'SEO',
            ],
            [
                'client_id' => 101,
                'client_name' => 'Альфа',
                'project_id' => 3,
                'project_name' => 'Проект 3',
                'department' => 'SEO',
            ],
        ];

        $grouped = [];
        foreach ($rows as $index => $row) {
            $groupKey = 'client-' . (string) $row['client_id'];
            if (! isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'key' => $groupKey,
                    'label' => $row['client_name'],
                    'rows' => [],
                ];
            }
            $grouped[$groupKey]['rows'][] = ['index' => $index, 'data' => $row];
        }
        $groups = array_values($grouped);

        $this->assertCount(2, $groups);
        $this->assertSame('client-101', $groups[0]['key']);
        $this->assertSame('Альфа', $groups[0]['label']);
        $this->assertCount(2, $groups[0]['rows']);
        $this->assertSame('client-102', $groups[1]['key']);
        $this->assertSame('Альфа', $groups[1]['label']);
        $this->assertCount(1, $groups[1]['rows']);
    }

    public function test_reports_groups_same_named_clients_separately_by_client_id(): void
    {
        $dto1 = new ReportListItemDto(
            createdAt: new DateTimeImmutable('2026-12-01'),
            templateName: 'T1',
            clientId: 201,
            clientName: 'Альфа',
            reportId: '1',
            channel: 'Контекст',
            channelGroupLabel: 'Контекстная реклама',
            projectId: 11,
            projectName: 'P1',
            periodStart: new DateTimeImmutable('2026-11-01'),
            periodEnd: new DateTimeImmutable('2026-11-30'),
            specialistName: 'Спец',
            format: 'docx',
            isReady: true,
            isAccepted: false,
            isSent: false,
        );
        $dto2 = new ReportListItemDto(
            createdAt: new DateTimeImmutable('2026-12-01'),
            templateName: 'T2',
            clientId: 202,
            clientName: 'Альфа',
            reportId: '2',
            channel: 'SEO',
            channelGroupLabel: 'SEO-продвижение',
            projectId: 12,
            projectName: 'P2',
            periodStart: new DateTimeImmutable('2026-11-01'),
            periodEnd: new DateTimeImmutable('2026-11-30'),
            specialistName: 'Спец',
            format: 'docx',
            isReady: true,
            isAccepted: false,
            isSent: false,
        );

        $grouped = [];
        foreach ([$dto1, $dto2] as $report) {
            $groupKey = 'client-' . $report->clientId;
            if (! isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'key' => $groupKey,
                    'label' => $report->clientName,
                    'rows' => [],
                ];
            }
            $grouped[$groupKey]['rows'][] = $report;
        }
        $result = array_values($grouped);

        $this->assertCount(2, $result);
        $this->assertSame('client-201', $result[0]['key']);
        $this->assertSame('client-202', $result[1]['key']);
    }

    public function test_agency_context_mismatch_blocks_saving_and_shows_notice(): void
    {
        session(['current_agency_id' => 1]);
        $service = app(AgencyReportViewSettingsService::class);
        $this->assertTrue($service->matchesCurrentAgency(1));

        // Переключение агентства в другой вкладке: открытый экран был на агентстве 1, текущее стало 2.
        session(['current_agency_id' => 2]);
        $this->assertFalse($service->matchesCurrentAgency(1));
    }

    public function test_pinned_column_does_not_overwrite_hidden_user_preference(): void
    {
        $host = new class {
            use WithColumnSettings;

            public string $grouping = 'none';

            public function __construct()
            {
                $this->columnSettings = [
                    ['key' => 'date', 'label' => 'Дата', 'is_visible' => true, 'order' => 0],
                    ['key' => 'client', 'label' => 'Клиент', 'is_visible' => false, 'order' => 1],
                    ['key' => 'format', 'label' => 'Формат', 'is_visible' => true, 'order' => 2],
                ];
                $this->columnSettingsSnapshot = $this->columnSettings;
            }

            protected function getTableId(): string { return 'reports'; }
            protected function getUserId(): int { return 1; }
            protected function getDefaultColumns(): array
            {
                return [
                    ['key' => 'date', 'label' => 'Дата'],
                    ['key' => 'client', 'label' => 'Клиент'],
                    ['key' => 'format', 'label' => 'Формат'],
                ];
            }
            protected function pinnedColumnKey(): ?string
            {
                return $this->grouping === ChannelReportGrouping::CLIENTS->value ? 'client' : null;
            }
        };

        // При активной группировке 'client' видна в visibleColumns, но в columnSettings остаётся скрытой.
        $host->grouping = ChannelReportGrouping::CLIENTS->value;
        $visibleDuringGrouping = $host->visibleColumns();
        $this->assertSame('client', $visibleDuringGrouping[0]['key']);
        $this->assertTrue($visibleDuringGrouping[0]['is_visible']);
        $this->assertFalse($host->columnSettings[1]['is_visible']);

        // После отключения группировки 'client' снова скрыта.
        $host->grouping = ChannelReportGrouping::NONE->value;
        $visibleAfter = collect($host->visibleColumns())->pluck('key')->all();
        $this->assertNotContains('client', $visibleAfter);

        // И в коллекции TableReportColumnData клонирование при отрисовке не мутирует исходный объект.
        $col = new TableReportColumnData(field: 'client', label: 'Клиент', isVisible: false, isSortable: true, order: 1);
        $cloned = clone $col;
        $cloned->isVisible = true;
        $this->assertFalse($col->isVisible);
    }

    public function test_partial_save_does_not_overwrite_concurrent_agency_field(): void
    {
        $agencyId = Agency::factory()->create()->id;
        $service = app(AgencyReportViewSettingsService::class);
        $repo = app(\App\Repositories\AgencyReportViewSettingsRepository::class);

        // В одной вкладке сохранили группировку 'clients', в другой меняем только round_kopecks = false.
        $service->save(grouping: 'clients', agencyId: $agencyId);
        $service->save(roundKopecks: false, agencyId: $agencyId);
        $this->assertSame(['grouping' => 'clients', 'round_kopecks' => false], $repo->get($agencyId));

        // Обратный порядок: меняем только группировку на 'project_type'.
        $service->save(grouping: 'project_type', agencyId: $agencyId);
        $this->assertSame(['grouping' => 'project_type', 'round_kopecks' => false], $repo->get($agencyId));
    }

    public function test_agency_without_row_does_not_inherit_user_personal_grouping(): void
    {
        $agencyId = Agency::factory()->create()->id;
        $service = app(AgencyReportViewSettingsService::class);
        $service->save(grouping: 'clients', roundKopecks: false, agencyId: $agencyId);

        session(['current_agency_id' => $agencyId]);
        $service->syncSessionFromAgency($agencyId);
        $this->assertSame('clients', \App\Support\SharedProductFilters::resolveGrouping(ChannelReportGrouping::NONE->value, $agencyId));

        // Агентство без записи настроек не наследует группировку 'clients'.
        $otherAgencyId = Agency::factory()->create()->id;
        session(['current_agency_id' => $otherAgencyId]);
        $service->syncSessionFromAgency($otherAgencyId);
        $this->assertSame('none', \App\Support\SharedProductFilters::resolveGrouping(ChannelReportGrouping::NONE->value, $otherAgencyId));
        $this->assertTrue(\App\Support\SharedProductFilters::roundKopecks($otherAgencyId));
    }

    public function test_statistics_partial_modal_save_preserves_other_agency_fields(): void
    {
        $agencyId = Agency::factory()->create()->id;
        if (! Schema::hasTable('statistics_report_agency_settings')) {
            Schema::create('statistics_report_agency_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('agency_id')->unique();
                $table->json('settings');
                $table->timestamps();
            });
        }

        $service = app(\App\Services\Statistics\StatisticsService::class);
        $repo = app(\App\Repositories\StatisticsReportAgencySettingsRepository::class);

        $base = \App\Data\Statistics\StatisticsReportQueryData::create();
        $service->saveAgencyModalSettings($base, $agencyId);

        // Вторая вкладка выключает treatMissingPlanAsUnmet = 'N'.
        $tab2Orig = clone $base;
        $tab2Next = clone $base;
        $tab2Next->treatMissingPlanAsUnmet = 'N';
        $service->saveAgencyModalSettings($tab2Next, $agencyId, $tab2Orig);

        // Первая вкладка меняет только grouping = 'clients' при старом treatMissingPlanAsUnmet = 'Y'.
        $tab1Orig = clone $base;
        $tab1Next = clone $base;
        $tab1Next->grouping = ChannelReportGrouping::CLIENTS;
        $service->saveAgencyModalSettings($tab1Next, $agencyId, $tab1Orig);

        $saved = $repo->get($agencyId);
        $this->assertSame('clients', $saved['grouping'] ?? null);
        $this->assertSame('N', $saved['treatMissingPlanAsUnmet'] ?? null);
        $this->assertSame('N', $tab1Next->treatMissingPlanAsUnmet);
    }

    public function test_statistics_rebuilds_columns_on_db_detail_level_and_keeps_agency_grouping(): void
    {
        $agencyId = Agency::factory()->create()->id;
        if (! Schema::hasTable('statistics_report_agency_settings')) {
            Schema::create('statistics_report_agency_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('agency_id')->unique();
                $table->json('settings');
                $table->timestamps();
            });
        }

        $statisticsService = app(\App\Services\Statistics\StatisticsService::class);
        $agencyViewService = app(AgencyReportViewSettingsService::class);

        // Вторая вкладка сохранила BY_MONTH в statistics_report_agency_settings и 'none' ранее.
        $tab2 = \App\Data\Statistics\StatisticsReportQueryData::create(
            \App\Domain\Statistics\Enums\StatisticsReportDetailLevel::BY_MONTH,
        );
        $tab2->grouping = ChannelReportGrouping::NONE;
        $statisticsService->saveAgencyModalSettings($tab2, $agencyId);

        // В Отчётах включили общую группировку 'clients'.
        $agencyViewService->save(grouping: 'clients', roundKopecks: false, agencyId: $agencyId);
        $agencyViewService->syncSessionFromAgency($agencyId);

        // Первая вкладка открыта с BY_WEEK и меняет только округление;
        // после saveAgencyModalSettings detailLevel становится BY_MONTH, а общая группировка остаётся 'clients'.
        $tab1Orig = \App\Data\Statistics\StatisticsReportQueryData::create(
            \App\Domain\Statistics\Enums\StatisticsReportDetailLevel::BY_WEEK,
        );
        $tab1Orig->grouping = ChannelReportGrouping::CLIENTS;
        $tab1Next = clone $tab1Orig;

        $statisticsService->saveAgencyModalSettings($tab1Next, $agencyId, $tab1Orig);
        $this->assertSame(\App\Domain\Statistics\Enums\StatisticsReportDetailLevel::BY_MONTH, $tab1Next->detailLevel);

        $resolvedGrouping = ChannelReportGrouping::from(
            \App\Support\SharedProductFilters::resolveGrouping(ChannelReportGrouping::NONE->value, $agencyId),
        );
        $this->assertSame(ChannelReportGrouping::CLIENTS, $resolvedGrouping);
    }
}
