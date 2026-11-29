<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductRecipeComponent extends Model
{
    protected $fillable = [
        'recipe_version_id',
        'ingredient_product_id',
        'minimum_quantity',
        'maximum_quantity',
    ];

    protected $casts = [
        'minimum_quantity' => 'decimal:4',
        'maximum_quantity' => 'decimal:4',
    ];

    public function recipeVersion()
    {
        return $this->belongsTo(ProductRecipeVersion::class, 'recipe_version_id');
    }

    public function ingredient()
    {
        return $this->belongsTo(Product::class, 'ingredient_product_id');
    }
}