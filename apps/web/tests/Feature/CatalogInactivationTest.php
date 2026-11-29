<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\MenuRecipeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogInactivationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_cannot_open_inventory_directly(): void
    {
        $cashier = User::factory()->create(['role' => 'cajero']);

        $this->actingAs($cashier)->get(route('product.index'))->assertForbidden();
    }

    public function test_inventory_inactivation_preserves_product_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $product = $this->inventoryProduct('Leche descontinuada');

        $this->actingAs($admin)->delete(route('product.destroy', $product->id))
            ->assertRedirect(route('product.index'));

        $this->assertDatabaseHas('products', ['id' => $product->id, 'is_active' => false]);
        $this->assertSame(0, Product::where('is_active', true)->where('id', $product->id)->count());
    }

    public function test_inventory_item_with_stock_cannot_be_inactivated(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $product = $this->inventoryProduct('Harina con stock', 10);

        $this->actingAs($admin)->from(route('product.index'))
            ->delete(route('product.destroy', $product->id))
            ->assertSessionHasErrors('product');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'is_active' => true]);
    }

    public function test_inventory_item_required_by_an_active_recipe_cannot_be_inactivated(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->inventoryProduct('Pan brioche', 0);
        $this->actingAs($admin);
        app(MenuRecipeService::class)->create([
            'name' => 'Hamburguesa con pan',
            'price' => 500,
            'category' => 'burger',
            'valid_from' => now()->toDateString(),
            'items' => [[
                'child_product_id' => $ingredient->id,
                'minimum_quantity' => 0,
                'maximum_quantity' => 1,
            ]],
        ]);

        $this->from(route('product.index'))
            ->delete(route('product.destroy', $ingredient->id))
            ->assertSessionHasErrors('product');

        $this->assertDatabaseHas('products', ['id' => $ingredient->id, 'is_active' => true]);
    }

    private function inventoryProduct(string $name, int $stock = 0): Product
    {
        return Product::create([
            'name' => $name,
            'type' => 'supply',
            'category' => 'other',
            'stock' => $stock,
            'cost' => 2,
        ]);
    }
}