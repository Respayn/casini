<?php

use App\Support\YandexMetrikaRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('yandex_metrika_search_engine_goals', function (Blueprint $table) {
            $table->boolean('month_confirmed')->default(false);
        });
    }

    public function down(): void
    {
        YandexMetrikaRollbackGuard::ensureCanRollback();

        Schema::table('yandex_metrika_search_engine_goals', function (Blueprint $table) {
            $table->dropColumn('month_confirmed');
        });
    }
};
