<?php

namespace Tests\Unit\Services\Statistics;

use App\Data\Statistics\StatisticsReportQueryData;
use App\Domain\Statistics\Enums\StatisticsReportDetailLevel;
use App\Domain\Statistics\Services\StatisticsClosingColumnsAggregator;
use App\Domain\Statistics\Services\StatisticsMonthlyBonusSnapshotService;
use App\Enums\ChannelReportGrouping;
use App\Models\Agency;
use App\Repositories\ClientRepository;
use App\Repositories\IntegrationRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\ReportUserSettingsRepository;
use App\Repositories\StatisticsReportAgencySettingsRepository;
use App\Repositories\UserRepository;
use App\Services\ProjectFacts\ProjectKpiFactsService;
use App\Services\Statistics\StatisticsClosingColumnsCalculator;
use App\Services\Statistics\StatisticsService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Src\Planning\Application\ProjectPlanService;
use Tests\TestCase;

class StatisticsReportAgencySettingsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('statistics_report_agency_settings')) {
            Schema::create('statistics_report_agency_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('agency_id')->unique();
                $table->json('settings');
                $table->timestamps();
            });
        }
    }

    public function test_default_treat_missing_plan_as_unmet_is_yes(): void
    {
        $query = StatisticsReportQueryData::create();

        $this->assertSame('Y', $query->treatMissingPlanAsUnmet);
    }

    public function test_agency_modal_settings_payload_covers_all_fields(): void
    {
        $settings = StatisticsReportQueryData::create(StatisticsReportDetailLevel::BY_DAY);
        $settings->grouping = ChannelReportGrouping::CLIENTS;
        $settings->accumulateData = 'N';
        $settings->highlightUnmetKpi = 'Y';
        $settings->treatMissingPlanAsUnmet = 'N';

        $payload = $settings->agencyModalSettings();

        $this->assertSame([
            'grouping' => 'clients',
            'detailLevel' => 'by_day',
            'accumulateData' => 'N',
            'highlightUnmetKpi' => 'Y',
            'treatMissingPlanAsUnmet' => 'N',
        ], $payload);

        $other = StatisticsReportQueryData::create(StatisticsReportDetailLevel::BY_WEEK);
        $other->includeVat = false;
        $other->applyAgencyModalSettings($payload);

        $this->assertSame(ChannelReportGrouping::CLIENTS, $other->grouping);
        $this->assertSame(StatisticsReportDetailLevel::BY_DAY, $other->detailLevel);
        $this->assertSame('N', $other->accumulateData);
        $this->assertSame('Y', $other->highlightUnmetKpi);
        $this->assertSame('N', $other->treatMissingPlanAsUnmet);
        $this->assertFalse($other->includeVat);
    }

    public function test_agency_settings_repository_roundtrip(): void
    {
        $repo = new StatisticsReportAgencySettingsRepository;
        $agencyId = Agency::factory()->create()->id;

        $repo->save($agencyId, [
            'grouping' => 'project_type',
            'detailLevel' => 'by_month',
            'accumulateData' => 'Y',
            'highlightUnmetKpi' => 'N',
            'treatMissingPlanAsUnmet' => 'Y',
        ]);

        $loaded = $repo->get($agencyId);

        $this->assertSame('project_type', $loaded['grouping']);
        $this->assertSame('by_month', $loaded['detailLevel']);
        $this->assertSame('Y', $loaded['accumulateData']);
        $this->assertSame('N', $loaded['highlightUnmetKpi']);
        $this->assertSame('Y', $loaded['treatMissingPlanAsUnmet']);
    }

    public function test_save_user_settings_does_not_write_agency_modal(): void
    {
        $userSettings = Mockery::mock(ReportUserSettingsRepository::class);
        $agencySettings = Mockery::mock(StatisticsReportAgencySettingsRepository::class);

        $userSettings->shouldReceive('saveStatisticsSettings')
            ->once()
            ->with(42, Mockery::type('string'));
        $agencySettings->shouldNotReceive('save');

        $service = $this->makeStatisticsService($userSettings, $agencySettings);
        $service->saveUserSettings(42, StatisticsReportQueryData::create());
    }

    public function test_save_agency_modal_settings_writes_agency_payload(): void
    {
        $userSettings = Mockery::mock(ReportUserSettingsRepository::class);
        $agencySettings = Mockery::mock(StatisticsReportAgencySettingsRepository::class);

        $settings = StatisticsReportQueryData::create(StatisticsReportDetailLevel::BY_WEEK);
        $settings->grouping = ChannelReportGrouping::CLIENTS;
        $settings->accumulateData = 'N';

        $agencySettings->shouldReceive('updateAtomically')
            ->once()
            ->with(7, Mockery::on(function (callable $mutator) use ($settings): bool {
                $this->assertSame($settings->agencyModalSettings(), $mutator([]));

                return true;
            }));
        $agencySettings->shouldReceive('get')
            ->once()
            ->with(7)
            ->andReturn($settings->agencyModalSettings());
        $userSettings->shouldNotReceive('saveStatisticsSettings');

        $service = $this->makeStatisticsService($userSettings, $agencySettings);
        $service->saveAgencyModalSettings($settings, 7);
    }

    private function makeStatisticsService(
        ReportUserSettingsRepository $userSettings,
        StatisticsReportAgencySettingsRepository $agencySettings,
    ): StatisticsService {
        return new StatisticsService(
            Mockery::mock(ProjectRepository::class),
            Mockery::mock(ClientRepository::class),
            Mockery::mock(UserRepository::class),
            Mockery::mock(IntegrationRepository::class),
            Mockery::mock(ProjectPlanService::class),
            Mockery::mock(StatisticsClosingColumnsCalculator::class),
            Mockery::mock(StatisticsMonthlyBonusSnapshotService::class),
            Mockery::mock(StatisticsClosingColumnsAggregator::class),
            $userSettings,
            $agencySettings,
            Mockery::mock(ProjectKpiFactsService::class),
        );
    }
}
