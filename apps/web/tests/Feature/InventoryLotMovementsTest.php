<?php

namespace Tests\Feature;

use App\Models\InventoryLot;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\AfipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InventoryLotMovementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_page_lists_lots_and_recent_audited_movements(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = $this->createProduct(5);
        $lot = $this->createLot($product, 5);

        $this->actingAs($user)->get(route('inventory.lots.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Inventory/Lots')
                ->has('lots.data', 1)
                ->has('movements.data', 0));

        $this->post(route('inventory.lots.waste', $lot), ['quantity' => 1, 'reason' => 'Producto dañado']);

        $this->get(route('inventory.lots.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Inventory/Lots')
                ->has('movements.data', 1)
                ->where('movements.data.0.reason', 'Producto dañado'));
    }

    public function test_adjustment_reconciles_counted_lot_and_product_stock_in_both_directions(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $product = $this->createProduct(10);
        $lot = $this->createLot($product, 5);
        $this->createLot($product, 5);

        $this->post(route('inventory.lots.adjust', $lot), [
            'actual_quantity' => 8,
            'reason' => 'Diferencia de conteo físico',
        ])->assertRedirect(route('inventory.lots.index'));

        $this->assertSame(13, (int) $product->fresh()->stock);
        $this->assertSame(8, (int) $lot->fresh()->remaining_quantity);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'inventory_lot_id' => $lot->id,
            'user_id' => $user->id,
            'movement_type' => 'adjustment',
            'quantity_delta' => 3,
            'lot_quantity_before' => 5,
            'lot_quantity_after' => 8,
            'reason' => 'Diferencia de conteo físico',
        ]);

        $this->post(route('inventory.lots.adjust', $lot), [
            'actual_quantity' => 3,
            'reason' => 'Corrección de saldo',
        ])->assertRedirect(route('inventory.lots.index'));

        $this->assertSame(8, (int) $product->fresh()->stock);
        $this->assertSame(3, (int) $lot->fresh()->remaining_quantity);
        $this->assertDatabaseCount('inventory_lot_movements', 2);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'inventory_lot_id' => $lot->id,
            'movement_type' => 'adjustment',
            'quantity_delta' => -5,
            'lot_quantity_before' => 8,
            'lot_quantity_after' => 3,
        ]);
    }

    public function test_waste_deducts_stock_and_excess_or_invalid_waste_is_rejected_without_partial_changes(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $product = $this->createProduct(5);
        $lot = $this->createLot($product, 5);

        $this->post(route('inventory.lots.waste', $lot), [
            'quantity' => 2,
            'reason' => 'Vencimiento',
        ])->assertRedirect(route('inventory.lots.index'));

        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertSame(3, (int) $lot->fresh()->remaining_quantity);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'inventory_lot_id' => $lot->id,
            'movement_type' => 'waste',
            'quantity_delta' => -2,
            'lot_quantity_before' => 5,
            'lot_quantity_after' => 3,
        ]);

        $this->from(route('inventory.lots.index'))->post(route('inventory.lots.waste', $lot), [
            'quantity' => 4,
            'reason' => 'Dañado',
        ])->assertSessionHasErrors('quantity');

        $this->from(route('inventory.lots.index'))->post(route('inventory.lots.waste', $lot), [
            'quantity' => 0,
            'reason' => '',
        ])->assertSessionHasErrors(['quantity', 'reason']);

        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertSame(3, (int) $lot->fresh()->remaining_quantity);
        $this->assertDatabaseCount('inventory_lot_movements', 1);
    }

    public function test_expired_lot_disposal_removes_its_full_balance_and_records_audited_kardex_movement(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $product = $this->createProduct(9);
        $expiredLot = $this->createLot($product, 4, now()->subDay()->toDateString());
        $this->createLot($product, 5, now()->addDay()->toDateString());

        $this->post(route('inventory.lots.expired-disposal', $expiredLot), [
            'reason' => 'Retiro sanitario por vencimiento',
        ])->assertRedirect(route('inventory.lots.index'));

        $this->assertSame(5, (int) $product->fresh()->stock);
        $this->assertSame(0, (int) $expiredLot->fresh()->remaining_quantity);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'inventory_lot_id' => $expiredLot->id,
            'product_id' => $product->id,
            'user_id' => $user->id,
            'movement_type' => 'expired_disposal',
            'quantity_delta' => -4,
            'product_stock_before' => 9,
            'product_stock_after' => 5,
            'lot_quantity_before' => 4,
            'lot_quantity_after' => 0,
            'reason' => 'Retiro sanitario por vencimiento',
            'unit_cost' => 1,
            'value_delta' => -4,
        ]);
    }

    public function test_expired_lot_disposal_rejects_nonexpired_or_empty_lots_without_mutation(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $product = $this->createProduct(5);
        $validLot = $this->createLot($product, 5, now()->toDateString());

        $this->from(route('inventory.lots.index'))->post(route('inventory.lots.expired-disposal', $validLot), [
            'reason' => 'Intento de baja',
        ])->assertSessionHasErrors('lot');

        $noExpirationLot = $this->createLot($product, 0);
        $this->from(route('inventory.lots.index'))->post(route('inventory.lots.expired-disposal', $noExpirationLot), [
            'reason' => 'Sin fecha de vencimiento',
        ])->assertSessionHasErrors('lot');

        $validLot->update(['expiration_date' => now()->subDay()->toDateString(), 'remaining_quantity' => 0]);
        $this->from(route('inventory.lots.index'))->post(route('inventory.lots.expired-disposal', $validLot), [
            'reason' => 'Lote ya agotado',
        ])->assertSessionHasErrors('lot');

        $this->assertSame(5, (int) $product->fresh()->stock);
        $this->assertSame(0, (int) $validLot->fresh()->remaining_quantity);
        $this->assertDatabaseCount('inventory_lot_movements', 0);
    }

    public function test_expired_lot_disposal_rejects_stock_aggregate_mismatch_without_partial_changes(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = $this->createProduct(5);
        $lot = $this->createLot($product, 6, now()->subDay()->toDateString());

        $this->actingAs($user)->from(route('inventory.lots.index'))
            ->post(route('inventory.lots.expired-disposal', $lot), [
                'reason' => 'Lote supera el agregado',
            ])->assertSessionHasErrors('lot');

        $this->assertSame(5, (int) $product->fresh()->stock);
        $this->assertSame(6, (int) $lot->fresh()->remaining_quantity);
        $this->assertDatabaseCount('inventory_lot_movements', 0);
    }

    public function test_noop_adjustment_is_rejected_and_zero_count_is_supported(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = $this->createProduct(5);
        $lot = $this->createLot($product, 5);

        $this->actingAs($user)->from(route('inventory.lots.index'))
            ->post(route('inventory.lots.adjust', $lot), [
                'actual_quantity' => 5,
                'reason' => 'Conteo de control',
            ])->assertSessionHasErrors('actual_quantity');

        $this->assertSame(5, (int) $product->fresh()->stock);
        $this->assertSame(5, (int) $lot->fresh()->remaining_quantity);
        $this->assertDatabaseCount('inventory_lot_movements', 0);

        $this->post(route('inventory.lots.adjust', $lot), [
            'actual_quantity' => 0,
            'reason' => 'Lote agotado en conteo físico',
        ])->assertRedirect(route('inventory.lots.index'));

        $this->assertSame(0, (int) $product->fresh()->stock);
        $this->assertSame(0, (int) $lot->fresh()->remaining_quantity);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'inventory_lot_id' => $lot->id,
            'quantity_delta' => -5,
            'lot_quantity_after' => 0,
        ]);
    }

    public function test_only_inventory_managers_can_view_or_record_lot_movements(): void
    {
        $cashier = User::factory()->create(['role' => 'cajero']);
        $lot = $this->createLot($this->createProduct(5), 5);

        $this->actingAs($cashier)->get(route('inventory.lots.index'))->assertForbidden();
        $this->post(route('inventory.lots.adjust', $lot), ['actual_quantity' => 4, 'reason' => 'Conteo'])
            ->assertForbidden();
        $this->post(route('inventory.lots.waste', $lot), ['quantity' => 1, 'reason' => 'Daño'])
            ->assertForbidden();
        $this->post(route('inventory.lots.expired-disposal', $lot), ['reason' => 'Vencido'])
            ->assertForbidden();

        $this->assertSame(5, (int) $lot->fresh()->remaining_quantity);
        $this->assertDatabaseCount('inventory_lot_movements', 0);
    }

    public function test_sale_cancellation_can_restore_a_lot_after_positive_adjustment(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($user);
        $product = $this->createProduct(5, 'Producto vendible');
        $product->update(['type' => 'single', 'category' => 'other', 'price' => 100]);
        $lot = $this->createLot($product, 5);
        $this->mock(AfipService::class, function ($mock): void {
            $mock->shouldReceive('getLastVoucher')->once()->with(1, 11)->andReturn(0);
            $mock->shouldReceive('requestCAE')->once()->andReturn((object) ['Resultado' => 'R']);
        });

        $this->actingAs($user)->post(route('sales.store'), [
            'product_id' => [$product->id],
            'quantity' => [2],
            'payment_method' => 'transfer',
        ])->assertRedirect(route('sales.index'));

        $sale = Sale::firstOrFail();
        $this->post(route('inventory.lots.adjust', $lot), [
            'actual_quantity' => 6,
            'reason' => 'Conteo físico posterior a venta',
        ])->assertRedirect(route('inventory.lots.index'));

        $this->delete(route('sales.destroy', $sale->id))->assertRedirect(route('sales.index'));

        $this->assertSame(8, (int) $product->fresh()->stock);
        $this->assertSame(8, (int) $lot->fresh()->remaining_quantity);
    }

    private function createProduct(int $stock, string $name = 'Insumo de prueba'): Product
    {
        return Product::create([
            'name' => $name,
            'type' => 'supply',
            'category' => 'other',
            'price' => 0,
            'cost' => 1,
            'stock' => $stock,
        ]);
    }

    private function createLot(Product $product, int $quantity, ?string $expirationDate = null): InventoryLot
    {
        return InventoryLot::create([
            'product_id' => $product->id,
            'lot_code' => 'TEST-' . uniqid(),
            'source' => 'purchase',
            'manufactured_at' => now()->toDateString(),
            'expiration_date' => $expirationDate,
            'received_quantity' => $quantity,
            'remaining_quantity' => $quantity,
            'unit_cost' => 1,
        ]);
    }
}