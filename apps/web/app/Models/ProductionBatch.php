<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductionBatch extends Model
{
    protected $fillable = [
        'product_id',
        'recipe_version_id',
        'user_id',
        'quantity',
        'planned_quantity',
        'manufactured_at',
        'expiration_date',
        'unit_cost',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'planned_quantity' => 'integer',
        'manufactured_at' => 'datetime:Y-m-d H:i:s',
        'expiration_date' => 'date',
    ];

    public function yieldLossQuantity(): int
    {
        return max(0, (int) ($this->planned_quantity ?? $this->quantity) - (int) $this->quantity);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function recipeVersion()
    {
        return $this->belongsTo(ProductRecipeVersion::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function lot()
    {
        return $this->hasOne(InventoryLot::class);
    }

    public function consumptions()
    {
        return $this->hasMany(ProductionBatchConsumption::class);
    }
}