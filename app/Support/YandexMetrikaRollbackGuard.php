<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class YandexMetrikaRollbackGuard
{
    public static function ensureCanRollback(): void
    {
        foreach (['yandex_metrika_search_engines_stats', 'yandex_metrika_goal_direct_summary'] as $table) {
            if (self::existsWithValue($table, 'grain', 'day')) {
                throw new RuntimeException("Откат Метрики невозможен: в {$table} есть дневные данные.");
            }
        }

        $periodTotals = 'yandex_metrika_visits_period_totals';
        if (Schema::hasTable($periodTotals) && DB::table($periodTotals)->exists()) {
            throw new RuntimeException('Откат Метрики невозможен: есть сохранённые периодные итоги.');
        }

        if (self::existsWithValue('yandex_metrika_search_engines_stats', 'visits_collected', false)) {
            throw new RuntimeException('Откат Метрики невозможен: есть исторические значения без подтверждённой метрики визитов.');
        }

        if (self::existsWithValue('yandex_metrika_search_engine_goals', 'month_confirmed', true)) {
            throw new RuntimeException('Откат Метрики невозможен: есть подтверждённые месячные цели Word.');
        }
    }

    private static function existsWithValue(string $table, string $column, string|bool $value): bool
    {
        return Schema::hasColumn($table, $column) && DB::table($table)->where($column, $value)->exists();
    }
}
