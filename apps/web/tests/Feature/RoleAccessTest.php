<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\InventoryLot;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_can_access_sales_and_cash_but_not_finance_or_catalog(): void
    {
        $cashier = User::factory()->create(['role' => 'cajero']);

        $this->actingAs($cashier)->get(route('sales.index'))->assertOk();
        $this->actingAs($cashier)->get(route('cash_register.index'))->assertOk();
        $this->actingAs($cashier)->get(route('purchase.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('expense.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('product.index'))->assertForbidden();
    }

    public function test_encargado_can_access_inventory_and_recipes_but_not_sales(): void
    {
        $manager = User::factory()->create(['role' => 'encargado']);

        $this->actingAs($manager)->get(route('product.index'))->assertOk();
        $this->actingAs($manager)->get(route('product.indexMenu'))->assertOk();
        $this->actingAs($manager)->get(route('sales.index'))->assertForbidden();
        $this->actingAs($manager)->get(route('purchase.index'))->assertForbidden();
    }

    public function test_auditor_can_review_inventory_history_without_changing_stock(): void
    {
        $auditor = User::factory()->create(['role' => 'auditor']);
        $product = Product::create([
            'name' => 'Insumo para auditoría',
            'price' => 0,
            'cost' => 10,
            'stock' => 2,
            'type' => 'supply',
            'is_active' => true,
        ]);
        $lot = InventoryLot::create([
            'product_id' => $product->id,
            'lot_code' => 'AUDIT-READ-ONLY',
            'source' => 'purchase',
            'received_quantity' => 2,
            'remaining_quantity' => 2,
            'unit_cost' => 10,
        ]);

        $this->actingAs($auditor)->get(route('expense.index'))->assertOk();
        $this->actingAs($auditor)->get(route('purchase.index'))->assertOk();
        $this->actingAs($auditor)->get(route('report.index'))->assertOk();
        $this->actingAs($auditor)->get(route('inventory.lots.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canManageLots', false));
        $this->actingAs($auditor)->post(route('inventory.lots.waste', $lot), [
            'quantity' => 1,
            'reason' => 'Prueba de permiso',
        ])->assertForbidden();
        $this->actingAs($auditor)->get(route('product.index'))->assertForbidden();
        $this->actingAs($auditor)->get(route('sales.index'))->assertForbidden();

        $this->assertSame(2, (int) $product->fresh()->stock);
        $this->assertSame(2, (int) $lot->fresh()->remaining_quantity);
    }

    public function test_cook_can_open_coming_soon_but_not_inventory_or_sales(): void
    {
        $cook = User::factory()->create(['role' => 'cocinero']);

        $this->actingAs($cook)->get(route('coming.soon'))->assertOk();
        $this->actingAs($cook)->get(route('product.index'))->assertForbidden();
        $this->actingAs($cook)->get(route('sales.index'))->assertForbidden();
    }
}