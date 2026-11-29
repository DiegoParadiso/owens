<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProductUnitConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_index_renders_inventory_instead_of_coming_soon(): void
    {
        $user = User::factory()->create(['role' => 'admin']);

        $this->actingAs($user)
            ->get(route('product.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Products/Index')
                ->has('products.data'));
    }

    public function test_product_store_persists_unit_configuration(): void
    {
        $user = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($user)->post(route('product.store'), [
            'name' => 'Harina',
            'type' => 'supply',
            'price' => 0,
            'stock' => 10,
            'purchase_unit' => 'bolsa',
            'usage_unit' => 'kilogramo',
            'conversion_factor' => 1,
            'base_unit' => 'gramo',
            'usage_factor' => 1000,
        ]);

        $response->assertRedirect(route('product.index'));
        $this->assertDatabaseHas('products', [
            'name' => 'Harina',
            'purchase_unit' => 'bolsa',
            'usage_unit' => 'kilogramo',
            'conversion_factor' => '1.0000',
            'base_unit' => 'gramo',
            'usage_factor' => '1000.0000',
        ]);
    }

    public function test_product_update_persists_unit_configuration(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = Product::create([
            'name' => 'Harina',
            'type' => 'supply',
            'price' => 0,
            'stock' => 10,
        ]);

        $response = $this->actingAs($user)->put(route('product.update', $product), [
            'name' => 'Harina',
            'price' => 0,
            'stock' => 10,
            'purchase_unit' => 'bolsa',
            'usage_unit' => 'kilogramo',
            'conversion_factor' => 1,
            'base_unit' => 'gramo',
            'usage_factor' => 1000,
        ]);

        $response->assertRedirect(route('product.index'));
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'purchase_unit' => 'bolsa',
            'usage_unit' => 'kilogramo',
            'conversion_factor' => '1.0000',
            'base_unit' => 'gramo',
            'usage_factor' => '1000.0000',
        ]);
    }

    public function test_product_store_rejects_non_positive_conversion_factors(): void
    {
        $user = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($user)->from(route('product.index'))->post(route('product.store'), [
            'name' => 'Harina',
            'type' => 'supply',
            'price' => 0,
            'stock' => 10,
            'conversion_factor' => 0,
            'usage_factor' => 1,
        ]);

        $response->assertRedirect(route('product.index'));
        $response->assertSessionHasErrors('conversion_factor');
        $this->assertDatabaseMissing('products', ['name' => 'Harina']);
    }
}