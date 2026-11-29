<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleRecipeConsumption extends Model
{
    protected $fillable = [
        'sale_detail_id',
        'ingredient_product_id',
        'quantity',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
    ];

    public function saleDetail()
    {
        return $this->belongsTo(SaleDetail::class, 'sale_detail_id');
    }

    public function ingredient()
    {
        return $this->belongsTo(Product::class, 'ingredient_product_id');
    }
}