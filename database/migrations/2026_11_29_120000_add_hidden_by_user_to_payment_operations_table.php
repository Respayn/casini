<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_operations', function (Blueprint $table) {
            $table->boolean('hidden_by_user')->default(false)->after('deleted_at')
                ->comment('Строку скрыл человек в ДРС; повтор пакета 1С не восстанавливает');
        });
    }

    public function down(): void
    {
        Schema::table('payment_operations', function (Blueprint $table) {
            $table->dropColumn('hidden_by_user');
        });
    }
};
