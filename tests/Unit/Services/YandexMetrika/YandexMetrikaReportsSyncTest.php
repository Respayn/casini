<?php

namespace Tests\Unit\Services\YandexMetrika;

use App\Data\IntegrationSync\IntegrationSyncCollectContext;
use App\Repositories\IntegrationRepository;
use App\Services\IntegrationSync\Collectors\YandexMetrikaReportsCollector;
use App\Services\IntegrationSync\IntegrationProjectCredentials;
use App\Services\IntegrationSync\YandexMetrikaSyncPeriod;
use App\Services\YandexMetrika\YandexMetrikaReportsSync;
use App\Services\YandexMetrikaService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Src\Domain\YandexMetrika\YandexMetrikaRepositoryInterface;
use Tests\TestCase;

class YandexMetrikaReportsSyncTest extends TestCase
{
    public static function timezoneCases(): array
    {
        return [
            'пояс счётчика' => ['Europe/Moscow', 'Europe/Moscow', '2026-09-30'],
            'несохранённый пояс' => [null, 'Asia/Yekaterinburg', '2026-10-01'],
            'некорректный пояс' => ['invalid', 'Asia/Yekaterinburg', '2026-10-01'],
        ];
    }

    #[DataProvider('timezoneCases')]
    public function test_sync_report_uses_only_closed_days_in_counter_calendar(
        ?string $counterTimezone,
        string $expectedTimezone,
        string $lastDay,
    ): void {
        config(['app.timezone' => 'Asia/Yekaterinburg']);
        $this->travelTo(Carbon::parse('2026-10-01 20:30:00', 'UTC'));

        $metrikaService = $this->createMock(YandexMetrikaService::class);
        $metrikaService->expects($this->once())->method('setupClientFromSettings');
        $metrikaService->expects($this->once())
            ->method('fetchConversionsGoalsStats')
            ->with(
                $this->callback(fn (Carbon $from): bool => $from->toDateString() === '2026-09-01'),
                $this->callback(fn (Carbon $to): bool => $to->toDateString() === $lastDay && $to->timezoneName === $expectedTimezone),
                [101],
                $this->anything(),
                $this->anything(),
                $this->anything(),
                null,
                null,
            )
            ->willReturn([]);

        $settings = ['goals' => [101], 'counter_time_zone' => $counterTimezone];
        $integrations = $this->createPartialMock(IntegrationRepository::class, ['findEnabledProjectIntegration']);
        $integrations->method('findEnabledProjectIntegration')->willReturn(new \App\Models\IntegrationProject(['settings' => $settings]));

        $sync = new YandexMetrikaReportsSync(
            $metrikaService,
            $this->createStub(YandexMetrikaRepositoryInterface::class),
            $integrations,
            new YandexMetrikaSyncPeriod,
        );

        $sync->syncReport(
            7,
            $settings,
            YandexMetrikaReportsSync::GOALS_CONVERSIONS,
            Carbon::parse('2026-09-01', 'Asia/Yekaterinburg'),
            Carbon::parse('2026-10-04', 'Asia/Yekaterinburg'),
        );
    }

    public function test_nightly_defers_the_last_day_of_the_month_until_counter_midnight(): void
    {
        $this->travelTo(Carbon::parse('2026-09-30 19:30:00', 'UTC'));
        $date = Carbon::parse('2026-09-30', 'Asia/Yekaterinburg');
        $context = new IntegrationSyncCollectContext(7, $date);
        $settings = ['sync_enabled_at' => '2026-09-01', 'counter_time_zone' => 'Europe/Moscow'];
        $report = YandexMetrikaReportsSync::VISITS_SEARCH_ENGINES;
        $credentials = $this->createStub(IntegrationProjectCredentials::class);
        $credentials->method('settingsFor')->willReturn($settings);
        $sync = $this->createMock(YandexMetrikaReportsSync::class);
        $sync->method('readyReports')->willReturn([$report]);
        $sync->expects($this->exactly(2))->method('confirmCounterTimezone')->with(7, $settings)->willReturn($settings);
        $sync->expects($this->once())->method('syncReport')->with(
            7, $settings, $report,
            $this->callback(fn (Carbon $from): bool => $from->toDateString() === '2026-09-01'),
            $this->callback(fn (Carbon $to): bool => $to->toDateString() === '2026-09-30'),
        );
        $collector = new YandexMetrikaReportsCollector($credentials, $sync, new YandexMetrikaSyncPeriod);

        $result = $collector->collect($context);
        $this->assertTrue($result->deferRetry);
        $this->assertSame(5400, $result->deferSeconds);

        $this->travelTo(Carbon::parse('2026-09-30 21:00:00', 'UTC'));
        $this->assertTrue($collector->collect($context)->ok);
    }
    public function test_unconfirmed_counter_timezone_stops_nightly_and_manual_collectors(): void
    {
        $credentials = $this->createStub(IntegrationProjectCredentials::class);
        $credentials->method('settingsFor')->willReturn(['sync_enabled_at' => '2026-09-01']);
        $sync = $this->createMock(YandexMetrikaReportsSync::class);
        $sync->method('readyReports')->willReturn([YandexMetrikaReportsSync::VISITS_SEARCH_ENGINES]);
        $sync->expects($this->exactly(2))->method('confirmCounterTimezone')
            ->willThrowException(new \RuntimeException('Не удалось подтвердить часовой пояс'));
        $sync->expects($this->never())->method('syncReport');

        $collector = new YandexMetrikaReportsCollector($credentials, $sync, new YandexMetrikaSyncPeriod);
        $date = Carbon::parse('2026-09-30', 'UTC');
        $this->assertTrue($collector->collect(new IntegrationSyncCollectContext(7, $date))->requeue);
        $this->assertSame('Не удалось подтвердить часовой пояс', $collector->collectRange(7, $date, $date)->error);
    }

}
