<?php

namespace Tests\Feature;

use App\Models\InventoryLot;
use App\Models\InventoryLotMovement;
use App\Models\Product;
use App\Models\PurchaseDetail;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleRecipeConsumption;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LocalOperationsSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_normal_database_seeder_builds_a_coherent_local_business_dataset_once(): void
    {
        Artisan::call('db:seed', ['--force' => true]);
        Artisan::call('db:seed', ['--force' => true]);

        $this->assertSame(3, User::count());
        $this->assertSame(4, Supplier::count());
        $this->assertSame(4, Purchase::count());
        $this->assertSame(3, Sale::count());
        $this->assertDatabaseHas('users', ['email' => 'admin@owens.com', 'role' => 'admin']);
        $this->assertDatabaseHas('users', ['email' => 'cajero@owens.com', 'role' => 'cajero']);
        $this->assertTrue(Hash::check(
            env('OWENS_INITIAL_PASSWORD', 'password'),
            User::where('email', 'admin@owens.com')->value('password')
        ));

        $burgers = Product::query()->where('category', 'burger')->get();
        $this->assertCount(12, $burgers);
        $this->assertSame(5, Product::query()->where('category', 'extra')->count());
        $this->assertSame(5, Product::query()->where('category', 'combo')->count());
        $this->assertSame(0, Product::query()
            ->where('type', 'supply')
            ->where(fn ($query) => $query->whereNull('shelf_life_days')->orWhere('shelf_life_days', '<=', 0))
            ->count());

        $burger = Product::query()->where('name', 'Cheese Burger - Simple')->firstOrFail();
        $version = $burger->recipeVersions()->whereNull('effective_until')->firstOrFail();
        $ingredientNames = $version->components
            ->map(fn ($component) => $component->ingredient->name)
            ->all();

        $this->assertContains('Papas fritas', $ingredientNames);
        $this->assertContains('Salsa de ajo', $ingredientNames);
        $this->assertContains('Medallón de carne', $ingredientNames);
        $this->assertNotNull($burger->shelf_life_days);
        $this->assertSame(0, PurchaseDetail::query()->whereNull('expiration_date')->count());
        foreach ($burgers as $menuBurger) {
            $components = $menuBurger->recipeVersions()
                ->whereNull('effective_until')
                ->firstOrFail()
                ->components
                ->map(fn ($component) => $component->ingredient->name)
                ->all();

            $this->assertContains('Papas fritas', $components);
            $this->assertContains('Salsa de ajo', $components);
        }
        $this->assertDatabaseHas('products', [
            'name' => 'Medallón de carne',
            'type' => 'supply',
            'base_unit' => 'g',
            'shelf_life_days' => 7,
        ]);
        $this->assertGreaterThan(0, InventoryLot::query()->where('source', 'purchase')->count());
        $this->assertGreaterThan(0, InventoryLotMovement::query()->where('movement_type', 'purchase')->count());
        $this->assertGreaterThan(0, InventoryLotMovement::query()->where('movement_type', 'sale')->count());
        $this->assertGreaterThan(0, SaleRecipeConsumption::query()->count());

        $this->assertDatabaseHas('products', [
            'name' => 'Bacon Burger - Triple',
            'category' => 'burger',
        ]);
        $this->assertDatabaseHas('products', [
            'name' => 'Extra Cheddar',
            'category' => 'extra',
        ]);
        $this->assertDatabaseHas('products', [
            'name' => 'Combo 1 - Cheese Simple x2',
            'category' => 'combo',
        ]);
        $this->assertDatabaseHas('settings', [
            'key' => 'manage_stock',
            'value' => 'true',
        ]);
    }
}