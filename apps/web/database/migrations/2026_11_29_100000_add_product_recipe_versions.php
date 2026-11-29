<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('products', 'is_active')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('is_active')->default(true);
            });
        }

        if (!Schema::hasTable('product_recipe_versions')) {
            Schema::create('product_recipe_versions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained()->cascadeOnDelete();
                $table->unsignedInteger('version_number');
                $table->date('effective_from');
                $table->date('effective_until')->nullable();
                $table->timestamps();
                $table->unique(['product_id', 'version_number']);
                $table->index(['product_id', 'effective_until']);
            });
        }

        if (!Schema::hasTable('product_recipe_components')) {
            Schema::create('product_recipe_components', function (Blueprint $table) {
                $table->id();
                $table->foreignId('recipe_version_id')->constrained('product_recipe_versions')->cascadeOnDelete();
                $table->foreignId('ingredient_product_id')->constrained('products')->restrictOnDelete();
                $table->decimal('minimum_quantity', 10, 4);
                $table->decimal('maximum_quantity', 10, 4);
                $table->timestamps();
                $table->unique(['recipe_version_id', 'ingredient_product_id']);
            });
        }

        if (Schema::hasTable('sale_details') && !Schema::hasColumn('sale_details', 'recipe_version_id')) {
            Schema::table('sale_details', function (Blueprint $table) {
                $table->foreignId('recipe_version_id')
                    ->nullable()
                    ->constrained('product_recipe_versions')
                    ->nullOnDelete();
            });
        }

        if (!Schema::hasTable('sale_recipe_consumptions')) {
            Schema::create('sale_recipe_consumptions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sale_detail_id')->constrained('sale_details')->cascadeOnDelete();
                $table->foreignId('ingredient_product_id')->constrained('products')->restrictOnDelete();
                $table->decimal('quantity', 10, 4);
                $table->timestamps();
                $table->unique(['sale_detail_id', 'ingredient_product_id']);
            });
        }

        if (Schema::hasTable('product_components')) {
            $legacyComponents = DB::table('product_components')
                ->join('products', 'products.id', '=', 'product_components.parent_product_id')
                ->whereIn('products.category', ['burger', 'extra', 'combo', 'production_formula'])
                ->select('product_components.parent_product_id', 'product_components.child_product_id', 'product_components.quantity', 'products.created_at')
                ->get()
                ->groupBy('parent_product_id');

            foreach ($legacyComponents as $productId => $components) {
                if (DB::table('product_recipe_versions')->where('product_id', $productId)->exists()) {
                    continue;
                }

                $effectiveFrom = $components->first()->created_at
                    ? substr($components->first()->created_at, 0, 10)
                    : now()->toDateString();
                $now = now();
                $versionId = DB::table('product_recipe_versions')->insertGetId([
                    'product_id' => $productId,
                    'version_number' => 1,
                    'effective_from' => $effectiveFrom,
                    'effective_until' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                foreach ($components as $component) {
                    DB::table('product_recipe_components')->insert([
                        'recipe_version_id' => $versionId,
                        'ingredient_product_id' => $component->child_product_id,
                        'minimum_quantity' => $component->quantity,
                        'maximum_quantity' => $component->quantity,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_recipe_consumptions');

        if (Schema::hasColumn('sale_details', 'recipe_version_id')) {
            Schema::table('sale_details', function (Blueprint $table) {
                $table->dropConstrainedForeignId('recipe_version_id');
            });
        }

        Schema::dropIfExists('product_recipe_components');
        Schema::dropIfExists('product_recipe_versions');

        if (Schema::hasColumn('products', 'is_active')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('is_active');
            });
        }
    }
};