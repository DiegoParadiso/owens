<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\AfipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalePricingIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_sale_prices_and_total_are_calculated_from_catalog_products(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = $this->createProduct();
        $this->mockAfip();

        $response = $this->actingAs($user)->post(route('sales.store'), [
            'product_id' => [$product->id],
            'quantity' => [2],
            'price' => [0.01],
            'total_price' => [0.02],
            'total' => 0.02,
            'payment_method' => 'debit_card',
        ]);

        $response->assertRedirect(route('sales.index'));

        $sale = Sale::with('saleDetails')->firstOrFail();
        $this->assertSame('240.00', (string) $sale->total_price);
        $this->assertCount(1, $sale->saleDetails);
        $this->assertSame('120.00', (string) $sale->saleDetails[0]->price);
        $this->assertSame('240.00', (string) $sale->saleDetails[0]->subtotal);
        $this->assertSame(8, $product->fresh()->stock);
    }

    public function test_split_payments_must_match_the_server_calculated_total(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = $this->createProduct();
        $this->mock(AfipService::class);

        $response = $this->actingAs($user)->post(route('sales.store'), [
            'product_id' => [$product->id],
            'quantity' => [2],
            'price' => [0.01],
            'total_price' => [0.02],
            'total' => 0.02,
            'payment_method' => 'multiple',
            'split_payments' => [
                ['method' => 'debit_card', 'amount' => 0.02],
            ],
        ]);

        $response->assertSessionHasErrors('split_payments');
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_details', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertSame(10, $product->fresh()->stock);
    }

    public function test_valid_split_payments_are_saved_against_the_server_total(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $product = $this->createProduct();
        $this->mockAfip();

        $response = $this->actingAs($user)->post(route('sales.store'), [
            'product_id' => [$product->id],
            'quantity' => [2],
            'price' => [0.01],
            'total_price' => [0.02],
            'total' => 0.02,
            'payment_method' => 'multiple',
            'split_payments' => [
                ['method' => 'debit_card', 'amount' => 120],
                ['method' => 'transfer', 'amount' => 120],
            ],
        ]);

        $response->assertRedirect(route('sales.index'));
        $sale = Sale::with('payments')->firstOrFail();
        $this->assertSame('240.00', (string) $sale->total_price);
        $this->assertCount(2, $sale->payments);
        $this->assertSame(240.0, (float) $sale->payments->sum('amount'));
    }

    private function createProduct(): Product
    {
        return Product::create([
            'name' => 'Producto de prueba',
            'price' => 120,
            'stock' => 10,
            'cost' => 50,
            'type' => 'single',
            'category' => 'other',
        ]);
    }

    private function mockAfip(): void
    {
        $this->mock(AfipService::class, function ($mock): void {
            $mock->shouldReceive('getLastVoucher')->once()->with(1, 11)->andReturn(0);
            $mock->shouldReceive('requestCAE')
                ->once()
                ->withArgs(fn (array $data) => round((float) $data['total'], 2) === 240.0)
                ->andReturn((object) ['Resultado' => 'R']);
        });
    }
}