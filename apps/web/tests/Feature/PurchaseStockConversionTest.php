<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseStockConversionTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchase_converts_purchased_units_to_base_units_and_updates_average_cost(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = Product::create([
            'name' => 'Insumo por paquete',
            'price' => 0,
            'stock' => 10,
            'cost' => 5,
            'type' => 'supply',
            'category' => 'other',
            'conversion_factor' => 5,
            'usage_factor' => 2,
        ]);

        $response = $this->actingAs($user)->post(route('purchase.store'), [
            'supplier_id' => null,
            'date' => now()->toDateString(),
            'product_id' => [$product->id],
            'quantity' => [2],
            'unit_cost' => [30],
            'payment_method' => 'transfer',
        ]);

        $response->assertRedirect(route('purchase.index'));

        $purchase = Purchase::with('details')->firstOrFail();
        $this->assertEquals(60.0, (float) $purchase->total_cost);
        $this->assertSame(2, $purchase->details->first()->quantity);
        $this->assertSame(20, $purchase->details->first()->base_quantity);
        $this->assertEquals(30.0, (float) $purchase->details->first()->unit_cost);
        $this->assertSame(30, $product->fresh()->stock);
        $this->assertEquals(3.67, (float) $product->fresh()->cost);
    }

    public function test_purchase_with_invalid_conversion_factor_rolls_back_all_changes(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = Product::create([
            'name' => 'Insumo con conversión inválida',
            'price' => 0,
            'stock' => 10,
            'cost' => 5,
            'type' => 'supply',
            'category' => 'other',
            'conversion_factor' => 0,
            'usage_factor' => 2,
        ]);

        $response = $this->actingAs($user)->from(route('purchase.index'))->post(route('purchase.store'), [
            'supplier_id' => null,
            'date' => now()->toDateString(),
            'product_id' => [$product->id],
            'quantity' => [2],
            'unit_cost' => [30],
            'payment_method' => 'transfer',
        ]);

        $response->assertRedirect(route('purchase.index'));
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('purchase_details', 0);
        $this->assertSame(10, $product->fresh()->stock);
        $this->assertEquals(5.0, (float) $product->fresh()->cost);
    }

    public function test_purchase_that_converts_to_fractional_base_units_is_rejected(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = Product::create([
            'name' => 'Insumo con fracción de unidad',
            'price' => 0,
            'stock' => 10,
            'cost' => 5,
            'type' => 'supply',
            'category' => 'other',
            'conversion_factor' => 0.5,
            'usage_factor' => 1,
        ]);

        $response = $this->actingAs($user)->from(route('purchase.index'))->post(route('purchase.store'), [
            'supplier_id' => null,
            'date' => now()->toDateString(),
            'product_id' => [$product->id],
            'quantity' => [1],
            'unit_cost' => [30],
            'payment_method' => 'transfer',
        ]);

        $response->assertRedirect(route('purchase.index'));
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('purchase_details', 0);
        $this->assertSame(10, $product->fresh()->stock);
        $this->assertEquals(5.0, (float) $product->fresh()->cost);
    }

    public function test_purchase_quantity_must_match_integer_detail_storage(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = Product::create([
            'name' => 'Insumo con cantidad fraccionaria',
            'price' => 0,
            'stock' => 10,
            'cost' => 5,
            'type' => 'supply',
            'category' => 'other',
            'conversion_factor' => 2,
            'usage_factor' => 2,
        ]);

        $response = $this->actingAs($user)->from(route('purchase.index'))->post(route('purchase.store'), [
            'supplier_id' => null,
            'date' => now()->toDateString(),
            'product_id' => [$product->id],
            'quantity' => [1.5],
            'unit_cost' => [30],
            'payment_method' => 'transfer',
        ]);

        $response->assertRedirect(route('purchase.index'));
        $response->assertSessionHasErrors('quantity.0');
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('purchase_details', 0);
        $this->assertSame(10, $product->fresh()->stock);
        $this->assertEquals(5.0, (float) $product->fresh()->cost);
    }

    public function test_menu_product_cannot_be_purchased_as_an_inventory_item(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $menuProduct = Product::create([
            'name' => 'Hamburguesa no comprable',
            'price' => 250,
            'stock' => 0,
            'type' => 'single',
            'category' => 'burger',
        ]);

        $this->actingAs($user)->from(route('purchase.index'))->post(route('purchase.store'), [
            'supplier_id' => null,
            'date' => now()->toDateString(),
            'product_id' => [$menuProduct->id],
            'quantity' => [1],
            'unit_cost' => [100],
            'payment_method' => 'transfer',
        ])->assertSessionHasErrors('product_id.0');

        $this->assertDatabaseCount('purchases', 0);
        $this->assertSame(0, $menuProduct->fresh()->stock);
    }
}