<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseDetail extends Model
{
    protected $fillable = ['purchase_id', 'product_id', 'quantity', 'base_quantity', 'expiration_date', 'unit_cost', 'total_cost'];

    protected $casts = [
        'expiration_date' => 'date',
    ];

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function inventoryLot()
    {
        return $this->hasOne(InventoryLot::class);
    }
}
