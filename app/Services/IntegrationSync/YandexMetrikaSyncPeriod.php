<?php

namespace App\Services\IntegrationSync;

use Illuminate\Support\Carbon;
use Src\Domain\ValueObjects\DateTimeRange;

/**
 * Период запроса к API Метрики. В БД Метрики лежат суммы за месяц,
 * поэтому запрос всегда начинается с 1-го числа месяца.
 */
class YandexMetrikaSyncPeriod
{
    /**
     * Ночной съём: месяц вчерашней даты, с 1-го числа по вчера.
     */
    public function nightly(Carbon $targetDate, string $syncEnabledAt): ?DateTimeRange
    {
        return $this->range($targetDate->copy()->startOfMonth(), $targetDate, $syncEnabledAt);
    }

    /**
     * Backfill / ночной clamp: все месяцы периода, но не раньше месяца включения съёма.
     */
    public function range(Carbon $from, Carbon $to, string $syncEnabledAt): ?DateTimeRange
    {
        $enabledAt = $this->parseDate($syncEnabledAt, $to->timezoneName);

        if ($enabledAt === null) {
            return null;
        }

        $to = $to->copy()->startOfDay();

        if ($enabledAt->greaterThan($to)) {
            return null;
        }

        $from = Carbon::parse($from->toDateString(), $to->timezoneName)->startOfMonth();
        $enabledMonth = $enabledAt->copy()->startOfMonth();

        if ($from->lessThan($enabledMonth)) {
            $from = $enabledMonth;
        }

        return new DateTimeRange($from->toDateTimeImmutable(), $to->toDateTimeImmutable());
    }

    /**
     * Ручное обновление из Каналов / Статистики: ровно выбранный период, без отсечки по sync_enabled_at.
     * Пользователь сам запросил даты - Касини не отказывает.
     */
    public function requestedRange(Carbon $from, Carbon $to): ?DateTimeRange
    {
        $to = $to->copy()->startOfDay();
        $from = $from->copy()->startOfMonth()->startOfDay();

        if ($from->greaterThan($to)) {
            return null;
        }

        return new DateTimeRange($from->toDateTimeImmutable(), $to->toDateTimeImmutable());
    }

    private function parseDate(string $value, string $timezone): ?Carbon
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse(Carbon::parse($value, $timezone)->toDateString(), $timezone);
        } catch (\Throwable) {
            return null;
        }
    }
}
