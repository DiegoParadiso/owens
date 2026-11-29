<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\User;
use App\Services\AfipService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MenuRecipeWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_cannot_open_recipe_catalog(): void
    {
        $cashier = User::factory()->create(['role' => 'cajero']);

        $this->actingAs($cashier)
            ->get(route('product.indexMenu'))
            ->assertForbidden();
    }

    public function test_encargado_can_open_recipe_catalog(): void
    {
        $manager = User::factory()->create(['role' => 'encargado']);

        $this->actingAs($manager)
            ->get(route('product.indexMenu'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Menu/Index')
                ->has('products.data')
                ->has('supplies'));
    }

    public function test_menu_store_persists_versioned_recipe_and_calculates_cost(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->ingredient('Harina de prueba');

        $response = $this->actingAs($admin)->post(route('product.storeMenu'), $this->recipePayload(
            'Pan de prueba',
            $ingredient,
            ['minimum_quantity' => 70, 'maximum_quantity' => 80]
        ));

        $response->assertRedirect(route('product.indexMenu', ['category' => 'extra']));

        $product = Product::where('name', 'Pan de prueba')->firstOrFail();
        $version = $product->recipeVersions()->with('components')->firstOrFail();

        $this->assertSame(1, $version->version_number);
        $this->assertSame(now()->toDateString(), $version->effective_from->toDateString());
        $this->assertSame(200.0, (float) $product->fresh()->cost);
        $this->assertSame('70.0000', $version->components->first()->minimum_quantity);
        $this->assertSame('80.0000', $version->components->first()->maximum_quantity);
        $this->assertDatabaseHas('product_components', [
            'parent_product_id' => $product->id,
            'child_product_id' => $ingredient->id,
            'quantity' => '80.0000',
        ]);
    }

    public function test_recipe_edit_publishes_a_new_version_and_preserves_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->ingredient('Harina de versión');
        $product = $this->publishRecipe($admin, $this->recipePayload('Pan versión', $ingredient));

        $this->actingAs($admin)->put(route('product.updateMenu', $product->id), $this->recipePayload(
            'Pan versión',
            $ingredient,
            ['price' => 300, 'minimum_quantity' => 2, 'maximum_quantity' => 90]
        ))->assertRedirect(route('product.indexMenu', ['category' => 'extra']));

        $versions = $product->recipeVersions()->orderBy('version_number')->with('components')->get();

        $this->assertCount(2, $versions);
        $this->assertSame(now()->toDateString(), $versions[0]->effective_until->toDateString());
        $this->assertNull($versions[1]->effective_until);
        $this->assertSame('80.0000', $versions[0]->components->first()->maximum_quantity);
        $this->assertSame('90.0000', $versions[1]->components->first()->maximum_quantity);
        $this->assertSame(225.0, (float) $product->fresh()->cost);
    }

    public function test_ingredient_cost_changes_recalculate_dependent_recipe_costs(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->ingredient('Harina para costo teórico');
        $product = $this->publishRecipe($admin, $this->recipePayload('Pan con costo teórico', $ingredient));

        $this->assertSame(200.0, (float) $product->fresh()->cost);

        app(StockService::class)->updateStockAndCost($ingredient, 100, 300);

        $this->assertSame(2.55, (float) $ingredient->fresh()->cost);
        $this->assertSame(204.0, (float) $product->fresh()->cost);
    }

    public function test_recipe_rejects_empty_components_and_invalid_quantity_ranges(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->ingredient('Harina con rango inválido');

        $this->actingAs($admin)->from(route('product.indexMenu'))->post(route('product.storeMenu'), $this->recipePayload(
            'Receta inválida',
            $ingredient,
            ['minimum_quantity' => 9, 'maximum_quantity' => 8]
        ))->assertSessionHasErrors('items.0.minimum_quantity');

        $this->assertDatabaseMissing('products', ['name' => 'Receta inválida']);
    }

    public function test_recipe_requires_components_and_rejects_duplicate_ingredients(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->ingredient('Harina de ingredientes únicos');

        $emptyRecipe = $this->recipePayload('Receta vacía', $ingredient);
        $emptyRecipe['items'] = [];
        $this->actingAs($admin)->from(route('product.indexMenu'))
            ->post(route('product.storeMenu'), $emptyRecipe)
            ->assertSessionHasErrors('items');

        $duplicateRecipe = $this->recipePayload('Receta duplicada', $ingredient);
        $duplicateRecipe['items'][] = $duplicateRecipe['items'][0];
        $this->actingAs($admin)->from(route('product.indexMenu'))
            ->post(route('product.storeMenu'), $duplicateRecipe)
            ->assertSessionHasErrors('items.1.child_product_id');

        $this->assertDatabaseMissing('products', ['name' => 'Receta vacía']);
        $this->assertDatabaseMissing('products', ['name' => 'Receta duplicada']);
    }

    public function test_intermediate_without_recipe_cannot_be_used_as_component(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $intermediate = Product::create([
            'name' => 'Intermedio sin receta',
            'type' => 'single',
            'category' => 'production_formula',
            'price' => 0,
            'stock' => 0,
        ]);

        $this->actingAs($admin)->from(route('product.indexMenu'))
            ->post(route('product.storeMenu'), $this->recipePayload('Plato sin subreceta', $intermediate, [
                'category' => 'burger',
            ]))
            ->assertSessionHasErrors('items');

        $this->assertDatabaseMissing('products', ['name' => 'Plato sin subreceta']);
    }

    public function test_intermediate_recipe_can_be_created_without_a_sale_price(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->ingredient('Harina de intermedio sin precio');
        $payload = $this->recipePayload('Medallón sin precio', $ingredient, [
            'category' => 'production_formula',
        ]);
        unset($payload['price']);

        $this->actingAs($admin)->post(route('product.storeMenu'), $payload)
            ->assertRedirect(route('product.indexMenu', ['category' => 'production_formula']));

        $this->assertSame(0.0, (float) Product::where('name', 'Medallón sin precio')->firstOrFail()->price);
    }

    public function test_recipe_rejects_circular_dependencies(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $flour = $this->ingredient('Harina cíclica');
        $burger = $this->publishRecipe($admin, $this->recipePayload('Hamburguesa circular', $flour, [
            'category' => 'burger',
        ]));
        $combo = $this->publishRecipe($admin, $this->recipePayload('Combo circular', $burger, [
            'category' => 'combo',
        ]));

        $this->actingAs($admin)->from(route('product.indexMenu', ['category' => 'burger']))
            ->put(route('product.updateMenu', $burger->id), $this->recipePayload('Hamburguesa circular', $combo, [
                'category' => 'burger',
            ]))
            ->assertSessionHasErrors('items');

        $this->assertDatabaseCount('product_recipe_versions', 2);
        $this->assertNull($burger->recipeVersions()->firstOrFail()->fresh()->effective_until);
    }

    public function test_menu_deactivation_is_logical_and_preserves_recipe_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->ingredient('Leche para postre');
        $product = $this->publishRecipe($admin, $this->recipePayload('Postre para baja', $ingredient));

        $this->actingAs($admin)->delete(route('product.destroyMenu', $product->id))
            ->assertRedirect(route('product.indexMenu', ['category' => 'extra']));

        $this->assertDatabaseHas('products', ['id' => $product->id, 'is_active' => false]);
        $this->assertSame(
            now()->toDateString(),
            $product->recipeVersions()->firstOrFail()->effective_until->toDateString()
        );
    }

    public function test_product_required_by_an_active_combo_cannot_be_deactivated(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->ingredient('Papas para combo');
        $extra = $this->publishRecipe($admin, $this->recipePayload('Papas de combo', $ingredient, [
            'category' => 'extra',
        ]));
        $this->publishRecipe($admin, $this->recipePayload('Combo protegido', $extra, [
            'category' => 'combo',
        ]));

        $this->actingAs($admin)->from(route('product.indexMenu', ['category' => 'extra']))
            ->delete(route('product.destroyMenu', $extra->id))
            ->assertSessionHasErrors('product');

        $this->assertDatabaseHas('products', ['id' => $extra->id, 'is_active' => true]);
    }

    public function test_sale_consumes_recipe_stock_and_records_the_recipe_version(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($admin);
        $ingredient = $this->ingredient('Harina para venta');
        $product = $this->publishRecipe($admin, $this->recipePayload('Pan para venta', $ingredient));
        $this->mockAfip(500.0);

        $response = $this->actingAs($admin)->post(route('sales.store'), [
            'product_id' => [$product->id],
            'quantity' => [2],
            'payment_method' => 'debit_card',
        ]);

        $response->assertRedirect(route('sales.index'));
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

    public function test_insufficient_recipe_stock_rolls_back_sale_and_consumption(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($admin);
        $ingredient = $this->ingredient('Harina con stock insuficiente');
        $ingredient->update(['stock' => 100]);
        $product = $this->publishRecipe($admin, $this->recipePayload('Pan sin stock', $ingredient));

        $response = $this->actingAs($admin)->post(route('sales.store'), [
            'product_id' => [$product->id],
            'quantity' => [2],
            'payment_method' => 'debit_card',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_details', 0);
        $this->assertDatabaseCount('sale_recipe_consumptions', 0);
        $this->assertSame(100, (int) $ingredient->fresh()->stock);
    }

    public function test_sale_cancellation_restores_the_original_recipe_consumption(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($admin);
        $flour = $this->ingredient('Harina para restaurar');
        $milk = $this->ingredient('Leche para nueva versión');
        $product = $this->publishRecipe($admin, $this->recipePayload('Pan para restaurar', $flour));
        $this->mockAfip(250.0);

        $this->actingAs($admin)->post(route('sales.store'), [
            'product_id' => [$product->id],
            'quantity' => [1],
            'payment_method' => 'debit_card',
        ])->assertRedirect(route('sales.index'));

        $sale = Sale::firstOrFail();
        $this->actingAs($admin)->put(route('product.updateMenu', $product->id), $this->recipePayload(
            'Pan para restaurar',
            $milk,
            ['minimum_quantity' => 0, 'maximum_quantity' => 20]
        ))->assertRedirect(route('product.indexMenu', ['category' => 'extra']));

        $this->actingAs($admin)->delete(route('sales.destroy', $sale->id))
            ->assertRedirect(route('sales.index'));

        $this->assertSame(1000, (int) $flour->fresh()->stock);
        $this->assertSame(1000, (int) $milk->fresh()->stock);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_recipe_consumptions', 0);
    }

    public function test_inactive_menu_product_cannot_be_sold(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->ingredient('Insumo de ítem inactivo');
        $product = $this->publishRecipe($admin, $this->recipePayload('Pan inactivo', $ingredient));
        $product->update(['is_active' => false]);

        $this->actingAs($admin)->from(route('sales.index'))->post(route('sales.store'), [
            'product_id' => [$product->id],
            'quantity' => [1],
            'payment_method' => 'debit_card',
        ])->assertSessionHasErrors('product_id.0');

        $this->assertDatabaseCount('sales', 0);
        $this->assertSame(1000, (int) $ingredient->fresh()->stock);
    }

    private function ingredient(string $name): Product
    {
        return Product::create([
            'name' => $name,
            'type' => 'supply',
            'stock' => 1000,
            'cost' => 2.5,
        ]);
    }

    private function recipePayload(string $name, Product $ingredient, array $overrides = []): array
    {
        return array_merge([
            'name' => $name,
            'price' => 250,
            'category' => 'extra',
            'valid_from' => now()->toDateString(),
            'items' => [[
                'child_product_id' => $ingredient->id,
                'minimum_quantity' => 0,
                'maximum_quantity' => 80,
            ]],
        ], $overrides, isset($overrides['minimum_quantity']) || isset($overrides['maximum_quantity']) ? [
            'items' => [[
                'child_product_id' => $ingredient->id,
                'minimum_quantity' => $overrides['minimum_quantity'] ?? 0,
                'maximum_quantity' => $overrides['maximum_quantity'] ?? 80,
            ]],
        ] : []);
    }

    private function publishRecipe(User $admin, array $payload): Product
    {
        $this->actingAs($admin)->post(route('product.storeMenu'), $payload)
            ->assertRedirect(route('product.indexMenu', ['category' => $payload['category']]));

        return Product::where('name', $payload['name'])->firstOrFail();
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