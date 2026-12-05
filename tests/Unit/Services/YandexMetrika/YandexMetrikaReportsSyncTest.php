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
                $this->callback(fn (Carbon $from): bool => $from->toDateString() === '2026-09-29'),
                $this->callback(fn (Carbon $to): bool => $to->toDateString() === $lastDay && $to->timezoneName === $expectedTimezone),
                [101],
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $expectedTimezone,
                $expectedTimezone,
            )
            ->willReturn([]);

        $sync = new YandexMetrikaReportsSync(
            $metrikaService,
            $this->createStub(YandexMetrikaRepositoryInterface::class),
            $this->createStub(IntegrationRepository::class),
            new YandexMetrikaSyncPeriod,
        );

        $sync->syncReport(
            7,
            ['goals' => [101], 'counter_time_zone' => $counterTimezone],
            YandexMetrikaReportsSync::GOALS_CONVERSIONS,
            Carbon::parse('2026-09-29', 'Asia/Yekaterinburg'),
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
}
