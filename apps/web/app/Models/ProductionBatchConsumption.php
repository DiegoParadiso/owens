<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductionBatchConsumption extends Model
{
    protected $fillable = ['production_batch_id', 'inventory_lot_id', 'quantity'];

    public function productionBatch()
    {
        return $this->belongsTo(ProductionBatch::class);
    }

    public function lot()
    {
        return $this->belongsTo(InventoryLot::class, 'inventory_lot_id');
    }
}