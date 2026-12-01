<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('yandex_search_api_incomplete_days', function (Blueprint $table) {
            $table->comment('День Search API с незавершённым съёмом (нельзя публиковать частичный ТОП-10)');

            $table->id();

            $table->foreignId('project_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->date('date')
                ->comment('День незавершённого снимка');

            $table->timestamps();

            $table->unique(['project_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('yandex_search_api_incomplete_days');
    }
};
