<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Services\StockService;
use Tests\TestCase;

class StockServiceTest extends TestCase
{
    public function test_deduct_stock_throws_an_exception_when_quantity_exceeds_available_stock(): void
    {
        $product = new Product(['name' => 'Producto de prueba']);
        $product->stock = 1;

        try {
            (new StockService())->deductStock($product, 2);
            $this->fail('Se esperaba una excepción por stock insuficiente.');
        } catch (\Exception $exception) {
            $this->assertStringContainsString('Stock insuficiente', $exception->getMessage());
        }

        $this->assertSame(1, $product->stock);
    }
}