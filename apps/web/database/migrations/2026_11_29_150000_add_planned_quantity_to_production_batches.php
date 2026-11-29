<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('production_batches', 'planned_quantity')) {
            Schema::table('production_batches', function (Blueprint $table) {
                $table->unsignedInteger('planned_quantity')->nullable()->after('quantity');
            });
        }

        DB::table('production_batches')
            ->whereNull('planned_quantity')
            ->update(['planned_quantity' => DB::raw('quantity')]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('production_batches', 'planned_quantity')) {
            Schema::table('production_batches', function (Blueprint $table) {
                $table->dropColumn('planned_quantity');
            });
        }
    }
};