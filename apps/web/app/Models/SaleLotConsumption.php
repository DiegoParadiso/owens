<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleLotConsumption extends Model
{
    protected $fillable = ['sale_detail_id', 'inventory_lot_id', 'quantity'];

    public function saleDetail()
    {
        return $this->belongsTo(SaleDetail::class);
    }

    public function lot()
    {
        return $this->belongsTo(InventoryLot::class, 'inventory_lot_id');
    }
}