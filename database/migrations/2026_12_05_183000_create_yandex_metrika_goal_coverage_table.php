<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('yandex_metrika_goal_coverage', function (Blueprint $table): void {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('report', 32);
            $table->date('date');
            $table->primary(['project_id', 'report', 'date'], 'metrika_goal_coverage_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('yandex_metrika_goal_coverage');
    }
};
