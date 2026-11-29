<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductComponent;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;

class ProductService
{
    public function __construct(private InventoryLotService $inventoryLotService)
    {
    }
    /**
     * Create a new product
     */
    public function createProduct(array $data): Product
    {
        $stock = (float) ($data['stock'] ?? 0);
        if (!is_finite($stock) || $stock < 0 || abs($stock - round($stock)) > 0.0000001) {
            throw new \InvalidArgumentException('El stock inicial debe ser un entero no negativo.');
        }

        $data['user_id'] = Auth::id();
        $data['type'] = $data['type'] ?? 'single';

        return DB::transaction(function () use ($data) {
            $product = Product::create($data);
            $this->inventoryLotService->createOpeningLot($product);

            return $product;
        });
    }

    /**
     * Update an existing product
     */
    public function updateProduct(Product $product, array $data): bool
    {
        if (isset($data['stock']) && (int) $data['stock'] !== (int) $product->stock) {
            throw new \InvalidArgumentException('El stock no se modifica desde la ficha del producto; registra el movimiento de inventario correspondiente.');
        }
        unset($data['stock']);
        $data['user_id'] = Auth::id();
        
        return $product->update($data);
    }

    /**
     * Delete a product
     */
    public function deleteProduct(Product $product): bool
    {
        try {
            return $product->delete();
        } catch (QueryException $e) {
            if ($e->getCode() == '23000') {
                throw new \Exception('El producto no se puede eliminar porque está registrado en transacciones de venta.');
            }
            throw $e;
        }
    }

    /**
     * Add stock to a product
     */
    public function addStock(Product $product, float $quantity): Product
    {
        if ($quantity <= 0 || abs($quantity - round($quantity)) > 0.0000001) {
            throw new \InvalidArgumentException('La cantidad a ingresar debe ser un entero mayor que cero.');
        }

        return DB::transaction(function () use ($product, $quantity) {
            $lockedProduct = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            if ((int) $lockedProduct->stock > 2147483647 - (int) $quantity) {
                throw new \InvalidArgumentException('La cantidad supera el máximo de stock permitido.');
            }

            $lockedProduct->increment('stock', (int) $quantity);
            $lockedProduct->refresh();
            $this->inventoryLotService->createLot(
                $lockedProduct,
                (int) $quantity,
                'manual_receipt',
                null,
                (float) ($lockedProduct->cost ?? 0),
                [],
                [
                    'movement_type' => 'receipt',
                    'user_id' => Auth::id(),
                    'reason' => 'Ingreso manual de stock.',
                ]
            );

            return $lockedProduct;
        });
    }

    /**
     * Create a combo product with components
     */
    public function createCombo(array $data, array $components): Product
    {
        DB::beginTransaction();
        
        try {
            $data['user_id'] = Auth::id();
            $data['type'] = 'combo';
            $data['stock'] = 0; // Combos don't have stock
            
            $combo = Product::create($data);
            
            foreach ($components as $component) {
                ProductComponent::create([
                    'parent_product_id' => $combo->id,
                    'child_product_id' => $component['product_id'],
                    'quantity' => $component['quantity'],
                ]);
            }
            
            DB::commit();
            
            return $combo;
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Check if product has sufficient stock
     */
    public function hasSufficientStock(Product $product, float $quantity): bool
    {
        if ($product->type === 'combo') {
            foreach ($product->components as $component) {
                $requiredQty = $component->quantity * $quantity;
                if ($component->childProduct->stock < $requiredQty) {
                    return false;
                }
            }
            return true;
        }
        
        return $product->stock >= $quantity;
    }

    /**
     * Deduct stock from product
     */
    public function deductStock(Product $product, float $quantity, array $movementContext = []): void
    {
        if ($quantity <= 0 || abs($quantity - round($quantity)) > 0.0000001) {
            throw new \InvalidArgumentException('La cantidad a descontar debe ser un entero mayor que cero.');
        }

        DB::transaction(function () use ($product, $quantity, $movementContext) {
            if ($product->type === 'combo') {
                foreach ($product->components as $component) {
                    $requiredQuantity = (float) $component->quantity * $quantity;
                    if (abs($requiredQuantity - round($requiredQuantity)) > 0.0000001) {
                        throw new \InvalidArgumentException('La receta requiere cantidades fraccionarias incompatibles con el stock.');
                    }
                    $this->inventoryLotService->consumeFefo($component->childProduct, (int) round($requiredQuantity), null, $movementContext);
                }

                return;
            }

            $this->inventoryLotService->consumeFefo($product, (int) $quantity, null, $movementContext);
        });
    }
}



