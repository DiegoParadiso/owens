<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Product extends Model // Changed class name from Produk to Product
{
    use HasFactory; // Added this line

    protected $table = 'products'; // Added this line

    protected $fillable = [
        'name', // Changed from 'Nama' to 'name'
        'icon', // Icon for display
        'price', // Changed from 'Harga' to 'price'
        'stock', // Changed from 'Stok' to 'stock'
        'cost', // Changed from 'cost_price' to 'cost'
        'type',
        'category',
        'purchase_unit',
        'usage_unit',
        'conversion_factor',
        'base_unit',
        'usage_factor',
        'batch_yield', // Added batch_yield
        'shelf_life_days',
        'is_active',
        'user_id' // Changed from 'Users_id' to 'user_id'
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'shelf_life_days' => 'integer',
    ];

    public function saleDetails() // Changed method name from detailPenjualans to saleDetails
    {
        return $this->hasMany(SaleDetail::class, 'product_id', 'id'); // Changed DetailPenjualan to SaleDetail and ProdukId to product_id
    }

    public function purchaseDetails()
    {
        return $this->hasMany(PurchaseDetail::class, 'product_id');
    }

    public function components()
    {
        return $this->hasMany(ProductComponent::class, 'parent_product_id');
    }

    public function recipeVersions()
    {
        return $this->hasMany(ProductRecipeVersion::class);
    }

    public function inventoryLots()
    {
        return $this->hasMany(InventoryLot::class);
    }

    public function inventoryMovements()
    {
        return $this->hasMany(InventoryLotMovement::class);
    }
}
