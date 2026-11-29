<?php

namespace App\Services;

use App\Models\Product;

class StockService
{
    public function __construct(
        private ?MenuRecipeService $menuRecipeService = null,
        private ?InventoryLotService $inventoryLotService = null
    )
    {
    }
    public function convertPurchaseQuantityToBaseUnits(Product $product, float $purchaseQuantity): float
    {
        $conversionFactor = (float) ($product->conversion_factor ?? 1);
        $usageFactor = (float) ($product->usage_factor ?? 1);

        if ($purchaseQuantity <= 0 || $conversionFactor <= 0 || $usageFactor <= 0) {
            throw new \InvalidArgumentException('La cantidad y los factores de conversión deben ser mayores que cero.');
        }

        $baseUnits = $purchaseQuantity * $conversionFactor * $usageFactor;

        if (!is_finite($baseUnits) || abs($baseUnits - round($baseUnits)) > 0.0000001) {
            throw new \InvalidArgumentException('La cantidad convertida debe corresponder a unidades base enteras.');
        }

        return (float) round($baseUnits);
    }

    /**
     * Add stock from a purchase and update its weighted average cost.
     */
    public function addStock(Product $product, float $quantity, float $unitCost): int
    {
        if (!is_finite($unitCost) || $unitCost < 0) {
            throw new \InvalidArgumentException('El costo unitario no puede ser negativo.');
        }

        $qtyInBaseUnits = $this->convertPurchaseQuantityToBaseUnits($product, $quantity);
        $this->updateStockAndCost($product, $qtyInBaseUnits, $quantity * $unitCost);

        return (int) $qtyInBaseUnits;
    }

    public function removePurchasedStock(Product $product, int $baseQuantity, float $totalCost): void
    {
        if ($baseQuantity <= 0 || !is_finite($totalCost) || $totalCost < 0) {
            throw new \InvalidArgumentException('La cantidad y el costo de la compra no son válidos.');
        }

        $currentStock = (int) $product->stock;
        if ($currentStock < $baseQuantity) {
            throw new \RuntimeException("No se puede revertir la compra: stock insuficiente de {$product->name}.");
        }

        $remainingStock = $currentStock - $baseQuantity;
        $remainingValue = ($currentStock * (float) ($product->cost ?? 0)) - $totalCost;
        if ($remainingStock > 0 && $remainingValue < -0.01) {
            throw new \RuntimeException("No se puede revertir la compra sin generar un costo de stock negativo para {$product->name}.");
        }

        $product->update([
            'stock' => $remainingStock,
            'cost' => $remainingStock > 0 ? round(max(0, $remainingValue) / $remainingStock, 2) : 0,
        ]);

        $this->menuRecipeService?->recalculateDependentCosts($product->fresh());
    }

    /**
     * Update product stock and weighted average cost.
     * 
     * @param Product $product
     * @param float $qtyInUsageUnits The quantity to add in usage units (base units).
     * @param float $totalCost The total cost of this quantity.
     */
    public function updateStockAndCost(Product $product, float $qtyInUsageUnits, float $totalCost)
    {
        if ($qtyInUsageUnits <= 0 || $totalCost < 0) {
            throw new \InvalidArgumentException('La cantidad debe ser mayor que cero y el costo no puede ser negativo.');
        }

        $currentStock = $product->stock;
        $currentCost = $product->cost ?? 0;
        
        $newStock = $currentStock + $qtyInUsageUnits;
        
        // Calculate Cost Per Unit of the new batch
        $costPerUsageUnit = ($qtyInUsageUnits != 0) ? ($totalCost / $qtyInUsageUnits) : 0;

        if ($newStock > 0) {
            // Weighted Average Cost
            $newCost = round((($currentStock * $currentCost) + $totalCost) / $newStock, 2);
        } else {
            // Fallback if stock is zero/negative (shouldn't happen on add, but possible)
            $newCost = round($costPerUsageUnit, 2);
        }

        $product->update([
            'stock' => $newStock,
            'cost' => $newCost,
        ]);

        $this->menuRecipeService?->recalculateDependentCosts($product->fresh());
    }

    /**
     * Process stock deduction or restoration recursively.
     * 
     * @param Product $product
     * @param float $quantity
     * @param string $action 'deduct' or 'restore'
     * @throws \RuntimeException
     */
    public function processStock(Product $product, float $quantity, string $action = 'deduct', array $movementContext = [])
    {
        if ($action === 'deduct') {
            return $this->deductStock($product, $quantity, $movementContext);
        } else {
            $this->restoreStock($product, $quantity, $movementContext);
            return [];
        }
    }

    public function deductStock(Product $product, float $quantity, array $movementContext = []): array
    {
        if ($quantity <= 0 || abs($quantity - round($quantity)) > 0.0000001) {
            throw new \RuntimeException('La cantidad a descontar debe ser un entero mayor que cero.');
        }

        if ($product->exists && $this->inventoryLotService) {
            return $this->inventoryLotService->consumeFefo($product, (int) $quantity, null, $movementContext);
        }

        if ($product->stock < $quantity) {
             throw new \RuntimeException("Stock insuficiente para: " . $product->name . " (Disponible: " . $product->stock . ", Solicitado: " . $quantity . ")");
        }
        $product->decrement('stock', $quantity);
        return [];
    }

    public function restoreStock(Product $product, float $quantity, array $movementContext = [])
    {
        if ($product->exists && $this->inventoryLotService) {
            if ($quantity < 0 || abs($quantity - round($quantity)) > 0.0000001) {
                throw new \RuntimeException('La cantidad a restaurar debe ser un entero no negativo.');
            }
            if ($quantity > 0) {
                $this->inventoryLotService->restoreUntrackedStock($product, (int) $quantity, $movementContext);
            }

            return;
        }

        $product->increment('stock', $quantity);
    }
}
