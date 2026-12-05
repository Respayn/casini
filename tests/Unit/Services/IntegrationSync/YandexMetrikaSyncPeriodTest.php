<?php

namespace Tests\Unit\Services\IntegrationSync;

use App\Services\IntegrationSync\YandexMetrikaSyncPeriod;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;
use Src\Domain\ValueObjects\DateTimeRange;

class YandexMetrikaSyncPeriodTest extends TestCase
{
    private YandexMetrikaSyncPeriod $syncPeriod;

    protected function setUp(): void
    {
        parent::setUp();

        $this->syncPeriod = new YandexMetrikaSyncPeriod;
    }

    public function test_nightly_requests_whole_month_up_to_yesterday(): void
    {
        $period = $this->syncPeriod->nightly(Carbon::parse('2026-08-17'), '2026-08-01');

        $this->assertSame(['2026-08-01', '2026-08-17'], $this->dates($period));
    }

    public function test_nightly_does_not_reload_previous_months(): void
    {
        $period = $this->syncPeriod->nightly(Carbon::parse('2026-08-17'), '2026-06-10');

        $this->assertSame(['2026-08-01', '2026-08-17'], $this->dates($period));
    }

    public function test_nightly_skips_when_sync_enabled_after_yesterday(): void
    {
        $this->assertNull($this->syncPeriod->nightly(Carbon::parse('2026-08-17'), '2026-08-18'));
    }

    public function test_first_enabled_day_is_kept_when_counter_and_application_offsets_differ(): void
    {
        $from = Carbon::parse('2026-12-04', 'UTC');
        $to = Carbon::parse('2026-12-04', 'Europe/Moscow');

        $this->assertSame(['2026-12-01', '2026-12-04'], $this->dates($this->syncPeriod->range($from, $to, '2026-12-04')));
    }

    public function test_backfill_range_keeps_several_months(): void
    {
        $period = $this->syncPeriod->range(
            Carbon::parse('2026-06-15'),
            Carbon::parse('2026-08-17'),
            '2026-05-01',
        );

        $this->assertSame(['2026-06-01', '2026-08-17'], $this->dates($period));
    }

    public function test_backfill_range_starts_from_sync_enabled_month(): void
    {
        $period = $this->syncPeriod->range(
            Carbon::parse('2026-06-01'),
            Carbon::parse('2026-08-17'),
            '2026-07-20',
        );

        $this->assertSame(['2026-07-01', '2026-08-17'], $this->dates($period));
    }

    public function test_requested_range_ignores_sync_enabled_at(): void
    {
        $period = $this->syncPeriod->requestedRange(
            Carbon::parse('2026-10-01'),
            Carbon::parse('2026-10-31'),
        );

        $this->assertSame(['2026-10-01', '2026-10-31'], $this->dates($period));
    }

    public function test_requested_range_starts_from_first_day_of_from_month(): void
    {
        $period = $this->syncPeriod->requestedRange(
            Carbon::parse('2026-10-15'),
            Carbon::parse('2026-11-05'),
        );

        $this->assertSame(['2026-10-01', '2026-11-05'], $this->dates($period));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function dates(?DateTimeRange $period): array
    {
        $this->assertNotNull($period);

        return [$period->getStart()->format('Y-m-d'), $period->getEnd()->format('Y-m-d')];
    }
}
