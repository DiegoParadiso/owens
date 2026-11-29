<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('products', 'shelf_life_days')) {
            Schema::table('products', function (Blueprint $table) {
                $table->unsignedInteger('shelf_life_days')->nullable()->after('batch_yield');
            });
        }

        if (Schema::hasTable('purchase_details') && !Schema::hasColumn('purchase_details', 'expiration_date')) {
            Schema::table('purchase_details', function (Blueprint $table) {
                $table->date('expiration_date')->nullable()->after('base_quantity');
            });
        }

        if (!Schema::hasTable('production_batches')) {
            Schema::create('production_batches', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained()->restrictOnDelete();
                $table->foreignId('recipe_version_id')->constrained('product_recipe_versions')->restrictOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->unsignedInteger('quantity');
                $table->date('manufactured_at');
                $table->date('expiration_date');
                $table->decimal('unit_cost', 10, 2)->default(0);
                $table->timestamps();
                $table->index(['product_id', 'manufactured_at']);
            });
        }

        if (!Schema::hasTable('inventory_lots')) {
            Schema::create('inventory_lots', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained()->restrictOnDelete();
                $table->string('lot_code')->unique();
                $table->string('source', 30);
                $table->foreignId('purchase_detail_id')->nullable()->unique()->constrained('purchase_details')->nullOnDelete();
                $table->foreignId('production_batch_id')->nullable()->unique()->constrained('production_batches')->nullOnDelete();
                $table->date('manufactured_at')->nullable();
                $table->date('expiration_date')->nullable();
                $table->unsignedInteger('received_quantity');
                $table->unsignedInteger('remaining_quantity');
                $table->decimal('unit_cost', 10, 2)->default(0);
                $table->timestamps();
                $table->index(['product_id', 'expiration_date', 'remaining_quantity']);
            });
        }

        if (!Schema::hasTable('production_batch_consumptions')) {
            Schema::create('production_batch_consumptions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('production_batch_id')->constrained()->cascadeOnDelete();
                $table->foreignId('inventory_lot_id')->constrained('inventory_lots')->restrictOnDelete();
                $table->unsignedInteger('quantity');
                $table->timestamps();
                $table->unique(['production_batch_id', 'inventory_lot_id']);
            });
        }

        if (!Schema::hasTable('sale_lot_consumptions')) {
            Schema::create('sale_lot_consumptions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sale_detail_id')->constrained()->cascadeOnDelete();
                $table->foreignId('inventory_lot_id')->constrained('inventory_lots')->restrictOnDelete();
                $table->unsignedInteger('quantity');
                $table->timestamps();
                $table->unique(['sale_detail_id', 'inventory_lot_id']);
            });
        }

        DB::table('products')
            ->where('stock', '>', 0)
            ->orderBy('id')
            ->chunkById(100, function ($products) {
                foreach ($products as $product) {
                    $lotCode = 'OPENING-' . $product->id;
                    if (DB::table('inventory_lots')->where('lot_code', $lotCode)->exists()) {
                        continue;
                    }

                    DB::table('inventory_lots')->insert([
                        'product_id' => $product->id,
                        'lot_code' => $lotCode,
                        'source' => 'opening',
                        'manufactured_at' => substr($product->created_at ?? now()->toDateString(), 0, 10),
                        'expiration_date' => null,
                        'received_quantity' => $product->stock,
                        'remaining_quantity' => $product->stock,
                        'unit_cost' => $product->cost ?? 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_lot_consumptions');
        Schema::dropIfExists('production_batch_consumptions');
        Schema::dropIfExists('inventory_lots');
        Schema::dropIfExists('production_batches');

        if (Schema::hasColumn('purchase_details', 'expiration_date')) {
            Schema::table('purchase_details', function (Blueprint $table) {
                $table->dropColumn('expiration_date');
            });
        }

        if (Schema::hasColumn('products', 'shelf_life_days')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('shelf_life_days');
            });
        }
    }
};