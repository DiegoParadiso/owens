<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_lot_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_lot_id')->constrained('inventory_lots')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('movement_type', 20);
            $table->bigInteger('quantity_delta');
            $table->unsignedInteger('lot_quantity_before');
            $table->unsignedInteger('lot_quantity_after');
            $table->string('reason', 255);
            $table->timestamps();
            $table->index(['inventory_lot_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_lot_movements');
    }
};