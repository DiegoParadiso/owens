<?php

namespace App\Services;

use App\Models\InventoryLot;
use App\Models\InventoryLotMovement;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryLotService
{
    public function createOpeningLot(Product $product, ?string $date = null): ?InventoryLot
    {
        return DB::transaction(function () use ($product, $date) {
            $lockedProduct = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $quantity = (int) $lockedProduct->stock;
            if ($quantity <= 0 || $lockedProduct->inventoryLots()->exists()) {
                return null;
            }

            $lot = $lockedProduct->inventoryLots()->create([
                'lot_code' => 'OPENING-' . $lockedProduct->id . '-' . Str::uuid(),
                'source' => 'opening',
                'manufactured_at' => $date ?? now()->toDateString(),
                'received_quantity' => $quantity,
                'remaining_quantity' => $quantity,
                'unit_cost' => $lockedProduct->cost ?? 0,
            ]);

            $this->recordMovement(
                $lockedProduct,
                $lot,
                'opening_balance',
                $quantity,
                0,
                $quantity,
                0,
                $quantity,
                'Saldo inicial del producto.',
                auth()->id()
            );

            return $lot;
        });
    }

    public function createLot(Product $product, int $quantity, string $source, ?string $expirationDate, float $unitCost, array $attributes = [], array $movementContext = []): InventoryLot
    {
        if ($quantity <= 0 || !is_finite($unitCost) || $unitCost < 0) {
            throw new \InvalidArgumentException('La cantidad o el costo del lote no son válidos.');
        }

        return DB::transaction(function () use ($product, $quantity, $source, $expirationDate, $unitCost, $attributes, $movementContext) {
            $lockedProduct = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $lot = $lockedProduct->inventoryLots()->create(array_merge([
                'lot_code' => strtoupper($source) . '-' . Str::uuid(),
                'source' => $source,
                'manufactured_at' => now()->toDateString(),
                'expiration_date' => $expirationDate,
                'received_quantity' => $quantity,
                'remaining_quantity' => $quantity,
                'unit_cost' => $unitCost,
            ], $attributes));

            $defaultType = match ($source) {
                'purchase' => 'purchase',
                'production' => 'production',
                'legacy_return' => 'sale_return',
                default => 'receipt',
            };
            $movementContext = array_merge([
                'movement_type' => $defaultType,
                'reference_type' => isset($attributes['purchase_detail_id']) ? 'purchase' : (isset($attributes['production_batch_id']) ? 'production_batch' : null),
                'reference_id' => null,
                'user_id' => auth()->id(),
                'reason' => ucfirst(str_replace('_', ' ', $source)) . ' de inventario.',
            ], $movementContext);
            $stockAfter = (int) $lockedProduct->stock;
            if ($stockAfter < $quantity) {
                throw new \RuntimeException('El stock agregado debe actualizarse antes de crear el lote.');
            }

            $this->recordMovement(
                $lockedProduct,
                $lot,
                $movementContext['movement_type'],
                $quantity,
                0,
                $quantity,
                $stockAfter - $quantity,
                $stockAfter,
                $movementContext['reason'],
                $movementContext['user_id'],
                $movementContext['reference_type'],
                $movementContext['reference_id'],
                $unitCost
            );

            return $lot;
        });
    }

    public function adjust(InventoryLot $lot, int $actualQuantity, int $userId, string $reason): InventoryLotMovement
    {
        $reason = $this->validatedMovementReason($reason);
        if ($actualQuantity < 0 || $actualQuantity > 2147483647) {
            throw ValidationException::withMessages(['actual_quantity' => 'La existencia contada debe ser un entero no negativo válido.']);
        }

        return DB::transaction(function () use ($lot, $actualQuantity, $userId, $reason) {
            $product = Product::whereKey($lot->product_id)->lockForUpdate()->firstOrFail();
            $lockedLot = InventoryLot::whereKey($lot->id)->lockForUpdate()->firstOrFail();
            $before = (int) $lockedLot->remaining_quantity;
            $delta = $actualQuantity - $before;

            if ($delta === 0) {
                throw ValidationException::withMessages(['actual_quantity' => 'La existencia contada coincide con el saldo actual; no hay ajuste que registrar.']);
            }
            $productStockAfter = (int) $product->stock + $delta;
            if ($productStockAfter < 0) {
                throw ValidationException::withMessages(['actual_quantity' => 'El ajuste excede el stock total disponible del producto.']);
            }
            if ($productStockAfter > 2147483647) {
                throw ValidationException::withMessages(['actual_quantity' => 'El ajuste supera el máximo de stock permitido para el producto.']);
            }

            $lockedLot->update(['remaining_quantity' => $actualQuantity]);
            $product->update(['stock' => $productStockAfter]);

            return $this->recordMovement(
                $product,
                $lockedLot,
                'adjustment',
                $delta,
                $before,
                $actualQuantity,
                $productStockAfter - $delta,
                $productStockAfter,
                $reason,
                $userId
            );
        });
    }

    public function recordWaste(InventoryLot $lot, int $quantity, int $userId, string $reason): InventoryLotMovement
    {
        $reason = $this->validatedMovementReason($reason);
        if ($quantity <= 0 || $quantity > 2147483647) {
            throw ValidationException::withMessages(['quantity' => 'La cantidad de merma debe ser un entero mayor que cero.']);
        }

        return DB::transaction(function () use ($lot, $quantity, $userId, $reason) {
            $product = Product::whereKey($lot->product_id)->lockForUpdate()->firstOrFail();
            $lockedLot = InventoryLot::whereKey($lot->id)->lockForUpdate()->firstOrFail();
            $before = (int) $lockedLot->remaining_quantity;

            if ($quantity > $before) {
                throw ValidationException::withMessages(['quantity' => 'La merma no puede superar la existencia disponible en el lote.']);
            }
            if ((int) $product->stock < $quantity) {
                throw ValidationException::withMessages(['quantity' => 'La merma excede el stock total disponible del producto.']);
            }

            $after = $before - $quantity;
            $productStockBefore = (int) $product->stock;
            $lockedLot->update(['remaining_quantity' => $after]);
            $product->decrement('stock', $quantity);

            return $this->recordMovement(
                $product,
                $lockedLot,
                'waste',
                -$quantity,
                $before,
                $after,
                $productStockBefore,
                $productStockBefore - $quantity,
                $reason,
                $userId
            );
        });
    }

    public function disposeExpired(InventoryLot $lot, int $userId, string $reason): InventoryLotMovement
    {
        $reason = $this->validatedMovementReason($reason);

        return DB::transaction(function () use ($lot, $userId, $reason) {
            $product = Product::whereKey($lot->product_id)->lockForUpdate()->firstOrFail();
            $lockedLot = InventoryLot::whereKey($lot->id)->lockForUpdate()->firstOrFail();

            if (!$lockedLot->expiration_date || !$lockedLot->expiration_date->lt(CarbonImmutable::today())) {
                throw ValidationException::withMessages(['lot' => 'Solo se pueden disponer lotes con fecha de vencimiento anterior al día de hoy.']);
            }

            $quantity = (int) $lockedLot->remaining_quantity;
            if ($quantity <= 0) {
                throw ValidationException::withMessages(['lot' => 'El lote vencido no tiene existencia disponible para disponer.']);
            }

            $productStockBefore = (int) $product->stock;
            if ($productStockBefore < $quantity) {
                throw ValidationException::withMessages(['lot' => 'El saldo del lote supera el stock agregado; corrige la diferencia antes de disponerlo.']);
            }

            $productStockAfter = $productStockBefore - $quantity;
            $lockedLot->update(['remaining_quantity' => 0]);
            $product->update(['stock' => $productStockAfter]);

            return $this->recordMovement(
                $product,
                $lockedLot,
                'expired_disposal',
                -$quantity,
                $quantity,
                0,
                $productStockBefore,
                $productStockAfter,
                $reason,
                $userId
            );
        });
    }

    public function suggestion(Product $product, int $requiredQuantity, ?string $asOf = null): array
    {
        $this->ensureOpeningLot($product);
        $date = CarbonImmutable::parse($asOf ?? now()->toDateString())->toDateString();
        $lots = $this->eligibleLots($product, $date, false)->get();
        $available = (int) $lots->sum('remaining_quantity');
        $expiredLots = InventoryLot::where('product_id', $product->id)
            ->where('remaining_quantity', '>', 0)
            ->whereDate('expiration_date', '<', $date)
            ->orderBy('expiration_date')
            ->orderBy('id')
            ->get();
        $left = $requiredQuantity;
        $allocations = [];

        foreach ($lots as $lot) {
            if ($left <= 0) {
                break;
            }
            $quantity = min($left, (int) $lot->remaining_quantity);
            $allocations[] = ['inventory_lot_id' => $lot->id, 'quantity' => $quantity];
            $left -= $quantity;
        }

        return [
            'available' => $available,
            'shortage' => max(0, $requiredQuantity - $available),
            'expired_quantity' => (int) $expiredLots->sum('remaining_quantity'),
            'expired_lots' => $expiredLots->map(fn (InventoryLot $lot) => [
                'id' => $lot->id,
                'lot_code' => $lot->lot_code,
                'expiration_date' => $lot->expiration_date?->toDateString(),
                'remaining_quantity' => (int) $lot->remaining_quantity,
            ])->values()->all(),
            'allocations' => $allocations,
            'lots' => $lots->map(fn (InventoryLot $lot) => [
                'id' => $lot->id,
                'lot_code' => $lot->lot_code,
                'expiration_date' => $lot->expiration_date?->toDateString(),
                'remaining_quantity' => (int) $lot->remaining_quantity,
            ])->values()->all(),
        ];
    }

    public function consumeFefo(Product $product, int $quantity, ?string $asOf = null, array $movementContext = []): array
    {
        return DB::transaction(function () use ($product, $quantity, $asOf, $movementContext) {
            $lockedProduct = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->ensureOpeningLot($lockedProduct);
            $date = CarbonImmutable::parse($asOf ?? now()->toDateString())->toDateString();
            $lots = $this->eligibleLots($lockedProduct, $date, true)->get();
            $available = (int) $lots->sum('remaining_quantity');

            if ($available < $quantity || (int) $lockedProduct->stock < $quantity) {
                throw new \RuntimeException("Stock insuficiente para {$lockedProduct->name}: requerido {$quantity}, disponible " . min($available, (int) $lockedProduct->stock) . '.');
            }

            $allocations = $this->allocate($lots, $quantity);
            $this->applyConsumption($lockedProduct, $allocations, $movementContext);

            return $allocations;
        });
    }

    public function consumeSelected(Product $product, int $requiredQuantity, array $selections, ?string $asOf = null, array $movementContext = []): array
    {
        return DB::transaction(function () use ($product, $requiredQuantity, $selections, $asOf, $movementContext) {
            $lockedProduct = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->ensureOpeningLot($lockedProduct);
            $date = CarbonImmutable::parse($asOf ?? now()->toDateString())->toDateString();
            $quantities = [];
            foreach ($selections as $selection) {
                $lotId = (int) ($selection['inventory_lot_id'] ?? 0);
                $quantity = (int) ($selection['quantity'] ?? 0);
                if ($lotId <= 0 || $quantity <= 0 || isset($quantities[$lotId])) {
                    throw ValidationException::withMessages(['consumed_lots' => 'La selección de lotes contiene identificadores repetidos o cantidades inválidas.']);
                }
                $quantities[$lotId] = $quantity;
            }

            if (array_sum($quantities) !== $requiredQuantity) {
                throw ValidationException::withMessages(['consumed_lots' => "La selección de lotes debe cubrir exactamente {$requiredQuantity} unidades de {$lockedProduct->name}."]);
            }

            $lots = InventoryLot::whereIn('id', array_keys($quantities))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            if ($lots->count() !== count($quantities)) {
                throw ValidationException::withMessages(['consumed_lots' => 'Uno de los lotes seleccionados ya no está disponible. Actualiza la propuesta FEFO.']);
            }

            $allocations = [];
            foreach ($quantities as $lotId => $quantity) {
                $lot = $lots->get($lotId);
                if ((int) $lot->product_id !== (int) $lockedProduct->id
                    || (int) $lot->remaining_quantity < $quantity
                    || ($lot->expiration_date && $lot->expiration_date->toDateString() < $date)) {
                    throw ValidationException::withMessages(['consumed_lots' => 'Un lote seleccionado venció o cambió de disponibilidad. Actualiza la propuesta FEFO.']);
                }
                $allocations[] = ['lot' => $lot, 'quantity' => $quantity];
            }

            if ((int) $lockedProduct->stock < $requiredQuantity) {
                throw ValidationException::withMessages(['consumed_lots' => 'El stock total cambió; actualiza la propuesta FEFO antes de confirmar.']);
            }

            $this->applyConsumption($lockedProduct, $allocations, $movementContext);

            return $allocations;
        });
    }

    public function restoreAllocations(array $allocations, array $movementContext = []): void
    {
        $movementContext = array_merge([
            'movement_type' => 'sale_return',
            'reference_type' => 'sale',
            'reference_id' => null,
            'user_id' => auth()->id(),
            'reason' => 'Restitución por anulación de venta.',
        ], $movementContext);

        DB::transaction(function () use ($allocations, $movementContext) {
            $this->restoreAllocationsWithinTransaction($allocations, $movementContext);
        });
    }

    private function restoreAllocationsWithinTransaction(array $allocations, array $movementContext): void
    {
        foreach ($allocations as $allocation) {
            $lotProductId = InventoryLot::whereKey($allocation['inventory_lot_id'])->value('product_id');
            $product = Product::whereKey($lotProductId)->lockForUpdate()->firstOrFail();
            $lot = InventoryLot::whereKey($allocation['inventory_lot_id'])->lockForUpdate()->firstOrFail();
            $quantity = (int) $allocation['quantity'];
            $positiveAdjustments = (int) InventoryLotMovement::where('inventory_lot_id', $lot->id)
                ->where('movement_type', 'adjustment')
                ->sum('quantity_delta');
            $maximumRestorableQuantity = (int) $lot->received_quantity + max(0, $positiveAdjustments);
            if ((int) $lot->remaining_quantity + $quantity > $maximumRestorableQuantity) {
                throw new \RuntimeException("No se puede restaurar el lote {$lot->lot_code}: la cantidad superaría lo recibido originalmente.");
            }
            $lotBefore = (int) $lot->remaining_quantity;
            $productBefore = (int) $product->stock;
            $lot->increment('remaining_quantity', $quantity);
            $product->increment('stock', $quantity);
            $this->recordMovement(
                $product,
                $lot,
                $movementContext['movement_type'],
                $quantity,
                $lotBefore,
                $lotBefore + $quantity,
                $productBefore,
                $productBefore + $quantity,
                $movementContext['reason'],
                $movementContext['user_id'],
                $movementContext['reference_type'],
                $movementContext['reference_id']
            );
        }
    }

    public function recordPurchaseReversal(Product $product, int $quantity, float $totalCost, ?InventoryLot $lot, int $purchaseId, ?int $userId): InventoryLotMovement
    {
        if ($quantity <= 0 || !is_finite($totalCost) || $totalCost < 0) {
            throw new \InvalidArgumentException('La cantidad o el costo de la reversión no son válidos.');
        }

        $lockedProduct = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
        $lockedLot = $lot ? InventoryLot::whereKey($lot->id)->lockForUpdate()->firstOrFail() : null;
        $lotBefore = $lockedLot ? (int) $lockedLot->remaining_quantity : null;
        $lotAfter = $lockedLot ? $lotBefore - $quantity : null;
        if ($lockedLot && ($quantity <= 0 || $lotBefore !== $quantity)) {
            throw new \RuntimeException("No se puede revertir el saldo del lote {$lockedLot->lot_code}.");
        }

        if ($lockedLot) {
            $lockedLot->update(['remaining_quantity' => $lotAfter]);
        }

        $stockAfter = (int) $lockedProduct->stock;

        return $this->recordMovement(
            $lockedProduct,
            $lockedLot,
            'purchase_reversal',
            -$quantity,
            $lotBefore,
            $lotAfter,
            $stockAfter + $quantity,
            $stockAfter,
            'Reversión de compra #' . $purchaseId . '.',
            $userId,
            'purchase',
            $purchaseId,
            $lockedLot ? (float) $lockedLot->unit_cost : ($quantity > 0 ? $totalCost / $quantity : 0)
        );
    }

    public function restoreUntrackedStock(Product $product, int $quantity, array $movementContext = []): void
    {
        if ($quantity <= 0) {
            return;
        }

        DB::transaction(function () use ($product, $quantity, $movementContext) {
            $lockedProduct = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $lockedProduct->increment('stock', $quantity);
            $lockedProduct->refresh();
            $this->createLot($lockedProduct, $quantity, 'legacy_return', null, (float) ($lockedProduct->cost ?? 0), [], array_merge([
                'movement_type' => 'sale_return',
                'reference_type' => 'sale',
                'reference_id' => null,
                'user_id' => auth()->id(),
                'reason' => 'Restitución de saldo legado por anulación de venta.',
            ], $movementContext));
        });
    }

    private function ensureOpeningLot(Product $product): void
    {
        if ((int) $product->stock > 0 && !$product->inventoryLots()->exists()) {
            $this->createOpeningLot($product);
        }
    }

    private function validatedMovementReason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Indica un motivo de hasta 255 caracteres.']);
        }

        return $reason;
    }

    private function eligibleLots(Product $product, string $date, bool $lock)
    {
        return InventoryLot::where('product_id', $product->id)
            ->where('remaining_quantity', '>', 0)
            ->where(fn ($query) => $query->whereNull('expiration_date')->orWhereDate('expiration_date', '>=', $date))
            ->orderByRaw('CASE WHEN expiration_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expiration_date')
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate());
    }

    private function allocate($lots, int $quantity): array
    {
        $left = $quantity;
        $allocations = [];
        foreach ($lots as $lot) {
            if ($left <= 0) {
                break;
            }
            $allocated = min($left, (int) $lot->remaining_quantity);
            $allocations[] = ['lot' => $lot, 'quantity' => $allocated];
            $left -= $allocated;
        }
        return $allocations;
    }

    private function applyConsumption(Product $product, array $allocations, array $movementContext = []): void
    {
        $movementContext = array_merge([
            'movement_type' => 'sale',
            'reference_type' => null,
            'reference_id' => null,
            'user_id' => auth()->id(),
            'reason' => 'Consumo de inventario por venta.',
        ], $movementContext);
        $productStockBefore = (int) $product->stock;
        $remainingProductStock = $productStockBefore;

        foreach ($allocations as $allocation) {
            $lot = $allocation['lot'];
            $quantity = (int) $allocation['quantity'];
            $lotBefore = (int) $lot->remaining_quantity;
            $lotAfter = $lotBefore - $quantity;
            $productStockAfter = $remainingProductStock - $quantity;

            $lot->update(['remaining_quantity' => $lotAfter]);
            $this->recordMovement(
                $product,
                $lot,
                $movementContext['movement_type'],
                -$quantity,
                $lotBefore,
                $lotAfter,
                $remainingProductStock,
                $productStockAfter,
                $movementContext['reason'],
                $movementContext['user_id'],
                $movementContext['reference_type'],
                $movementContext['reference_id']
            );
            $remainingProductStock = $productStockAfter;
        }

        $product->update(['stock' => $remainingProductStock]);
    }

    private function recordMovement(
        Product $product,
        ?InventoryLot $lot,
        string $movementType,
        int $quantityDelta,
        ?int $lotQuantityBefore,
        ?int $lotQuantityAfter,
        int $productStockBefore,
        int $productStockAfter,
        string $reason,
        ?int $userId = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?float $unitCost = null
    ): InventoryLotMovement {
        $cost = $unitCost ?? (float) ($lot?->unit_cost ?? $product->cost ?? 0);

        return InventoryLotMovement::create([
            'inventory_lot_id' => $lot?->id,
            'product_id' => $product->id,
            'user_id' => $userId,
            'movement_type' => $movementType,
            'quantity_delta' => $quantityDelta,
            'product_stock_before' => $productStockBefore,
            'product_stock_after' => $productStockAfter,
            'lot_quantity_before' => $lotQuantityBefore,
            'lot_quantity_after' => $lotQuantityAfter,
            'reason' => $reason,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'unit_cost' => $cost,
            'value_delta' => round($quantityDelta * $cost, 2),
        ]);
    }
}