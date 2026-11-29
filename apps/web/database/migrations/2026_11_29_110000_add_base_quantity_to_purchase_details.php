<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('purchase_details', 'base_quantity')) {
            Schema::table('purchase_details', function (Blueprint $table) {
                $table->unsignedInteger('base_quantity')->nullable()->after('quantity');
            });
        }

        DB::table('purchase_details')->whereNull('base_quantity')->orderBy('id')->chunkById(100, function ($details) {
            foreach ($details as $detail) {
                $product = $detail->product_id
                    ? DB::table('products')->where('id', $detail->product_id)->first()
                    : null;
                $conversionFactor = (float) ($product->conversion_factor ?? 1);
                $usageFactor = (float) ($product->usage_factor ?? 1);
                $baseQuantity = (float) $detail->quantity * $conversionFactor * $usageFactor;

                if ($baseQuantity > 0 && abs($baseQuantity - round($baseQuantity)) < 0.0000001) {
                    DB::table('purchase_details')
                        ->where('id', $detail->id)
                        ->update(['base_quantity' => (int) round($baseQuantity)]);
                }
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('purchase_details', 'base_quantity')) {
            Schema::table('purchase_details', function (Blueprint $table) {
                $table->dropColumn('base_quantity');
            });
        }
    }
};