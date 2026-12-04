<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('yandex_metrika_search_engines_stats', function (Blueprint $table) {
            $table->string('grain', 16)
                ->default('day')
                ->after('month')
                ->comment('day = день, month = итог месяца (старые данные)');
        });

        Schema::table('yandex_metrika_goal_direct_summary', function (Blueprint $table) {
            $table->string('grain', 16)
                ->default('day')
                ->after('month')
                ->comment('day = день, month = итог месяца (старые данные)');
        });

        Schema::table('yandex_metrika_search_engines_stats', function (Blueprint $table) {
            $table->dropUnique('project_engine_month_unique');
            $table->unique(
                ['project_id', 'search_engine', 'month', 'grain'],
                'project_engine_month_grain_unique'
            );
        });

        Schema::table('yandex_metrika_goal_direct_summary', function (Blueprint $table) {
            $table->dropUnique('project_goal_month_ds_unique');
            $table->unique(
                ['project_id', 'goal_name', 'month', 'grain'],
                'project_goal_month_grain_ds_unique'
            );
        });

        $this->backfillGrain('yandex_metrika_search_engines_stats', ['project_id', 'search_engine']);
        $this->backfillGrain('yandex_metrika_goal_direct_summary', ['project_id', 'goal_name']);

        Schema::create('yandex_metrika_visits_period_totals', function (Blueprint $table) {
            $table->comment('Уникальные посетители Метрики за период (неделя, месяц, диапазон)');

            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('report', 64)->comment('Код отчёта, например visits_search_engines');
            $table->date('period_from');
            $table->date('period_to');
            $table->unsignedInteger('value')->default(0);
            $table->timestamps();

            $table->unique(
                ['project_id', 'report', 'period_from', 'period_to'],
                'ym_visits_period_totals_unique'
            );
        });
    }

    public function down(): void
    {
        foreach ([
            'yandex_metrika_search_engines_stats' => 'search_engine',
            'yandex_metrika_goal_direct_summary' => 'goal_name',
        ] as $table => $dimension) {
            $hasConflictingRows = DB::table($table)
                ->select(['project_id', $dimension, 'month'])
                ->groupBy('project_id', $dimension, 'month')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if ($hasConflictingRows) {
                throw new RuntimeException("Откат Метрики невозможен: в {$table} есть дневные и месячные строки с одинаковым ключом.");
            }
        }

        Schema::dropIfExists('yandex_metrika_visits_period_totals');

        Schema::table('yandex_metrika_search_engines_stats', function (Blueprint $table) {
            $table->dropUnique('project_engine_month_grain_unique');
        });

        Schema::table('yandex_metrika_goal_direct_summary', function (Blueprint $table) {
            $table->dropUnique('project_goal_month_grain_ds_unique');
        });

        Schema::table('yandex_metrika_search_engines_stats', function (Blueprint $table) {
            $table->dropColumn('grain');
            $table->unique(['project_id', 'search_engine', 'month'], 'project_engine_month_unique');
        });

        Schema::table('yandex_metrika_goal_direct_summary', function (Blueprint $table) {
            $table->dropColumn('grain');
            $table->unique(['project_id', 'goal_name', 'month'], 'project_goal_month_ds_unique');
        });
    }

    /**
     * 1-е число без других дней того же месяца в группе → month, иначе day.
     *
     * @param  list<string>  $groupColumns
     */
    private function backfillGrain(string $table, array $groupColumns): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $groupSelect = implode(', ', $groupColumns);
            $groupJoin = implode(' AND ', array_map(
                fn (string $column): string => "t.{$column} = m.{$column}",
                $groupColumns
            ));

            DB::statement("
                UPDATE {$table} t
                INNER JOIN (
                    SELECT {$groupSelect}, DATE_FORMAT(month, '%Y-%m-01') AS month_start, COUNT(*) AS days_count
                    FROM {$table}
                    GROUP BY {$groupSelect}, DATE_FORMAT(month, '%Y-%m-01')
                ) m ON {$groupJoin}
                    AND DATE_FORMAT(t.month, '%Y-%m-01') = m.month_start
                SET t.grain = CASE
                    WHEN DAY(t.month) = 1 AND m.days_count = 1 THEN 'month'
                    ELSE 'day'
                END
            ");

            return;
        }

        $rows = DB::table($table)->get(['id', 'month', ...$groupColumns]);
        $counts = [];
        foreach ($rows as $row) {
            $monthStart = date('Y-m-01', strtotime((string) $row->month));
            $keyParts = array_map(static fn (string $column) => (string) $row->{$column}, $groupColumns);
            $key = implode('|', $keyParts).'|'.$monthStart;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        foreach ($rows as $row) {
            $monthStart = date('Y-m-01', strtotime((string) $row->month));
            $keyParts = array_map(static fn (string $column) => (string) $row->{$column}, $groupColumns);
            $key = implode('|', $keyParts).'|'.$monthStart;
            $isFirst = date('j', strtotime((string) $row->month)) === '1';
            $grain = ($isFirst && ($counts[$key] ?? 0) === 1) ? 'month' : 'day';
            DB::table($table)->where('id', $row->id)->update(['grain' => $grain]);
        }
    }
};
