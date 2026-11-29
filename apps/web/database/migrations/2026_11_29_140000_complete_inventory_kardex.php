<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_lot_movements', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->after('inventory_lot_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('product_stock_before')->nullable()->after('quantity_delta');
            $table->unsignedInteger('product_stock_after')->nullable()->after('product_stock_before');
            $table->string('reference_type', 50)->nullable()->after('reason');
            $table->unsignedBigInteger('reference_id')->nullable()->after('reference_type');
            $table->decimal('unit_cost', 10, 2)->nullable()->after('reference_id');
            $table->decimal('value_delta', 14, 2)->nullable()->after('unit_cost');
            $table->index(['product_id', 'created_at']);
            $table->index(['movement_type', 'created_at']);
        });

        Schema::table('inventory_lot_movements', function (Blueprint $table) {
            $table->foreignId('inventory_lot_id')->nullable()->change();
            $table->unsignedInteger('lot_quantity_before')->nullable()->change();
            $table->unsignedInteger('lot_quantity_after')->nullable()->change();
        });

        DB::table('inventory_lot_movements')
            ->whereNotNull('inventory_lot_id')
            ->orderBy('id')
            ->chunkById(100, function ($movements) {
                foreach ($movements as $movement) {
                    $productId = DB::table('inventory_lots')
                        ->where('id', $movement->inventory_lot_id)
                        ->value('product_id');

                    if ($productId) {
                        DB::table('inventory_lot_movements')
                            ->where('id', $movement->id)
                            ->update(['product_id' => $productId]);
                    }
                }
            });

        DB::table('inventory_lot_movements')
            ->whereNull('reference_type')
            ->update(['reference_type' => 'legacy_history']);

        $now = now();
        DB::table('products')
            ->where('stock', '>', 0)
            ->orderBy('id')
            ->chunkById(100, function ($products) use ($now) {
                foreach ($products as $product) {
                    DB::table('inventory_lot_movements')->insert([
                        'inventory_lot_id' => null,
                        'product_id' => $product->id,
                        'user_id' => null,
                        'movement_type' => 'opening_balance',
                        'quantity_delta' => $product->stock,
                        'product_stock_before' => 0,
                        'product_stock_after' => $product->stock,
                        'lot_quantity_before' => null,
                        'lot_quantity_after' => null,
                        'reason' => 'Saldo inicial del kardex; los movimientos anteriores no pueden reconstruirse.',
                        'reference_type' => 'kardex_opening',
                        'reference_id' => null,
                        'unit_cost' => $product->cost ?? 0,
                        'value_delta' => round((float) $product->stock * (float) ($product->cost ?? 0), 2),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            });
    }

    public function down(): void
    {
        DB::table('inventory_lot_movements')
            ->where('reference_type', 'kardex_opening')
            ->where('movement_type', 'opening_balance')
            ->delete();

        Schema::table('inventory_lot_movements', function (Blueprint $table) {
            $table->dropIndex(['product_id', 'created_at']);
            $table->dropIndex(['movement_type', 'created_at']);
            $table->dropForeign(['product_id']);
            $table->dropColumn([
                'product_id',
                'product_stock_before',
                'product_stock_after',
                'reference_type',
                'reference_id',
                'unit_cost',
                'value_delta',
            ]);
        });
    }
};