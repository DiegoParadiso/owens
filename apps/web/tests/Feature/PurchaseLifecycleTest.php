<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_updating_purchase_reverses_and_reapplies_stock_in_base_units(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = $this->createProduct(stock: 20, cost: 3);
        $purchase = $this->createPurchase($user, $product, quantity: 2, unitCost: 30);

        $response = $this->actingAs($user)->put(route('purchase.update', $purchase), [
            'supplier_id' => null,
            'date' => now()->toDateString(),
            'product_id' => [$product->id],
            'quantity' => [1],
            'unit_cost' => [40],
            'payment_method' => 'transfer',
        ]);

        $response->assertRedirect(route('purchase.index'));
        $this->assertSame(10, $product->fresh()->stock);
        $this->assertEquals(4.0, (float) $product->fresh()->cost);
        $this->assertEquals(40.0, (float) $purchase->fresh()->total_cost);
        $this->assertSame(1, $purchase->fresh()->details->first()->quantity);
        $this->assertSame(10, $purchase->fresh()->details->first()->base_quantity);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'movement_type' => 'purchase_reversal',
            'quantity_delta' => -20,
            'product_stock_before' => 20,
            'product_stock_after' => 0,
            'reference_type' => 'purchase',
            'reference_id' => $purchase->id,
        ]);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'movement_type' => 'purchase',
            'quantity_delta' => 10,
            'product_stock_before' => 0,
            'product_stock_after' => 10,
            'reference_type' => 'purchase',
            'reference_id' => $purchase->id,
        ]);
    }

    public function test_deleting_purchase_reverses_stock_in_base_units(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = $this->createProduct(stock: 20, cost: 3);
        $purchase = $this->createPurchase($user, $product, quantity: 2, unitCost: 30);
        $product->update(['conversion_factor' => 1, 'usage_factor' => 1]);

        $response = $this->actingAs($user)->delete(route('purchase.destroy', $purchase));

        $response->assertRedirect(route('purchase.index'));
        $this->assertDatabaseMissing('purchases', ['id' => $purchase->id]);
        $this->assertSame(0, $product->fresh()->stock);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'movement_type' => 'purchase_reversal',
            'quantity_delta' => -20,
            'product_stock_before' => 20,
            'product_stock_after' => 0,
            'reference_type' => 'purchase',
            'reference_id' => $purchase->id,
        ]);
    }

    public function test_purchase_cannot_be_updated_or_deleted_when_stock_is_insufficient_to_reverse_it(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = $this->createProduct(stock: 5, cost: 3);
        $purchase = $this->createPurchase($user, $product, quantity: 2, unitCost: 30);

        $this->actingAs($user)
            ->from(route('purchase.index'))
            ->put(route('purchase.update', $purchase), [
                'supplier_id' => null,
                'date' => now()->toDateString(),
                'product_id' => [$product->id],
                'quantity' => [1],
                'unit_cost' => [40],
                'payment_method' => 'transfer',
            ])
            ->assertRedirect(route('purchase.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('purchases', ['id' => $purchase->id]);
        $this->assertSame(5, $product->fresh()->stock);
        $this->assertSame(2, $purchase->fresh()->details->first()->quantity);

        $this->actingAs($user)
            ->from(route('purchase.index'))
            ->delete(route('purchase.destroy', $purchase))
            ->assertRedirect(route('purchase.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('purchases', ['id' => $purchase->id]);
        $this->assertSame(5, $product->fresh()->stock);
    }

    private function createProduct(int $stock, float $cost): Product
    {
        return Product::create([
            'name' => 'Insumo en paquetes',
            'price' => 0,
            'stock' => $stock,
            'cost' => $cost,
            'type' => 'supply',
            'category' => 'other',
            'conversion_factor' => 5,
            'usage_factor' => 2,
        ]);
    }

    private function createPurchase(User $user, Product $product, int $quantity, float $unitCost): Purchase
    {
        $purchase = Purchase::create([
            'supplier_id' => null,
            'date' => now(),
            'total_cost' => $quantity * $unitCost,
            'user_id' => $user->id,
            'payment_method' => 'transfer',
        ]);

        PurchaseDetail::create([
            'purchase_id' => $purchase->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
            'base_quantity' => $quantity * 10,
            'unit_cost' => $unitCost,
            'total_cost' => $quantity * $unitCost,
        ]);

        return $purchase;
    }
}