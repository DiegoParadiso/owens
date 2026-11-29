<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\ProductionBatchConsumption;
use App\Services\InventoryLotService;
use App\Services\MenuRecipeService;
use App\Services\StockService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ProductionController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'per_page' => 'nullable|integer|in:10,25,50,100',
        ]);
        $perPage = (int) ($validated['per_page'] ?? 10);
        $products = Product::query()
            ->where('is_active', true)
            ->whereIn('category', ['burger', 'extra', 'production_formula'])
            ->whereHas('recipeVersions')
            ->orderBy('name')
            ->get(['id', 'name', 'category', 'shelf_life_days', 'base_unit', 'stock']);

        $productionBatches = ProductionBatch::with([
            'product:id,name,base_unit',
            'recipeVersion:id,version_number',
            'user:id,name',
            'lot:id,production_batch_id,lot_code,expiration_date',
            'consumptions.lot:id,lot_code,product_id',
            'consumptions.lot.product:id,name,base_unit',
        ])->latest('manufactured_at')->paginate($perPage)->withQueryString();

        return Inertia::render('Production/Index', compact('products', 'productionBatches'));
    }

    public function requirements(Request $request, MenuRecipeService $menuRecipeService, InventoryLotService $inventoryLotService)
    {
        $validated = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'quantity' => 'required|integer|min:1|max:100000',
            'manufactured_at' => ['nullable', 'date_format:Y-m-d\\TH:i', 'before_or_equal:now'],
            'ingredient_quantities' => 'sometimes|array',
            'ingredient_quantities.*' => 'required|integer|min:0|max:2147483647',
        ]);

        $product = Product::query()
            ->where('is_active', true)
            ->whereIn('category', ['burger', 'extra', 'production_formula'])
            ->findOrFail($validated['product_id']);

        if ((int) $product->shelf_life_days <= 0) {
            throw ValidationException::withMessages([
                'product_id' => 'Configura una vida útil mayor que cero en la ficha del producto antes de producirlo.',
            ]);
        }

        try {
            $manufacturedAt = CarbonImmutable::parse($validated['manufactured_at'] ?? now()->format('Y-m-d\\TH:i'), config('app.timezone'));
            $productionDate = $manufacturedAt->startOfDay();
            $plan = $menuRecipeService->productionPlan(
                $product,
                (int) $validated['quantity'],
                $productionDate->toDateString(),
                $validated['ingredient_quantities'] ?? []
            );
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages(['product_id' => $exception->getMessage()]);
        }

        $requirements = array_map(function ($requirement) use ($inventoryLotService, $productionDate) {
            $product = $requirement['product'];
            $lotPlan = $requirement['quantity'] > 0
                ? $inventoryLotService->suggestion($product, $requirement['quantity'], $productionDate->toDateString())
                : [
                    'available' => 0,
                    'shortage' => 0,
                    'expired_quantity' => 0,
                    'expired_lots' => [],
                    'allocations' => [],
                    'lots' => [],
                ];

            return [
                'product_id' => $product->id,
                'name' => $product->name,
                'unit' => $product->base_unit ?: 'unidades',
                'required_quantity' => $requirement['quantity'],
                'minimum_quantity' => $requirement['minimum_quantity'],
                'maximum_quantity' => $requirement['maximum_quantity'],
                'available_quantity' => $lotPlan['available'],
                'shortage' => $lotPlan['shortage'],
                'expired_quantity' => $lotPlan['expired_quantity'],
                'expired_lots' => $lotPlan['expired_lots'],
                'allocations' => $lotPlan['allocations'],
                'lots' => $lotPlan['lots'],
            ];
        }, $plan['requirements']);

        return response()->json([
            'product' => ['id' => $product->id, 'name' => $product->name, 'base_unit' => $product->base_unit],
            'quantity' => (int) $validated['quantity'],
            'recipe_version_id' => $plan['recipe_version_id'],
            'manufactured_at' => $manufacturedAt->format('Y-m-d\\TH:i'),
            'expiration_date' => $productionDate->addDays((int) $product->shelf_life_days)->toDateString(),
            'requirements' => $requirements,
        ]);
    }

    public function store(Request $request, MenuRecipeService $menuRecipeService, InventoryLotService $inventoryLotService, StockService $stockService)
    {
        $validated = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'quantity' => 'required|integer|min:1|max:100000',
            'manufactured_at' => ['nullable', 'date_format:Y-m-d\\TH:i', 'before_or_equal:now'],
            'actual_quantity' => 'nullable|integer|min:0|lte:quantity',
            'ingredient_quantities' => 'sometimes|array',
            'ingredient_quantities.*' => 'required|integer|min:0|max:2147483647',
            'consumed_lots' => 'present|array',
            'consumed_lots.*.product_id' => 'required|integer|exists:products,id',
            'consumed_lots.*.inventory_lot_id' => 'required|integer|exists:inventory_lots,id',
            'consumed_lots.*.quantity' => 'required|integer|min:1',
        ]);

        try {
            $batch = DB::transaction(function () use ($validated, $menuRecipeService, $inventoryLotService, $stockService) {
                $plannedQuantity = (int) $validated['quantity'];
                $actualQuantity = (int) ($validated['actual_quantity'] ?? $plannedQuantity);
                $product = Product::whereKey($validated['product_id'])->lockForUpdate()->firstOrFail();
                if (!$product->is_active || !in_array($product->category, ['burger', 'extra', 'production_formula'], true)) {
                    throw ValidationException::withMessages(['product_id' => 'El producto no está habilitado para producción.']);
                }
                if ((int) $product->shelf_life_days <= 0) {
                    throw ValidationException::withMessages(['product_id' => 'Configura una vida útil mayor que cero antes de producir.']);
                }

                $manufacturedAt = CarbonImmutable::parse($validated['manufactured_at'] ?? now()->format('Y-m-d\\TH:i'), config('app.timezone'));
                $productionDate = $manufacturedAt->startOfDay();
                try {
                    $plan = $menuRecipeService->productionPlan(
                        $product,
                        $plannedQuantity,
                        $productionDate->toDateString(),
                        $validated['ingredient_quantities'] ?? []
                    );
                } catch (\RuntimeException $exception) {
                    throw ValidationException::withMessages(['product_id' => $exception->getMessage()]);
                }

                $requirements = collect($plan['requirements'])->sortBy(fn ($requirement) => $requirement['product']->id)->values();
                $submitted = collect($validated['consumed_lots'])->groupBy('product_id');
                $requiredIds = $requirements
                    ->filter(fn ($requirement) => (int) $requirement['quantity'] > 0)
                    ->map(fn ($requirement) => (int) $requirement['product']->id)
                    ->sort()
                    ->values()
                    ->all();
                $submittedIds = $submitted->keys()->map(fn ($id) => (int) $id)->sort()->values()->all();
                if ($submittedIds !== $requiredIds) {
                    throw ValidationException::withMessages(['consumed_lots' => 'La selección de lotes no coincide con los insumos requeridos por la receta. Vuelve a calcularla.']);
                }

                $expirationDate = $productionDate->addDays((int) $product->shelf_life_days);
                $batch = ProductionBatch::create([
                    'product_id' => $product->id,
                    'recipe_version_id' => $plan['recipe_version_id'],
                    'user_id' => auth()->id(),
                    'quantity' => $actualQuantity,
                    'planned_quantity' => $plannedQuantity,
                    'manufactured_at' => $manufacturedAt,
                    'expiration_date' => $expirationDate->toDateString(),
                    'unit_cost' => 0,
                ]);

                $totalCost = 0;
                foreach ($requirements as $requirement) {
                    if ((int) $requirement['quantity'] === 0) {
                        continue;
                    }

                    $ingredient = $requirement['product'];
                    $selections = $submitted->get((string) $ingredient->id)->map(fn ($selection) => [
                        'inventory_lot_id' => $selection['inventory_lot_id'],
                        'quantity' => $selection['quantity'],
                    ])->all();

                    $allocations = $inventoryLotService->consumeSelected(
                        $ingredient,
                        (int) $requirement['quantity'],
                        $selections,
                        $productionDate->toDateString(),
                        [
                            'movement_type' => 'production_use',
                            'reference_type' => 'production_batch',
                            'reference_id' => $batch->id,
                            'user_id' => auth()->id(),
                            'reason' => 'Consumo para lote de producción #' . $batch->id . '.',
                        ]
                    );

                    foreach ($allocations as $allocation) {
                        ProductionBatchConsumption::create([
                            'production_batch_id' => $batch->id,
                            'inventory_lot_id' => $allocation['lot']->id,
                            'quantity' => $allocation['quantity'],
                        ]);
                        $totalCost += $allocation['quantity'] * (float) $allocation['lot']->unit_cost;
                    }
                }

                if ($actualQuantity > 0) {
                    $unitCost = round($totalCost / $actualQuantity, 2);
                    $batch->update(['unit_cost' => $unitCost]);
                    $stockService->updateStockAndCost($product->fresh(), $actualQuantity, $totalCost);
                    $inventoryLotService->createLot(
                        $product->fresh(),
                        $actualQuantity,
                        'production',
                        $expirationDate->toDateString(),
                        $unitCost,
                        ['production_batch_id' => $batch->id, 'manufactured_at' => $manufacturedAt->toDateString()],
                        [
                            'movement_type' => 'production',
                            'reference_type' => 'production_batch',
                            'reference_id' => $batch->id,
                            'user_id' => auth()->id(),
                            'reason' => 'Lote #' . $batch->id . ': rendimiento de ' . $actualQuantity . ' de ' . $plannedQuantity . ' unidades planificadas; merma de proceso de ' . ($plannedQuantity - $actualQuantity) . ' unidades.',
                        ]
                    );
                }

                return $batch;
            });
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages(['consumed_lots' => $exception->getMessage()]);
        }

        $message = $batch->quantity === 0
            ? "Tanda #{$batch->id} registrada sin producto obtenido; no se creó lote de salida."
            : "Producción registrada: {$batch->quantity} unidades de {$batch->product->name}.";

        return redirect()->route('production.index')->with('success', $message);
    }
}