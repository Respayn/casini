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
            $table->boolean('visits_collected')->nullable();
            $table->boolean('conversions_collected')->nullable();
        });

        $stats = DB::table('yandex_metrika_search_engines_stats');
        $stats->whereIn('project_id', DB::table('yandex_metrika_visits_period_totals')
            ->select('project_id')->where('report', 'visits_search_engines'))
            ->update(['visits_collected' => false]);

        DB::table('integration_project')
            ->join('integrations', 'integrations.id', '=', 'integration_project.integration_id')
            ->where('integrations.code', 'yandex_metrika')
            ->select('integration_project.id', 'integration_project.project_id', 'integration_project.settings')
            ->chunkById(200, function ($integrations): void {
                $projectIds = $integrations
                    ->filter(fn ($integration) => (json_decode($integration->settings ?? '', true)['visits_metric'] ?? null) === 'users')
                    ->pluck('project_id');
                DB::table('yandex_metrika_search_engines_stats')
                    ->whereIn('project_id', $projectIds)
                    ->update(['visits_collected' => false]);
            }, 'integration_project.id', 'id');
    }

    public function down(): void
    {
        $grainMigration = require __DIR__.'/2026_11_29_220000_add_grain_and_metrika_visits_period_totals.php';
        $grainMigration->ensureCanRollback();

        if (DB::table('yandex_metrika_search_engines_stats')->where('visits_collected', false)->exists()) {
            throw new RuntimeException('Откат Метрики невозможен: есть исторические значения без подтверждённой метрики визитов.');
        }

        Schema::table('yandex_metrika_search_engines_stats', function (Blueprint $table) {
            $table->dropColumn(['visits_collected', 'conversions_collected']);
        });
    }
};
