<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryLot extends Model
{
    protected $fillable = [
        'product_id',
        'lot_code',
        'source',
        'purchase_detail_id',
        'production_batch_id',
        'manufactured_at',
        'expiration_date',
        'received_quantity',
        'remaining_quantity',
        'unit_cost',
    ];

    protected $casts = [
        'manufactured_at' => 'date',
        'expiration_date' => 'date',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function purchaseDetail()
    {
        return $this->belongsTo(PurchaseDetail::class);
    }

    public function productionBatch()
    {
        return $this->belongsTo(ProductionBatch::class);
    }

    public function productionConsumptions()
    {
        return $this->hasMany(ProductionBatchConsumption::class);
    }

    public function saleConsumptions()
    {
        return $this->hasMany(SaleLotConsumption::class);
    }

    public function movements()
    {
        return $this->hasMany(InventoryLotMovement::class);
    }
}