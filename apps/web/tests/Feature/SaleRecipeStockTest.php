<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\User;
use App\Services\AfipService;
use App\Services\MenuRecipeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SaleRecipeStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_sale_consumes_components_and_records_the_recipe_version(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($admin);
        $ingredient = $this->ingredient('Harina para venta');
        $product = $this->recipe($admin, 'Pan para venta', $ingredient);
        $this->mockAfip(500.0);

        $this->actingAs($admin)->post(route('sales.store'), $this->salePayload($product, 2))
            ->assertRedirect(route('sales.index'));

        $saleDetail = SaleDetail::firstOrFail();
        $version = $product->recipeVersions()->firstOrFail();

        $this->assertSame($version->id, $saleDetail->recipe_version_id);
        $this->assertSame(840, (int) $ingredient->fresh()->stock);
        $this->assertDatabaseHas('sale_recipe_consumptions', [
            'sale_detail_id' => $saleDetail->id,
            'ingredient_product_id' => $ingredient->id,
            'quantity' => '160.0000',
        ]);
    }

    public function test_sale_explodes_intermediate_recipe_to_base_ingredients(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($admin);
        $flour = $this->ingredient('Harina para intermedio');
        $this->actingAs($admin);

        $menuRecipeService = app(MenuRecipeService::class);
        $intermediate = $menuRecipeService->create([
            'name' => 'Medallón intermedio',
            'price' => 0,
            'category' => 'production_formula',
            'valid_from' => now()->toDateString(),
            'items' => [[
                'child_product_id' => $flour->id,
                'minimum_quantity' => 0,
                'maximum_quantity' => 10,
            ]],
        ]);
        $product = $menuRecipeService->create([
            'name' => 'Hamburguesa con medallón',
            'price' => 250,
            'category' => 'burger',
            'valid_from' => now()->toDateString(),
            'items' => [[
                'child_product_id' => $intermediate->id,
                'minimum_quantity' => 0,
                'maximum_quantity' => 2,
            ]],
        ]);
        $this->mockAfip(500.0);

        $this->post(route('sales.store'), $this->salePayload($product, 2))
            ->assertRedirect(route('sales.index'));

        $saleDetail = SaleDetail::firstOrFail();
        $this->assertSame(960, (int) $flour->fresh()->stock);
        $this->assertSame($product->recipeVersions()->value('id'), $saleDetail->recipe_version_id);
        $this->assertDatabaseHas('sale_recipe_consumptions', [
            'sale_detail_id' => $saleDetail->id,
            'ingredient_product_id' => $flour->id,
            'quantity' => '40.0000',
        ]);
    }

    public function test_combo_sale_consumes_each_component(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($admin);
        $bread = $this->ingredient('Pan para combo');
        $cheese = $this->ingredient('Queso para combo');
        $this->actingAs($admin);
        $product = app(MenuRecipeService::class)->create([
            'name' => 'Combo de prueba',
            'price' => 300,
            'category' => 'combo',
            'valid_from' => now()->toDateString(),
            'items' => [
                ['child_product_id' => $bread->id, 'minimum_quantity' => 1, 'maximum_quantity' => 2],
                ['child_product_id' => $cheese->id, 'minimum_quantity' => 1, 'maximum_quantity' => 1],
            ],
        ]);
        $this->mockAfip(300.0);

        $this->post(route('sales.store'), $this->salePayload($product, 1))
            ->assertRedirect(route('sales.index'));

        $this->assertSame(998, (int) $bread->fresh()->stock);
        $this->assertSame(999, (int) $cheese->fresh()->stock);
        $this->assertDatabaseCount('sale_recipe_consumptions', 2);
    }

    public function test_intermediate_recipe_cannot_be_sold_as_a_menu_item(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->ingredient('Harina de preparación');
        $this->actingAs($admin);
        $intermediate = app(MenuRecipeService::class)->create([
            'name' => 'Preparación no comercial',
            'price' => 0,
            'category' => 'production_formula',
            'valid_from' => now()->toDateString(),
            'items' => [[
                'child_product_id' => $ingredient->id,
                'minimum_quantity' => 0,
                'maximum_quantity' => 10,
            ]],
        ]);
        $this->mock(AfipService::class);

        $this->from(route('sales.index'))
            ->post(route('sales.store'), $this->salePayload($intermediate, 1))
            ->assertSessionHasErrors('product_id');

        $this->assertDatabaseCount('sales', 0);
        $this->assertSame(1000, (int) $ingredient->fresh()->stock);
    }

    public function test_insufficient_recipe_stock_rolls_back_sale_and_stock_changes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($admin);
        $ingredient = $this->ingredient('Harina insuficiente', 100);
        $product = $this->recipe($admin, 'Pan sin stock', $ingredient);
        $this->mock(AfipService::class);

        $this->actingAs($admin)->post(route('sales.store'), $this->salePayload($product, 2))
            ->assertRedirect();

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_details', 0);
        $this->assertDatabaseCount('sale_recipe_consumptions', 0);
        $this->assertSame(100, (int) $ingredient->fresh()->stock);
    }

    public function test_individual_sale_with_insufficient_stock_rolls_back_sale_and_inventory_changes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($admin);
        $product = Product::create([
            'name' => 'Producto individual sin stock suficiente',
            'price' => 120,
            'stock' => 1,
            'cost' => 50,
            'type' => 'single',
            'category' => 'other',
        ]);
        $this->mock(AfipService::class, function ($mock): void {
            $mock->shouldNotReceive('getLastVoucher');
            $mock->shouldNotReceive('requestCAE');
        });

        $this->actingAs($admin)
            ->from(route('sales.create'))
            ->post(route('sales.store'), [
                'product_id' => [$product->id],
                'quantity' => [2],
                'payment_method' => 'debit_card',
            ])
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'Stock insuficiente'));

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_details', 0);
        $this->assertDatabaseCount('inventory_lots', 0);
        $this->assertDatabaseCount('inventory_lot_movements', 0);
        $this->assertDatabaseCount('cash_transactions', 0);
        $this->assertSame(1, (int) $product->fresh()->stock);
    }

    public function test_sale_cancellation_restores_consumption_even_after_recipe_changes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($admin);
        $flour = $this->ingredient('Harina histórica');
        $milk = $this->ingredient('Leche nueva');
        $product = $this->recipe($admin, 'Pan histórico', $flour);
        $this->mockAfip(250.0);

        $this->actingAs($admin)->post(route('sales.store'), $this->salePayload($product, 1))
            ->assertRedirect(route('sales.index'));
        $sale = Sale::firstOrFail();
        $soldVersionId = SaleDetail::firstOrFail()->recipe_version_id;

        $this->actingAs($admin)->put(route('product.updateMenu', $product->id), [
            'name' => 'Pan histórico',
            'price' => 250,
            'category' => 'extra',
            'valid_from' => now()->toDateString(),
            'items' => [[
                'child_product_id' => $milk->id,
                'minimum_quantity' => 0,
                'maximum_quantity' => 20,
            ]],
        ])->assertRedirect(route('product.indexMenu', ['category' => 'extra']));

        $this->assertNotSame($soldVersionId, $product->recipeVersions()->whereNull('effective_until')->value('id'));

        $this->actingAs($admin)->delete(route('sales.destroy', $sale->id))
            ->assertRedirect(route('sales.index'));

        $this->assertSame(1000, (int) $flour->fresh()->stock);
        $this->assertSame(1000, (int) $milk->fresh()->stock);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_recipe_consumptions', 0);
    }

    public function test_inactive_menu_product_is_rejected_by_sale_endpoint(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->ingredient('Harina de producto inactivo');
        $product = $this->recipe($admin, 'Pan inactivo', $ingredient);
        $product->update(['is_active' => false]);
        $this->mock(AfipService::class);

        $this->actingAs($admin)->from(route('sales.index'))
            ->post(route('sales.store'), $this->salePayload($product, 1))
            ->assertSessionHasErrors('product_id.0');

        $this->assertDatabaseCount('sales', 0);
        $this->assertSame(1000, (int) $ingredient->fresh()->stock);
    }

    public function test_menu_product_without_a_current_recipe_is_not_saleable(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($admin);
        $product = Product::create([
            'name' => 'Producto de menú sin receta',
            'type' => 'single',
            'category' => 'burger',
            'price' => 250,
            'stock' => 0,
        ]);
        $this->mock(AfipService::class);

        $this->actingAs($admin)->post(route('sales.store'), $this->salePayload($product, 1))
            ->assertRedirect();

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_details', 0);
    }

    private function ingredient(string $name, int $stock = 1000): Product
    {
        return Product::create([
            'name' => $name,
            'type' => 'supply',
            'stock' => $stock,
            'cost' => 2.5,
        ]);
    }

    private function recipe(User $admin, string $name, Product $ingredient): Product
    {
        $this->actingAs($admin)->post(route('product.storeMenu'), [
            'name' => $name,
            'price' => 250,
            'category' => 'extra',
            'valid_from' => now()->toDateString(),
            'items' => [[
                'child_product_id' => $ingredient->id,
                'minimum_quantity' => 0,
                'maximum_quantity' => 80,
            ]],
        ])->assertRedirect(route('product.indexMenu', ['category' => 'extra']));

        return Product::where('name', $name)->firstOrFail();
    }

    private function salePayload(Product $product, int $quantity): array
    {
        return [
            'product_id' => [$product->id],
            'quantity' => [$quantity],
            'payment_method' => 'debit_card',
        ];
    }

    private function mockAfip(float $total): void
    {
        $this->mock(AfipService::class, function ($mock) use ($total): void {
            $mock->shouldReceive('getLastVoucher')->once()->with(1, 11)->andReturn(0);
            $mock->shouldReceive('requestCAE')
                ->once()
                ->withArgs(fn (array $data) => round((float) $data['total'], 2) === $total)
                ->andReturn((object) ['Resultado' => 'R']);
        });
    }
}