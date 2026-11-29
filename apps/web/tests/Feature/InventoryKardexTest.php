<?php

namespace Tests\Feature;

use App\Models\InventoryLot;
use App\Models\InventoryLotMovement;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryLotService;
use App\Services\ProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InventoryKardexTest extends TestCase
{
    use RefreshDatabase;

    public function test_adjustments_and_waste_record_product_and_lot_balances_and_valuation(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $product = $this->createProduct(5);
        $lot = $this->createLot($product, 5, 20);
        $service = app(InventoryLotService::class);

        $service->adjust($lot, 7, $user->id, 'Conteo físico');
        $service->recordWaste($lot->fresh(), 3, $user->id, 'Producto dañado');

        $this->assertSame(4, (int) $product->fresh()->stock);
        $this->assertSame(4, (int) $lot->fresh()->remaining_quantity);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'inventory_lot_id' => $lot->id,
            'movement_type' => 'adjustment',
            'quantity_delta' => 2,
            'product_stock_before' => 5,
            'product_stock_after' => 7,
            'lot_quantity_before' => 5,
            'lot_quantity_after' => 7,
            'unit_cost' => 20,
            'value_delta' => 40,
        ]);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'inventory_lot_id' => $lot->id,
            'movement_type' => 'waste',
            'quantity_delta' => -3,
            'product_stock_before' => 7,
            'product_stock_after' => 4,
            'lot_quantity_before' => 7,
            'lot_quantity_after' => 4,
            'unit_cost' => 20,
            'value_delta' => -60,
        ]);
    }

    public function test_sale_consumption_and_cancellation_are_both_audited_against_the_same_lot(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = $this->createProduct(8);
        $lot = $this->createLot($product, 8, 15);
        $service = app(InventoryLotService::class);
        $saleReference = ['movement_type' => 'sale', 'reference_type' => 'sale', 'reference_id' => 41, 'user_id' => $user->id];

        $service->consumeSelected($product, 3, [['inventory_lot_id' => $lot->id, 'quantity' => 3]], null, $saleReference);
        $service->restoreAllocations([['inventory_lot_id' => $lot->id, 'quantity' => 3]], [
            'movement_type' => 'sale_return',
            'reference_type' => 'sale',
            'reference_id' => 41,
            'user_id' => $user->id,
        ]);

        $this->assertSame(8, (int) $product->fresh()->stock);
        $this->assertSame(8, (int) $lot->fresh()->remaining_quantity);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'inventory_lot_id' => $lot->id,
            'movement_type' => 'sale',
            'quantity_delta' => -3,
            'product_stock_before' => 8,
            'product_stock_after' => 5,
            'lot_quantity_before' => 8,
            'lot_quantity_after' => 5,
            'reference_type' => 'sale',
            'reference_id' => 41,
            'user_id' => $user->id,
            'value_delta' => -45,
        ]);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'inventory_lot_id' => $lot->id,
            'movement_type' => 'sale_return',
            'quantity_delta' => 3,
            'product_stock_before' => 5,
            'product_stock_after' => 8,
            'lot_quantity_before' => 5,
            'lot_quantity_after' => 8,
            'reference_type' => 'sale',
            'reference_id' => 41,
            'user_id' => $user->id,
            'value_delta' => 45,
        ]);
    }

    public function test_purchase_receipt_is_recorded_and_kardex_can_be_filtered(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $product = $this->createProduct(0);
        $product->update(['stock' => 4]);

        $lot = app(InventoryLotService::class)->createLot(
            $product->fresh(),
            4,
            'purchase',
            null,
            12.5,
            ['manufactured_at' => '2026-11-29'],
            ['movement_type' => 'purchase', 'reference_type' => 'purchase', 'reference_id' => 72, 'user_id' => $user->id]
        );

        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'inventory_lot_id' => $lot->id,
            'movement_type' => 'purchase',
            'quantity_delta' => 4,
            'product_stock_before' => 0,
            'product_stock_after' => 4,
            'lot_quantity_before' => 0,
            'lot_quantity_after' => 4,
            'reference_type' => 'purchase',
            'reference_id' => 72,
            'unit_cost' => 12.5,
            'value_delta' => 50,
        ]);

        $otherProduct = $this->createProduct(0);
        $otherProduct->update(['stock' => 1]);
        app(InventoryLotService::class)->createLot(
            $otherProduct->fresh(),
            1,
            'purchase',
            null,
            8,
            [],
            ['movement_type' => 'purchase', 'reference_type' => 'purchase', 'reference_id' => 73, 'user_id' => $user->id]
        );
        $inventoryLotService = app(InventoryLotService::class);
        for ($index = 0; $index < 10; $index++) {
            $otherProduct->increment('stock');
            $inventoryLotService->createLot(
                $otherProduct->fresh(),
                1,
                'purchase',
                null,
                8,
                [],
                ['movement_type' => 'purchase', 'reference_type' => 'purchase', 'reference_id' => 74 + $index, 'user_id' => $user->id]
            );
        }

        $this->get(route('inventory.lots.index', [
            'product_id' => $product->id,
            'movement_type' => 'purchase',
            'from' => now()->toDateString(),
            'to' => now()->toDateString(),
            'per_page' => 10,
        ]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Inventory/Lots')
                ->where('filters.product_id', (string) $product->id)
                ->where('filters.movement_type', 'purchase')
                ->where('filters.from', now()->toDateString())
                ->where('filters.to', now()->toDateString())
                ->has('movements.data', 1)
                ->where('movements.per_page', 10)
                ->where('movements.data.0.reference_id', 72)
                ->where('movements.data.0.product_stock_after', 4));

        $this->assertSame(1, InventoryLotMovement::where('product_id', $product->id)->count());
        $this->assertSame(11, InventoryLotMovement::where('product_id', $otherProduct->id)->count());

        $this->get(route('inventory.lots.index', ['per_page' => 10]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 10)
                ->where('movements.total', 12)
                ->where('movements.per_page', 10));
        $this->get(route('inventory.lots.index', ['per_page' => 10, 'page' => 2]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 2)
                ->where('movements.total', 12));
    }

    public function test_legacy_manual_stock_service_creates_a_traced_receipt(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $product = $this->createProduct(0);

        app(ProductService::class)->addStock($product, 3);

        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'movement_type' => 'receipt',
            'quantity_delta' => 3,
            'product_stock_before' => 0,
            'product_stock_after' => 3,
            'user_id' => $user->id,
            'reason' => 'Ingreso manual de stock.',
        ]);
    }

    public function test_initial_stock_is_recorded_as_an_opening_balance(): void
    {
        $product = $this->createProduct(3);

        $lot = app(InventoryLotService::class)->createOpeningLot($product);

        $this->assertSame(3, (int) $lot->remaining_quantity);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'inventory_lot_id' => $lot->id,
            'movement_type' => 'opening_balance',
            'quantity_delta' => 3,
            'product_stock_before' => 0,
            'product_stock_after' => 3,
            'lot_quantity_before' => 0,
            'lot_quantity_after' => 3,
        ]);
    }

    private function createProduct(int $stock): Product
    {
        return Product::create([
            'name' => 'Producto kardex ' . uniqid(),
            'price' => 100,
            'cost' => 15,
            'stock' => $stock,
            'type' => 'supply',
            'is_active' => true,
        ]);
    }

    private function createLot(Product $product, int $quantity, float $unitCost = 15): InventoryLot
    {
        return InventoryLot::create([
            'product_id' => $product->id,
            'lot_code' => 'TEST-' . uniqid(),
            'source' => 'opening',
            'manufactured_at' => '2026-11-29',
            'received_quantity' => $quantity,
            'remaining_quantity' => $quantity,
            'unit_cost' => $unitCost,
        ]);
    }
}