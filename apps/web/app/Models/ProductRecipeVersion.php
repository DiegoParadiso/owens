<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductRecipeVersion extends Model
{
    protected $fillable = [
        'product_id',
        'version_number',
        'effective_from',
        'effective_until',
    ];

    protected $casts = [
        'effective_from' => 'date',
        'effective_until' => 'date',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function components()
    {
        return $this->hasMany(ProductRecipeComponent::class, 'recipe_version_id');
    }
}