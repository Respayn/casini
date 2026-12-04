<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Параллельные dispatch могли создать дубликаты до unique.
        $duplicates = DB::table('integration_sync_items')
            ->select('run_id', 'project_id', 'collector', DB::raw('MIN(id) as keep_id'))
            ->groupBy('run_id', 'project_id', 'collector')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $row) {
            DB::table('integration_sync_items')
                ->where('run_id', $row->run_id)
                ->where('project_id', $row->project_id)
                ->where('collector', $row->collector)
                ->where('id', '!=', $row->keep_id)
                ->delete();
        }

        Schema::table('integration_sync_items', function (Blueprint $table) {
            $table->unique(
                ['run_id', 'project_id', 'collector'],
                'isa_items_run_project_collector_uq'
            );
        });
    }

    public function down(): void
    {
        Schema::table('integration_sync_items', function (Blueprint $table) {
            $table->dropUnique('isa_items_run_project_collector_uq');
        });
    }
};
