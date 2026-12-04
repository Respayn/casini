<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('yandex_search_api_deferred_orders', function (Blueprint $table) {
            $table->comment('Отложенные заказы Yandex Search API (searchAsync) на ночной съём позиций');

            $table->id();

            $table->foreignId('project_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('serp_task_id')
                ->constrained('serp_tasks')
                ->cascadeOnDelete();

            $table->date('check_date')
                ->comment('Дата снимка позиций (вчера по поясу агентства)');

            $table->string('operation_id', 128)
                ->comment('id операции Yandex Cloud');

            $table->string('status', 32)
                ->default('ordered')
                ->comment('ordered|done|failed');

            $table->timestamp('ordered_at');
            $table->timestamp('completed_at')->nullable();
            $table->text('last_error')->nullable();

            $table->timestamps();

            $table->unique(['serp_task_id', 'check_date'], 'ysa_deferred_orders_task_date_unique');
            $table->index(
                ['project_id', 'check_date', 'status'],
                'ysa_deferred_orders_project_date_status_idx',
            );
            $table->index(['status', 'ordered_at'], 'ysa_deferred_orders_status_ordered_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('yandex_search_api_deferred_orders');
    }
};
