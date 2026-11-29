<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryLotMovement extends Model
{
    protected $fillable = [
        'inventory_lot_id',
        'product_id',
        'user_id',
        'movement_type',
        'quantity_delta',
        'product_stock_before',
        'product_stock_after',
        'lot_quantity_before',
        'lot_quantity_after',
        'reason',
        'reference_type',
        'reference_id',
        'unit_cost',
        'value_delta',
    ];

    protected $casts = [
        'quantity_delta' => 'integer',
        'product_stock_before' => 'integer',
        'product_stock_after' => 'integer',
        'lot_quantity_before' => 'integer',
        'lot_quantity_after' => 'integer',
        'unit_cost' => 'decimal:2',
        'value_delta' => 'decimal:2',
    ];

    public function lot()
    {
        return $this->belongsTo(InventoryLot::class, 'inventory_lot_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}