<?php

namespace Tests\Feature;

use App\Models\InventoryLot;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\Purchase;
use App\Models\User;
use App\Services\AfipService;
use App\Services\MenuRecipeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductionFefoWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_uses_the_selected_manufacturing_datetime_for_expiration_and_persistence(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = $this->createIngredient('Insumo para fecha de elaboración', 4);
        $ingredientLot = $this->createLot($ingredient, 4, now()->addDays(10)->toDateString(), 2.00);
        $manufacturedAt = \Carbon\CarbonImmutable::instance(now())->subDay()->setTime(15, 45);
        $ingredientLot->forceFill([
            'created_at' => $manufacturedAt->copy()->subDay(),
            'updated_at' => $manufacturedAt->copy()->subDay(),
        ])->save();
        $product = $this->createRecipe($ingredient, shelfLife: 4);
        $product->recipeVersions()->update(['effective_from' => $manufacturedAt->toDateString()]);
        $manufacturedAtInput = $manufacturedAt->format('Y-m-d\\TH:i');

        $plan = $this->getJson(route('production.requirements', [
            'product_id' => $product->id,
            'quantity' => 1,
            'manufactured_at' => $manufacturedAtInput,
        ]))->assertOk()->assertJsonPath('manufactured_at', $manufacturedAtInput)
            ->assertJsonPath('expiration_date', $manufacturedAt->addDays(4)->toDateString())
            ->json();

        $consumedLots = collect($plan['requirements'])->flatMap(fn ($requirement) => collect($requirement['allocations'])->map(fn ($allocation) => [
            'product_id' => $requirement['product_id'],
            'inventory_lot_id' => $allocation['inventory_lot_id'],
            'quantity' => $allocation['quantity'],
        ]))->values()->all();

        $this->post(route('production.store'), [
            'product_id' => $product->id,
            'quantity' => 1,
            'manufactured_at' => $manufacturedAtInput,
            'consumed_lots' => $consumedLots,
        ])->assertRedirect(route('production.index'));

        $batch = ProductionBatch::with('lot')->firstOrFail();
        $this->assertSame($manufacturedAt->format('Y-m-d H:i'), $batch->manufactured_at->format('Y-m-d H:i'));
        $this->assertSame($manufacturedAt->addDays(4)->toDateString(), $batch->expiration_date->toDateString());
        $this->assertSame('datetime', Schema::getColumnType('production_batches', 'manufactured_at'));
        $this->assertDatabaseHas('production_batches', [
            'id' => $batch->id,
            'manufactured_at' => $manufacturedAt->format('Y-m-d H:i:s'),
        ]);
        $this->assertSame($manufacturedAt->toDateString(), $batch->lot->manufactured_at->toDateString());
    }

    public function test_production_requirements_reject_an_invalid_manufacturing_datetime(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->createIngredient('Insumo fecha inválida', 4);
        $product = $this->createRecipe($ingredient, shelfLife: 4);

        $this->actingAs($user)->getJson(route('production.requirements', [
            'product_id' => $product->id,
            'quantity' => 1,
            'manufactured_at' => 'fecha-invalida',
        ]))->assertUnprocessable()->assertJsonValidationErrors('manufactured_at');

        $this->assertDatabaseCount('production_batches', 0);
        $this->assertDatabaseCount('inventory_lot_movements', 0);
    }

    public function test_production_requirements_reject_a_future_manufacturing_datetime(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $ingredient = $this->createIngredient('Insumo fecha futura', 4);
        $product = $this->createRecipe($ingredient, shelfLife: 4);

        $this->actingAs($user)->getJson(route('production.requirements', [
            'product_id' => $product->id,
            'quantity' => 1,
            'manufactured_at' => now()->addHours(2)->format('Y-m-d\\TH:i'),
        ]))->assertUnprocessable()->assertJsonValidationErrors('manufactured_at');

        $this->from(route('production.index'))->post(route('production.store'), [
            'product_id' => $product->id,
            'quantity' => 1,
            'manufactured_at' => now()->addHours(2)->format('Y-m-d\\TH:i'),
            'actual_quantity' => 1,
            'consumed_lots' => [],
        ])->assertSessionHasErrors('manufactured_at');

        $this->assertDatabaseCount('production_batches', 0);
        $this->assertDatabaseCount('inventory_lot_movements', 0);
    }

    public function test_production_requirements_accept_selected_quantities_within_bom_ranges_and_optional_zero(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $requiredIngredient = $this->createIngredient('Insumo de rango variable', 20);
        $optionalIngredient = $this->createIngredient('Insumo opcional', 20);
        $this->createLot($requiredIngredient, 20, now()->addDays(5)->toDateString(), 1.00);
        $this->createLot($optionalIngredient, 20, now()->addDays(5)->toDateString(), 1.00);
        $product = app(MenuRecipeService::class)->create([
            'name' => 'Tanda BOM variable',
            'price' => 0,
            'category' => 'production_formula',
            'valid_from' => now()->toDateString(),
            'shelf_life_days' => 4,
            'items' => [
                ['child_product_id' => $requiredIngredient->id, 'minimum_quantity' => 2, 'maximum_quantity' => 4],
                ['child_product_id' => $optionalIngredient->id, 'minimum_quantity' => 0, 'maximum_quantity' => 3],
            ],
        ]);

        $response = $this->getJson(route('production.requirements', [
            'product_id' => $product->id,
            'quantity' => 2,
            'ingredient_quantities' => [
                $requiredIngredient->id => 6,
                $optionalIngredient->id => 0,
            ],
        ]))->assertOk();

        $requirements = collect($response->json('requirements'))->keyBy('product_id');
        $this->assertSame(6, $requirements[$requiredIngredient->id]['required_quantity']);
        $this->assertSame(4, $requirements[$requiredIngredient->id]['minimum_quantity']);
        $this->assertSame(8, $requirements[$requiredIngredient->id]['maximum_quantity']);
        $this->assertSame(0, $requirements[$optionalIngredient->id]['required_quantity']);
        $this->assertSame(0, $requirements[$optionalIngredient->id]['minimum_quantity']);
        $this->assertSame(6, $requirements[$optionalIngredient->id]['maximum_quantity']);
    }

    public function test_production_requirements_aggregate_variable_ranges_through_nested_recipes(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $requiredIngredient = $this->createIngredient('Insumo de subreceta', 20);
        $optionalIngredient = $this->createIngredient('Opcional de subreceta', 20);
        $this->createLot($requiredIngredient, 20, now()->addDays(5)->toDateString(), 1.00);
        $intermediate = app(MenuRecipeService::class)->create([
            'name' => 'Subreceta variable',
            'price' => 0,
            'category' => 'production_formula',
            'valid_from' => now()->toDateString(),
            'items' => [
                ['child_product_id' => $requiredIngredient->id, 'minimum_quantity' => 2, 'maximum_quantity' => 4],
                ['child_product_id' => $optionalIngredient->id, 'minimum_quantity' => 0, 'maximum_quantity' => 1],
            ],
        ]);
        $product = app(MenuRecipeService::class)->create([
            'name' => 'Producto con subreceta variable',
            'price' => 0,
            'category' => 'production_formula',
            'valid_from' => now()->toDateString(),
            'shelf_life_days' => 4,
            'items' => [[
                'child_product_id' => $intermediate->id,
                'minimum_quantity' => 1,
                'maximum_quantity' => 2,
            ]],
        ]);

        $response = $this->getJson(route('production.requirements', [
            'product_id' => $product->id,
            'quantity' => 2,
            'ingredient_quantities' => [
                $requiredIngredient->id => 10,
                $optionalIngredient->id => 0,
            ],
        ]))->assertOk();

        $requirements = collect($response->json('requirements'))->keyBy('product_id');
        $this->assertSame(10, $requirements[$requiredIngredient->id]['required_quantity']);
        $this->assertSame(4, $requirements[$requiredIngredient->id]['minimum_quantity']);
        $this->assertSame(16, $requirements[$requiredIngredient->id]['maximum_quantity']);
        $this->assertSame(0, $requirements[$optionalIngredient->id]['required_quantity']);
        $this->assertSame(0, $requirements[$optionalIngredient->id]['minimum_quantity']);
        $this->assertSame(4, $requirements[$optionalIngredient->id]['maximum_quantity']);
    }

    public function test_production_consumes_the_selected_bom_amount_and_skips_an_omitted_optional_component(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $requiredIngredient = $this->createIngredient('Insumo elegido en producción', 20);
        $optionalIngredient = $this->createIngredient('Insumo opcional no usado', 20);
        $requiredLot = $this->createLot($requiredIngredient, 20, now()->addDays(5)->toDateString(), 2.00);
        $this->createLot($optionalIngredient, 20, now()->addDays(5)->toDateString(), 3.00);
        $product = app(MenuRecipeService::class)->create([
            'name' => 'Producción con insumo opcional',
            'price' => 0,
            'category' => 'production_formula',
            'valid_from' => now()->toDateString(),
            'shelf_life_days' => 4,
            'items' => [
                ['child_product_id' => $requiredIngredient->id, 'minimum_quantity' => 2, 'maximum_quantity' => 4],
                ['child_product_id' => $optionalIngredient->id, 'minimum_quantity' => 0, 'maximum_quantity' => 3],
            ],
        ]);

        $this->from(route('production.index'))->post(route('production.store'), [
            'product_id' => $product->id,
            'quantity' => 2,
            'ingredient_quantities' => [
                $requiredIngredient->id => 6,
                $optionalIngredient->id => 0,
            ],
            'consumed_lots' => [[
                'product_id' => $requiredIngredient->id,
                'inventory_lot_id' => $requiredLot->id,
                'quantity' => 6,
            ]],
        ])->assertRedirect(route('production.index'))->assertSessionDoesntHaveErrors();

        $batch = ProductionBatch::firstOrFail();
        $this->assertDatabaseCount('production_batch_consumptions', 1);
        $this->assertDatabaseHas('production_batch_consumptions', [
            'production_batch_id' => $batch->id,
            'inventory_lot_id' => $requiredLot->id,
            'quantity' => 6,
        ]);
        $this->assertSame(14, (int) $requiredIngredient->fresh()->stock);
        $this->assertSame(20, (int) $optionalIngredient->fresh()->stock);
        $this->assertSame(6.0, (float) $batch->fresh()->unit_cost);
    }

    public function test_production_rejects_a_selected_ingredient_quantity_outside_the_bom_range_without_mutations(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = $this->createIngredient('Insumo fuera de rango BOM', 20);
        $lot = $this->createLot($ingredient, 20, now()->addDays(5)->toDateString(), 2.00);
        $product = $this->createRecipe($ingredient, shelfLife: 4);

        $this->from(route('production.index'))->post(route('production.store'), [
            'product_id' => $product->id,
            'quantity' => 2,
            'ingredient_quantities' => [$ingredient->id => 3],
            'consumed_lots' => [[
                'product_id' => $ingredient->id,
                'inventory_lot_id' => $lot->id,
                'quantity' => 3,
            ]],
        ])->assertRedirect(route('production.index'))->assertSessionHasErrors('product_id');

        $this->assertDatabaseCount('production_batches', 0);
        $this->assertDatabaseCount('inventory_lot_movements', 0);
        $this->assertSame(20, (int) $ingredient->fresh()->stock);
        $this->assertSame(20, (int) $lot->fresh()->remaining_quantity);
    }

    public function test_production_uses_fefo_allocations_and_creates_a_traced_output_lot(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = $this->createIngredient('Harina para producción', 10);
        $firstLot = $this->createLot($ingredient, 2, now()->addDays(1)->toDateString(), 1.00);
        $secondLot = $this->createLot($ingredient, 4, now()->addDays(5)->toDateString(), 2.00);
        $lotWithoutDate = $this->createLot($ingredient, 4, null, 3.00);
        $product = $this->createRecipe($ingredient, shelfLife: 4);

        $plan = $this->getJson(route('production.requirements', [
            'product_id' => $product->id,
            'quantity' => 1,
        ]))->assertOk()->json();

        $this->assertSame($firstLot->id, $plan['requirements'][0]['allocations'][0]['inventory_lot_id']);
        $this->assertSame($secondLot->id, $plan['requirements'][0]['allocations'][1]['inventory_lot_id']);
        $this->assertCount(2, $plan['requirements'][0]['allocations']);

        $consumedLots = collect($plan['requirements'])->flatMap(fn ($requirement) => collect($requirement['allocations'])->map(fn ($allocation) => [
            'product_id' => $requirement['product_id'],
            'inventory_lot_id' => $allocation['inventory_lot_id'],
            'quantity' => $allocation['quantity'],
        ]))->values()->all();

        $this->post(route('production.store'), [
            'product_id' => $product->id,
            'quantity' => 1,
            'consumed_lots' => $consumedLots,
        ])->assertRedirect(route('production.index'));

        $batch = ProductionBatch::with('lot')->firstOrFail();
        $this->assertSame(now()->addDays(4)->toDateString(), $batch->expiration_date->toDateString());
        $this->assertSame(1, (int) $product->fresh()->stock);
        $this->assertSame(6.0, (float) $batch->unit_cost);
        $this->assertSame(0, (int) $firstLot->fresh()->remaining_quantity);
        $this->assertSame(2, (int) $secondLot->fresh()->remaining_quantity);
        $this->assertSame(4, (int) $lotWithoutDate->fresh()->remaining_quantity);
        $this->assertSame(1, (int) $batch->lot->remaining_quantity);
        $this->assertDatabaseHas('production_batch_consumptions', [
            'production_batch_id' => $batch->id,
            'inventory_lot_id' => $firstLot->id,
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('production_batch_consumptions', [
            'production_batch_id' => $batch->id,
            'inventory_lot_id' => $secondLot->id,
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $ingredient->id,
            'inventory_lot_id' => $firstLot->id,
            'movement_type' => 'production_use',
            'quantity_delta' => -2,
            'reference_type' => 'production_batch',
            'reference_id' => $batch->id,
        ]);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'inventory_lot_id' => $batch->lot->id,
            'movement_type' => 'production',
            'quantity_delta' => 1,
            'reference_type' => 'production_batch',
            'reference_id' => $batch->id,
        ]);
    }

    public function test_production_records_actual_yield_and_values_consumed_ingredients_over_the_actual_output(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = $this->createIngredient('Insumo para rendimiento', 8);
        $ingredientLot = $this->createLot($ingredient, 8, now()->addDays(5)->toDateString(), 2.00);
        $product = $this->createRecipe($ingredient, shelfLife: 4);

        $this->post(route('production.store'), [
            'product_id' => $product->id,
            'quantity' => 2,
            'actual_quantity' => 1,
            'consumed_lots' => [[
                'product_id' => $ingredient->id,
                'inventory_lot_id' => $ingredientLot->id,
                'quantity' => 8,
            ]],
        ])->assertRedirect(route('production.index'));

        $batch = ProductionBatch::with('lot')->firstOrFail();
        $this->assertSame(2, (int) $batch->planned_quantity);
        $this->assertSame(1, (int) $batch->quantity);
        $this->assertSame(1, $batch->yieldLossQuantity());
        $this->assertSame(16.0, (float) $batch->unit_cost);
        $this->assertSame(1, (int) $product->fresh()->stock);
        $this->assertSame(1, (int) $batch->lot->received_quantity);
        $this->assertSame(1, (int) $batch->lot->remaining_quantity);
        $this->assertSame(8, (int) $ingredientLot->fresh()->received_quantity);
        $this->assertSame(0, (int) $ingredientLot->fresh()->remaining_quantity);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'inventory_lot_id' => $batch->lot->id,
            'movement_type' => 'production',
            'quantity_delta' => 1,
            'unit_cost' => 16,
            'value_delta' => 16,
        ]);
    }

    public function test_production_records_zero_yield_and_consumes_the_planned_ingredients_without_creating_output_stock(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = $this->createIngredient('Insumo para tanda sin rendimiento', 8);
        $ingredientLot = $this->createLot($ingredient, 8, now()->addDays(5)->toDateString(), 2.00);
        $product = $this->createRecipe($ingredient, shelfLife: 4);
        $product->update(['stock' => 3]);
        $this->createLot($product, 3, now()->addDays(4)->toDateString(), 10.00);

        $this->from(route('production.index'))->post(route('production.store'), [
            'product_id' => $product->id,
            'quantity' => 2,
            'actual_quantity' => 0,
            'consumed_lots' => [[
                'product_id' => $ingredient->id,
                'inventory_lot_id' => $ingredientLot->id,
                'quantity' => 8,
            ]],
        ])->assertRedirect(route('production.index'))->assertSessionDoesntHaveErrors('actual_quantity');

        $batch = ProductionBatch::with('lot')->firstOrFail();
        $this->assertSame(2, (int) $batch->planned_quantity);
        $this->assertSame(0, (int) $batch->quantity);
        $this->assertSame(2, $batch->yieldLossQuantity());
        $this->assertSame(0.0, (float) $batch->unit_cost);
        $this->assertNull($batch->lot);
        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertSame(0, (int) $ingredient->fresh()->stock);
        $this->assertSame(0, (int) $ingredientLot->fresh()->remaining_quantity);
        $this->assertDatabaseHas('production_batch_consumptions', [
            'production_batch_id' => $batch->id,
            'inventory_lot_id' => $ingredientLot->id,
            'quantity' => 8,
        ]);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $ingredient->id,
            'inventory_lot_id' => $ingredientLot->id,
            'movement_type' => 'production_use',
            'quantity_delta' => -8,
            'value_delta' => -16,
            'reference_type' => 'production_batch',
            'reference_id' => $batch->id,
        ]);
        $this->assertDatabaseMissing('inventory_lot_movements', [
            'product_id' => $product->id,
            'movement_type' => 'production',
            'reference_type' => 'production_batch',
            'reference_id' => $batch->id,
        ]);
        $this->assertDatabaseMissing('inventory_lots', [
            'product_id' => $product->id,
            'production_batch_id' => $batch->id,
        ]);
    }

    public function test_production_rejects_yield_greater_than_plan_without_mutating_stock(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = $this->createIngredient('Insumo para validar rendimiento', 8);
        $ingredientLot = $this->createLot($ingredient, 8, now()->addDays(5)->toDateString(), 2.00);
        $product = $this->createRecipe($ingredient, shelfLife: 4);

        foreach ([-1, 1.5, 3] as $actualQuantity) {
            $this->from(route('production.index'))->post(route('production.store'), [
                'product_id' => $product->id,
                'quantity' => 2,
                'actual_quantity' => $actualQuantity,
                'consumed_lots' => [[
                    'product_id' => $ingredient->id,
                    'inventory_lot_id' => $ingredientLot->id,
                    'quantity' => 8,
                ]],
            ])->assertSessionHasErrors('actual_quantity');
        }

        $this->assertDatabaseCount('production_batches', 0);
        $this->assertSame(8, (int) $ingredient->fresh()->stock);
        $this->assertSame(8, (int) $ingredientLot->fresh()->remaining_quantity);
        $this->assertSame(0, (int) $product->fresh()->stock);
    }

    public function test_expired_lot_selection_is_rejected_without_partial_production(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = $this->createIngredient('Insumo vencido', 8);
        $expiredLot = $this->createLot($ingredient, 4, now()->subDay()->toDateString(), 1.00);
        $validLot = $this->createLot($ingredient, 4, now()->addDays(2)->toDateString(), 1.00);
        $product = $this->createRecipe($ingredient, shelfLife: 3);

        $this->getJson(route('production.requirements', [
            'product_id' => $product->id,
            'quantity' => 1,
        ]))->assertOk()->assertJsonPath('requirements.0.expired_quantity', 4);

        $this->from(route('production.index'))->post(route('production.store'), [
            'product_id' => $product->id,
            'quantity' => 1,
            'consumed_lots' => [[
                'product_id' => $ingredient->id,
                'inventory_lot_id' => $expiredLot->id,
                'quantity' => 4,
            ]],
        ])->assertSessionHasErrors('consumed_lots');

        $this->assertDatabaseCount('production_batches', 0);
        $this->assertSame(8, (int) $ingredient->fresh()->stock);
        $this->assertSame(4, (int) $expiredLot->fresh()->remaining_quantity);
        $this->assertSame(4, (int) $validLot->fresh()->remaining_quantity);
    }

    public function test_production_accepts_a_valid_manual_lot_selection(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = $this->createIngredient('Insumo para selección manual', 8);
        $firstLot = $this->createLot($ingredient, 4, now()->addDay()->toDateString(), 1.00);
        $laterLot = $this->createLot($ingredient, 4, now()->addDays(5)->toDateString(), 2.00);
        $product = $this->createRecipe($ingredient, shelfLife: 4);

        $this->post(route('production.store'), [
            'product_id' => $product->id,
            'quantity' => 1,
            'consumed_lots' => [[
                'product_id' => $ingredient->id,
                'inventory_lot_id' => $laterLot->id,
                'quantity' => 4,
            ]],
        ])->assertRedirect(route('production.index'));

        $this->assertSame(4, (int) $firstLot->fresh()->remaining_quantity);
        $this->assertSame(0, (int) $laterLot->fresh()->remaining_quantity);
        $this->assertDatabaseHas('production_batch_consumptions', [
            'inventory_lot_id' => $laterLot->id,
            'quantity' => 4,
        ]);
    }

    public function test_shelf_life_can_be_saved_when_publishing_a_recipe_from_the_catalog(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = $this->createIngredient('Insumo para configurar vida útil', 10);

        $this->post(route('product.storeMenu'), [
            'name' => 'Producto con vida útil configurable',
            'price' => 0,
            'category' => 'production_formula',
            'valid_from' => now()->toDateString(),
            'shelf_life_days' => 6,
            'items' => [[
                'child_product_id' => $ingredient->id,
                'minimum_quantity' => 1,
                'maximum_quantity' => 2,
            ]],
        ])->assertRedirect(route('product.indexMenu', ['category' => 'production_formula']));

        $this->assertDatabaseHas('products', [
            'name' => 'Producto con vida útil configurable',
            'shelf_life_days' => 6,
        ]);
    }

    public function test_direct_sale_consumes_fefo_lots_and_cancellation_restores_the_same_lots(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($user);
        $this->actingAs($user);
        $product = Product::create([
            'name' => 'Producto por lote',
            'type' => 'single',
            'category' => 'other',
            'price' => 100,
            'cost' => 10,
            'stock' => 5,
        ]);
        $firstLot = $this->createLot($product, 2, now()->addDay()->toDateString(), 10);
        $secondLot = $this->createLot($product, 3, now()->addDays(5)->toDateString(), 10);
        $this->mockAfip();

        $this->post(route('sales.store'), [
            'product_id' => [$product->id],
            'quantity' => [3],
            'payment_method' => 'transfer',
        ])->assertRedirect(route('sales.index'));

        $sale = \App\Models\Sale::firstOrFail();
        $this->assertDatabaseHas('sale_lot_consumptions', [
            'inventory_lot_id' => $firstLot->id,
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('sale_lot_consumptions', [
            'inventory_lot_id' => $secondLot->id,
            'quantity' => 1,
        ]);
        $this->assertSame(2, (int) $product->fresh()->stock);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'inventory_lot_id' => $firstLot->id,
            'movement_type' => 'sale',
            'quantity_delta' => -2,
            'reference_type' => 'sale',
            'reference_id' => $sale->id,
        ]);

        $this->delete(route('sales.destroy', $sale->id))->assertRedirect(route('sales.index'));

        $this->assertSame(2, (int) $firstLot->fresh()->remaining_quantity);
        $this->assertSame(3, (int) $secondLot->fresh()->remaining_quantity);
        $this->assertSame(5, (int) $product->fresh()->stock);
        $this->assertDatabaseCount('sale_lot_consumptions', 0);
        $this->assertDatabaseHas('inventory_lot_movements', [
            'product_id' => $product->id,
            'inventory_lot_id' => $firstLot->id,
            'movement_type' => 'sale_return',
            'quantity_delta' => 2,
            'reference_type' => 'sale',
            'reference_id' => $sale->id,
        ]);
    }

    public function test_recipe_sale_consumes_fefo_lots_and_restores_them_on_cancellation(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->openCashRegisterFor($user);
        $this->actingAs($user);
        $ingredient = $this->createIngredient('Insumo de receta para venta', 10);
        $firstLot = $this->createLot($ingredient, 2, now()->addDay()->toDateString(), 1.00);
        $secondLot = $this->createLot($ingredient, 8, now()->addDays(5)->toDateString(), 2.00);
        $product = $this->createRecipe($ingredient, shelfLife: 4, category: 'extra', price: 100);
        $this->mockAfip();

        $this->post(route('sales.store'), [
            'product_id' => [$product->id],
            'quantity' => [1],
            'payment_method' => 'transfer',
        ])->assertRedirect(route('sales.index'));

        $sale = \App\Models\Sale::firstOrFail();
        $this->assertDatabaseHas('sale_lot_consumptions', [
            'inventory_lot_id' => $firstLot->id,
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('sale_lot_consumptions', [
            'inventory_lot_id' => $secondLot->id,
            'quantity' => 2,
        ]);

        $this->delete(route('sales.destroy', $sale->id))->assertRedirect(route('sales.index'));

        $this->assertSame(2, (int) $firstLot->fresh()->remaining_quantity);
        $this->assertSame(8, (int) $secondLot->fresh()->remaining_quantity);
        $this->assertSame(10, (int) $ingredient->fresh()->stock);
    }

    public function test_only_inventory_managers_can_access_production(): void
    {
        $cashier = User::factory()->create(['role' => 'cajero']);

        $this->actingAs($cashier)->get(route('production.index'))->assertForbidden();
        $this->actingAs($cashier)->post(route('production.store'), [])->assertForbidden();
    }

    public function test_purchase_lot_expiration_is_preserved_and_receipt_cannot_be_reversed_after_production(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->actingAs($user);
        $ingredient = $this->createIngredient('Insumo comprado por lote', 0);

        $this->post(route('purchase.store'), [
            'supplier_id' => null,
            'date' => now()->toDateString(),
            'product_id' => [$ingredient->id],
            'product_name' => [null],
            'product_type' => ['supply'],
            'sale_price' => [0],
            'quantity' => [4],
            'unit_cost' => [2],
            'expiration_date' => [now()->addDays(10)->toDateString()],
            'payment_method' => 'transfer',
        ])->assertRedirect(route('purchase.index'));

        $purchase = Purchase::with('details.inventoryLot')->firstOrFail();
        $lot = $purchase->details->first()->inventoryLot;
        $this->assertSame(now()->addDays(10)->toDateString(), $lot->expiration_date->toDateString());

        $product = $this->createRecipe($ingredient, shelfLife: 3);
        $this->post(route('production.store'), [
            'product_id' => $product->id,
            'quantity' => 1,
            'consumed_lots' => [[
                'product_id' => $ingredient->id,
                'inventory_lot_id' => $lot->id,
                'quantity' => 4,
            ]],
        ])->assertRedirect(route('production.index'));

        $this->from(route('purchase.index'))->delete(route('purchase.destroy', $purchase->id))
            ->assertRedirect(route('purchase.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('purchases', ['id' => $purchase->id]);
        $this->assertSame(0, (int) $ingredient->fresh()->stock);
        $this->assertSame(0, (int) $lot->fresh()->remaining_quantity);
    }

    private function createIngredient(string $name, int $stock): Product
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

    private function createLot(Product $product, int $quantity, ?string $expirationDate, float $unitCost): InventoryLot
    {
        return InventoryLot::create([
            'product_id' => $product->id,
            'lot_code' => 'TEST-' . uniqid(),
            'source' => 'purchase',
            'manufactured_at' => now()->toDateString(),
            'expiration_date' => $expirationDate,
            'received_quantity' => $quantity,
            'remaining_quantity' => $quantity,
            'unit_cost' => $unitCost,
        ]);
    }

    private function createRecipe(Product $ingredient, int $shelfLife, string $category = 'production_formula', float $price = 0): Product
    {
        return app(MenuRecipeService::class)->create([
            'name' => 'Producto elaborado ' . uniqid(),
            'price' => $price,
            'category' => $category,
            'valid_from' => now()->toDateString(),
            'shelf_life_days' => $shelfLife,
            'items' => [[
                'child_product_id' => $ingredient->id,
                'minimum_quantity' => 2,
                'maximum_quantity' => 4,
            ]],
        ]);
    }

    private function mockAfip(): void
    {
        $this->mock(AfipService::class, function ($mock): void {
            $mock->shouldReceive('getLastVoucher')->once()->with(1, 11)->andReturn(0);
            $mock->shouldReceive('requestCAE')->once()->andReturn((object) ['Resultado' => 'R']);
        });
    }
}