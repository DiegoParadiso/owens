<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductComponent;
use App\Models\ProductRecipeComponent;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Carbon\CarbonImmutable;

class MenuRecipeService
{
    public function create(array $data): Product
    {
        return DB::transaction(function () use ($data) {
            $ingredients = $this->validateIngredients($data['items']);
            $cost = $this->calculateCost($data['items'], $ingredients);
            $product = Product::create([
                'name' => $data['name'],
                'price' => $data['price'] ?? 0,
                'cost' => $cost,
                'stock' => 0,
                'type' => $data['category'] === 'combo' ? 'combo' : 'single',
                'category' => $data['category'],
                'shelf_life_days' => $data['shelf_life_days'] ?? null,
                'is_active' => true,
                'user_id' => Auth::id(),
            ]);

            $this->publishVersion($product, $data, $ingredients, 1);

            return $product->refresh();
        });
    }

    public function update(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data) {
            $ingredients = $this->validateIngredients($data['items'], $product);
            $cost = $this->calculateCost($data['items'], $ingredients);
            $currentVersion = $product->recipeVersions()
                ->whereNull('effective_until')
                ->lockForUpdate()
                ->first();
            $versionNumber = (int) $product->recipeVersions()->max('version_number') + 1;

            if ($currentVersion) {
                if ($data['valid_from'] < $currentVersion->effective_from->toDateString()) {
                    throw ValidationException::withMessages([
                        'valid_from' => 'La nueva versión no puede comenzar antes de la versión vigente.',
                    ]);
                }

                $currentVersion->update(['effective_until' => $data['valid_from']]);
            }

            $product->update([
                'name' => $data['name'],
                'price' => $data['price'] ?? 0,
                'cost' => $cost,
                'type' => $data['category'] === 'combo' ? 'combo' : 'single',
                'category' => $data['category'],
                'shelf_life_days' => $data['shelf_life_days'] ?? null,
                'user_id' => Auth::id(),
            ]);

            $this->publishVersion($product, $data, $ingredients, $versionNumber);
            $product = $product->refresh();
            $this->recalculateDependentCosts($product);

            return $product->refresh();
        });
    }

    public function recalculateDependentCosts(Product $ingredient): void
    {
        $this->recalculateParents($ingredient, []);
    }

    public function deactivate(Product $product): void
    {
        $isRequiredByActiveRecipe = ProductRecipeComponent::query()
            ->where('ingredient_product_id', $product->id)
            ->where('maximum_quantity', '>', 0)
            ->whereHas('recipeVersion', function ($query) {
                $query->whereNull('effective_until')
                    ->whereHas('product', fn ($parent) => $parent->where('is_active', true));
            })
            ->exists();

        $isRequiredByLegacyCombo = ProductComponent::query()
            ->where('child_product_id', $product->id)
            ->whereHas('parentProduct', fn ($parent) => $parent
                ->where('is_active', true)
                ->whereIn('category', ['burger', 'extra', 'combo', 'production_formula']))
            ->exists();

        if ($isRequiredByActiveRecipe || $isRequiredByLegacyCombo) {
            throw ValidationException::withMessages([
                'product' => 'No se puede inactivar porque el producto es un ingrediente obligatorio de una receta o combo activo.',
            ]);
        }

        if ((float) $product->stock > 0) {
            throw ValidationException::withMessages([
                'product' => 'No se puede inactivar mientras haya existencias físicas; realiza primero un ajuste de stock.',
            ]);
        }

        DB::transaction(function () use ($product) {
            $product->recipeVersions()
                ->whereNull('effective_until')
                ->get()
                ->each(function ($version) {
                    $effectiveUntil = max(now()->toDateString(), $version->effective_from->toDateString());
                    $version->update(['effective_until' => $effectiveUntil]);
                });
            $product->update(['is_active' => false]);
        });
    }

    public function productionPlan(Product $product, int $quantity, ?string $date = null, array $ingredientQuantities = []): array
    {
        $productionDate = CarbonImmutable::parse($date ?? now()->toDateString());
        $rootVersion = $this->versionOnDate($product, $productionDate);
        if (!$rootVersion) {
            throw new \RuntimeException('El producto seleccionado no tiene una receta vigente para la fecha de producción.');
        }

        $requirements = [];
        $this->collectProductionRequirements($product, (float) $quantity, (float) $quantity, [$product->id], $productionDate, $requirements);

        $unknownIngredientIds = array_diff(
            array_map('intval', array_keys($ingredientQuantities)),
            array_map('intval', array_keys($requirements))
        );
        if ($unknownIngredientIds !== []) {
            throw new \RuntimeException('La selección incluye un insumo que no pertenece a la receta vigente. Vuelve a calcularla.');
        }

        foreach ($requirements as $ingredientId => &$requirement) {
            $minimumQuantity = (float) $requirement['minimum_quantity'];
            $maximumQuantity = (float) $requirement['maximum_quantity'];
            if (abs($maximumQuantity - round($maximumQuantity)) > 0.0000001) {
                throw new \RuntimeException('La receta requiere cantidades fraccionarias incompatibles con el stock en unidades base enteras.');
            }

            $minimumAllowed = (int) ceil($minimumQuantity - 0.0000001);
            $maximumAllowed = (int) round($maximumQuantity);
            if ($minimumAllowed > $maximumAllowed) {
                throw new \RuntimeException('El rango de la receta no permite una cantidad entera compatible con las unidades base del inventario.');
            }

            $selectedQuantity = $ingredientQuantities[$ingredientId] ?? $maximumAllowed;
            if (!is_numeric($selectedQuantity) || abs((float) $selectedQuantity - round((float) $selectedQuantity)) > 0.0000001) {
                throw new \RuntimeException('La cantidad seleccionada para cada insumo debe ser un entero.');
            }
            $selectedQuantity = (int) $selectedQuantity;
            if ($selectedQuantity < $minimumAllowed || $selectedQuantity > $maximumAllowed) {
                throw new \RuntimeException("La cantidad elegida para {$requirement['product']->name} debe estar entre {$minimumAllowed} y {$maximumAllowed} unidades.");
            }

            $requirement['minimum_quantity'] = $minimumAllowed;
            $requirement['maximum_quantity'] = $maximumAllowed;
            $requirement['quantity'] = $selectedQuantity;
        }
        unset($requirement);
        ksort($requirements);

        return [
            'recipe_version_id' => $rootVersion->id,
            'requirements' => array_values(array_map(fn ($requirement) => [
                'product' => $requirement['product'],
                'quantity' => (int) round($requirement['quantity']),
                'minimum_quantity' => $requirement['minimum_quantity'],
                'maximum_quantity' => $requirement['maximum_quantity'],
            ], $requirements)),
        ];
    }

    public function applyRecipeForSale(Product $product, int $quantity, StockService $stockService, bool $deductStock, array $movementContext = []): array
    {
        $rootVersion = $this->activeVersion($product);
        $hasLegacyComponents = ProductComponent::query()->where('parent_product_id', $product->id)->exists();

        if (!$rootVersion && !$hasLegacyComponents) {
            throw new \RuntimeException('El producto del menú no tiene una receta vigente.');
        }

        if (!$deductStock) {
            return [
                'recipe_version_id' => $rootVersion?->id,
                'consumptions' => [],
            ];
        }

        $requirements = [];
        $this->collectRecipeRequirements($product, (float) $quantity, [$product->id], $requirements);

        foreach ($requirements as $ingredientId => &$requirement) {
            $requiredQuantity = $requirement['quantity'];
            if (abs($requiredQuantity - round($requiredQuantity)) > 0.0000001) {
                throw new \RuntimeException('La receta requiere cantidades fraccionarias incompatibles con el stock en unidades base enteras.');
            }

            $requirement['quantity'] = (float) round($requiredQuantity);
            $allocations = $stockService->processStock($requirement['product'], $requirement['quantity'], 'deduct', $movementContext);
            $requirement['lot_allocations'] = array_map(fn ($allocation) => [
                'inventory_lot_id' => $allocation['lot']->id,
                'quantity' => $allocation['quantity'],
            ], $allocations);
            unset($requirement['product']);
        }
        unset($requirement);

        return [
            'recipe_version_id' => $rootVersion?->id,
            'consumptions' => array_values(array_map(fn ($requirement, $ingredientId) => [
                'ingredient_product_id' => $ingredientId,
                'quantity' => $requirement['quantity'],
                'lot_allocations' => $requirement['lot_allocations'] ?? [],
            ], $requirements, array_keys($requirements))),
        ];
    }

    private function collectProductionRequirements(Product $product, float $minimumQuantity, float $maximumQuantity, array $path, CarbonImmutable $date, array &$requirements): void
    {
        $version = $this->versionOnDate($product, $date);
        if (!$version) {
            throw new \RuntimeException("El artículo {$product->name} no tiene una receta vigente para la fecha de producción.");
        }
        $components = $version->components;

        if ($components->isEmpty()) {
            throw new \RuntimeException("La receta de {$product->name} no tiene componentes disponibles.");
        }

        foreach ($components as $component) {
            $ingredient = $component->ingredient;
            if (!$ingredient || !$ingredient->is_active) {
                throw new \RuntimeException('La receta contiene un ingrediente inactivo o inexistente.');
            }

            $minimumRequired = (float) $component->minimum_quantity * $minimumQuantity;
            $maximumRequired = (float) $component->maximum_quantity * $maximumQuantity;
            if ($this->isMenuCategory($ingredient->category)) {
                if (in_array($ingredient->id, $path, true)) {
                    throw new \RuntimeException('Se detectó una dependencia circular en la receta.');
                }

                $this->collectProductionRequirements($ingredient, $minimumRequired, $maximumRequired, [...$path, $ingredient->id], $date, $requirements);
                continue;
            }

            if (!isset($requirements[$ingredient->id])) {
                $requirements[$ingredient->id] = [
                    'product' => $ingredient,
                    'minimum_quantity' => 0,
                    'maximum_quantity' => 0,
                ];
            }
            $requirements[$ingredient->id]['minimum_quantity'] += $minimumRequired;
            $requirements[$ingredient->id]['maximum_quantity'] += $maximumRequired;
        }
    }

    private function versionOnDate(Product $product, CarbonImmutable $date)
    {
        return $product->recipeVersions()
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>', $date->toDateString()))
            ->with('components.ingredient')
            ->orderByDesc('effective_from')
            ->lockForUpdate()
            ->first();
    }

    private function collectRecipeRequirements(Product $product, float $quantity, array $path, array &$requirements): void
    {
        $version = $this->activeVersion($product);
        $components = $version
            ? $version->components
            : ProductComponent::query()->where('parent_product_id', $product->id)->with('childProduct')->get();

        foreach ($components as $component) {
            $ingredient = $version ? $component->ingredient : $component->childProduct;
            if (!$ingredient || !$ingredient->is_active) {
                throw new \RuntimeException('La receta contiene un ingrediente inactivo o inexistente.');
            }

            $componentQuantity = (float) ($version ? $component->maximum_quantity : $component->quantity);
            $requiredQuantity = $componentQuantity * $quantity;

            if ($this->isMenuCategory($ingredient->category)) {
                $hasRecipe = $this->activeVersion($ingredient) !== null
                    || ProductComponent::query()->where('parent_product_id', $ingredient->id)->exists();
                if (!$hasRecipe) {
                    continue;
                }

                if (in_array($ingredient->id, $path, true)) {
                    throw new \RuntimeException('Se detectó una dependencia circular en la receta.');
                }

                $this->collectRecipeRequirements($ingredient, $requiredQuantity, [...$path, $ingredient->id], $requirements);
                continue;
            }

            if (!isset($requirements[$ingredient->id])) {
                $requirements[$ingredient->id] = [
                    'product' => $ingredient,
                    'quantity' => 0,
                ];
            }

            $requirements[$ingredient->id]['quantity'] += $requiredQuantity;
        }
    }

    private function activeVersion(Product $product)
    {
        return $product->recipeVersions()
            ->whereNull('effective_until')
            ->with('components.ingredient')
            ->first();
    }

    private function isMenuCategory(?string $category): bool
    {
        return in_array($category, ['burger', 'extra', 'combo', 'production_formula'], true);
    }

    private function recalculateParents(Product $ingredient, array $visited): void
    {
        if (in_array($ingredient->id, $visited, true)) {
            return;
        }

        $visited[] = $ingredient->id;
        $versions = ProductRecipeComponent::query()
            ->where('ingredient_product_id', $ingredient->id)
            ->whereHas('recipeVersion', fn ($query) => $query->whereNull('effective_until'))
            ->with(['recipeVersion.product', 'recipeVersion.components.ingredient'])
            ->get()
            ->pluck('recipeVersion')
            ->filter()
            ->unique('product_id');

        foreach ($versions as $version) {
            $parent = $version->product;
            if (!$parent || in_array($parent->id, $visited, true)) {
                continue;
            }

            $cost = $version->components->sum(fn ($component) =>
                (float) ($component->ingredient?->cost ?? 0) * (float) $component->maximum_quantity
            );
            $parent->update(['cost' => round($cost, 2)]);
            $this->recalculateParents($parent, $visited);
        }
    }

    private function validateIngredients(array $items, ?Product $product = null)
    {
        $ingredientIds = collect($items)->pluck('child_product_id')->map(fn ($id) => (int) $id);

        if ($ingredientIds->count() !== $ingredientIds->unique()->count()) {
            throw ValidationException::withMessages([
                'items' => 'No se puede repetir un ingrediente dentro de la misma receta.',
            ]);
        }

        $ingredients = Product::query()
            ->where('is_active', true)
            ->whereIn('id', $ingredientIds)
            ->get()
            ->keyBy('id');

        if ($ingredients->count() !== $ingredientIds->count()) {
            throw ValidationException::withMessages([
                'items' => 'Selecciona ingredientes que sigan activos en el catálogo.',
            ]);
        }

        foreach ($ingredients as $ingredient) {
            if ($this->isMenuCategory($ingredient->category)
                && $this->activeVersion($ingredient) === null
                && !ProductComponent::query()->where('parent_product_id', $ingredient->id)->exists()) {
                throw ValidationException::withMessages([
                    'items' => "El intermedio {$ingredient->name} no tiene una receta vigente.",
                ]);
            }
        }

        if ($product) {
            foreach ($ingredientIds as $ingredientId) {
                if ($this->recipeReaches((int) $ingredientId, (int) $product->id, [])) {
                    throw ValidationException::withMessages([
                        'items' => 'La receta genera una dependencia circular y no se puede publicar.',
                    ]);
                }
            }
        }

        return $ingredients;
    }

    private function recipeReaches(int $sourceProductId, int $targetProductId, array $visited): bool
    {
        if ($sourceProductId === $targetProductId) {
            return true;
        }

        if (in_array($sourceProductId, $visited, true)) {
            return false;
        }

        $visited[] = $sourceProductId;
        $versionIngredientIds = ProductRecipeComponent::query()
            ->whereHas('recipeVersion', fn ($query) => $query
                ->where('product_id', $sourceProductId)
                ->whereNull('effective_until'))
            ->pluck('ingredient_product_id');
        $legacyIngredientIds = ProductComponent::query()
            ->where('parent_product_id', $sourceProductId)
            ->pluck('child_product_id');

        foreach ($versionIngredientIds->merge($legacyIngredientIds)->unique() as $ingredientId) {
            if ($this->recipeReaches((int) $ingredientId, $targetProductId, $visited)) {
                return true;
            }
        }

        return false;
    }

    private function calculateCost(array $items, $ingredients): float
    {
        $cost = 0;

        foreach ($items as $item) {
            $ingredient = $ingredients->get((int) $item['child_product_id']);
            $cost += (float) $ingredient->cost * (float) $item['maximum_quantity'];
        }

        return round($cost, 2);
    }

    private function publishVersion(Product $product, array $data, $ingredients, int $versionNumber): void
    {
        $version = $product->recipeVersions()->create([
            'version_number' => $versionNumber,
            'effective_from' => $data['valid_from'],
        ]);

        ProductComponent::query()->where('parent_product_id', $product->id)->delete();

        foreach ($data['items'] as $item) {
            $ingredientId = (int) $item['child_product_id'];
            $maximumQuantity = (float) $item['maximum_quantity'];

            $version->components()->create([
                'ingredient_product_id' => $ingredientId,
                'minimum_quantity' => $item['minimum_quantity'],
                'maximum_quantity' => $maximumQuantity,
            ]);

            ProductComponent::create([
                'parent_product_id' => $product->id,
                'child_product_id' => $ingredientId,
                'quantity' => $maximumQuantity,
            ]);
        }
    }
}