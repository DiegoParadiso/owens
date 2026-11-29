<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class SaleDetail extends Model
{
    use HasFactory;

    protected $table = 'sale_details';

    protected $fillable = [
        'sale_id',
        'product_id',
        'price',
        'quantity',
        'subtotal',
        'cost',
        'recipe_version_id',
    ];

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'sale_id', 'id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    public function recipeVersion()
    {
        return $this->belongsTo(ProductRecipeVersion::class, 'recipe_version_id');
    }

    public function recipeConsumptions()
    {
        return $this->hasMany(SaleRecipeConsumption::class, 'sale_detail_id');
    }

    public function lotConsumptions()
    {
        return $this->hasMany(SaleLotConsumption::class, 'sale_detail_id');
    }
}
