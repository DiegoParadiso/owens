<?php

namespace App\Http\Controllers;

use App\Models\LogStock;
use App\Models\Product;
use App\Services\MenuRecipeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;


class ProductController extends Controller
{
    private const MENU_CATEGORIES = ['burger', 'extra', 'combo', 'production_formula'];
    public function index(Request $request)
    {
        $this->authorizeCatalogManagement();
        $title = 'Inventario';
        $subtitle = 'Gestión de Productos';
        
        $search = $request->input('search');
        $perPage = $request->input('per_page', 10);

        $products = Product::where('is_active', true)
            ->whereIn('type', ['single', 'supply'])
            ->where(function ($query) {
                $query->whereNotIn('category', self::MENU_CATEGORIES)
                      ->orWhereNull('category');
            });
        
        if ($search) {
            $products->where(function($q) use ($search) {
                $q->where('name', 'ILIKE', '%' . $search . '%')
                  ->orWhere('price', 'ILIKE', '%' . $search . '%');
            });
        }

        $products = $products->latest()
            ->paginate($perPage)
            ->withQueryString();

        return \Inertia\Inertia::render('Products/Index', compact('title', 'subtitle', 'products'));
    }
    public function indexMenu(Request $request)
    {
        $this->authorizeMenuManagement();

        $title = 'Menú';
        $subtitle = 'Gestión del menú y recetas';
        $filters = $request->validate([
            'category' => ['nullable', Rule::in(self::MENU_CATEGORIES)],
            'search' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|in:10,25,50',
        ]);
        $category = $filters['category'] ?? 'burger';
        $search = trim($filters['search'] ?? '');

        $products = Product::query()
            ->where('category', $category)
            ->when($search !== '', fn ($query) => $query->whereRaw('LOWER(name) LIKE ?', ['%' . mb_strtolower($search) . '%']))
            ->with(['recipeVersions' => fn ($query) => $query
                ->whereNull('effective_until')
                ->with('components.ingredient')])
            ->orderBy('name')
            ->paginate($filters['per_page'] ?? 10)
            ->withQueryString();

        $products->through(function (Product $product) {
            $version = $product->recipeVersions->first();

            return [
                'id' => $product->id,
                'name' => $product->name,
                'category' => $product->category,
                'price' => $product->price,
                'cost' => $product->cost,
                'shelf_life_days' => $product->shelf_life_days,
                'is_active' => $product->is_active,
                'active_version_number' => $version?->version_number,
                'valid_from' => $version?->effective_from?->toDateString(),
                'components' => $version?->components->map(fn ($component) => [
                    'child_product_id' => $component->ingredient_product_id,
                    'minimum_quantity' => $component->minimum_quantity,
                    'maximum_quantity' => $component->maximum_quantity,
                ])->values() ?? collect(),
            ];
        });

        $supplies = Product::query()
            ->where('is_active', true)
            ->whereIn('type', ['single', 'supply'])
            ->orderBy('name')
            ->get(['id', 'name', 'cost', 'base_unit', 'type', 'category']);

        return \Inertia\Inertia::render('Menu/Index', compact('title', 'subtitle', 'products', 'supplies', 'category', 'search'));
    }
    public function create()
    {
        $this->authorizeCatalogManagement();
        $title = 'Producto';
        $subtitle = 'Crear';
        return view('admin.product.create', compact('title', 'subtitle'));
    }
    public function store(Request $request, \App\Services\InventoryLotService $inventoryLotService)
    {
        $this->authorizeCatalogManagement();
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'nullable|numeric|min:0',
            'stock' => 'required|integer|min:0',
            'type' => 'nullable|in:single,supply',
            'purchase_unit' => 'nullable|string|max:50',
            'usage_unit' => 'nullable|string|max:50',
            'conversion_factor' => 'nullable|numeric|gt:0|decimal:0,4|max:999999.9999',
            'base_unit' => 'nullable|string|max:50',
            'usage_factor' => 'nullable|numeric|gt:0|decimal:0,4|max:999999.9999',
            'shelf_life_days' => 'nullable|integer|min:1|max:3650',
        ], [
            'name.required' => 'El nombre del producto es obligatorio.',
            'price.numeric' => 'El precio debe ser un número.',
            'stock.required' => 'El stock es obligatorio.',
            'stock.integer' => 'El stock debe ser un número entero.',
        ]);
        
        $validated['type'] = $request->input('type', 'single');
        if ($validated['type'] === 'supply') {
            $validated['price'] = 0;
        }
        $validated['user_id'] = auth()->id();
        
        $validated['price'] = $validated['price'] ?? 0;
        $validated['conversion_factor'] = $validated['conversion_factor'] ?? 1;
        $validated['usage_factor'] = $validated['usage_factor'] ?? 1;
        
        \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $inventoryLotService) {
            $product = Product::create($validated);
            $inventoryLotService->createOpeningLot($product);
        });
        
        return redirect()->route('product.index');
    }

    public function edit($id)
    {
        $this->authorizeCatalogManagement();
        $title = 'Producto';
        $subtitle = 'Editar';
        $product = Product::where('is_active', true)->findOrFail($id);

        return view('admin.product.edit', compact('title', 'subtitle', 'product'));
    }
    public function update(Request $request, Product $product)
    {
        $this->authorizeCatalogManagement();
        abort_unless($product->is_active, 404);
        $validate = $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'nullable|numeric|min:0',
            'stock' => 'required|numeric|min:0',
            'purchase_unit' => 'nullable|string|max:50',
            'usage_unit' => 'nullable|string|max:50',
            'conversion_factor' => 'nullable|numeric|gt:0|decimal:0,4|max:999999.9999',
            'base_unit' => 'nullable|string|max:50',
            'usage_factor' => 'nullable|numeric|gt:0|decimal:0,4|max:999999.9999',
            'shelf_life_days' => 'nullable|integer|min:1|max:3650',
        ], [
            'name.required' => 'El nombre del producto es obligatorio.',
            'price.numeric' => 'El precio debe ser un número.',
            'stock.required' => 'El stock es obligatorio.',
        ]);

        if ((int) $validate['stock'] !== (int) $product->stock) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'stock' => 'El stock no se modifica desde la ficha del producto; registra el movimiento de inventario correspondiente.',
            ]);
        }
        
        $validate['user_id'] = Auth::user()->id;
        
        // If type is supply (we might need to check current type if not in request, but usually it is)
        // Actually, type is not in validation for update, so we assume it's not changing or we should check.
        // If we want to support changing type, we should add it.
        // For now, let's just check if price is null, it's fine.
        // But if the user explicitly sends empty price, we should save it as null.
        
        // Explicitly handle null values for numeric fields that can't be null in DB
        $validate['price'] = $validate['price'] ?? 0;
        $validate['conversion_factor'] = $validate['conversion_factor'] ?? $product->conversion_factor ?? 1;
        $validate['usage_factor'] = $validate['usage_factor'] ?? $product->usage_factor ?? 1;
        unset($validate['stock']);
        
        $product->update($validate);
        
        return redirect()->route('product.index');
    }

    public function destroy($id, MenuRecipeService $menuRecipeService)
    {
        $this->authorizeCatalogManagement();
        $product = Product::findOrFail($id);
        abort_if(in_array($product->category, self::MENU_CATEGORIES, true), 404);

        $menuRecipeService->deactivate($product);

        return redirect()->route('product.index')->with('success', 'Producto inactivado; se conservaron el historial y las transacciones.');
    }
    public function addStock(Request $request, $id, \App\Services\InventoryLotService $inventoryLotService)
    {
        $this->authorizeCatalogManagement();
        $validated = $request->validate([
            'stock' => 'required|integer|min:1|max:2147483647',
            'reason' => 'nullable|string|max:255',
        ], [
            'stock.required' => 'La cantidad de stock es obligatoria.',
            'stock.integer' => 'El stock debe ser un número entero.',
        ]);

        \Illuminate\Support\Facades\DB::transaction(function () use ($id, $validated, $inventoryLotService) {
            $product = Product::where('is_active', true)->whereKey($id)->lockForUpdate()->firstOrFail();
            $quantity = (int) $validated['stock'];
            if ((int) $product->stock > 2147483647 - $quantity) {
                throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'La cantidad supera el máximo de stock permitido.']);
            }

            $product->increment('stock', $quantity);
            $product->refresh();
            $inventoryLotService->createLot(
                $product,
                $quantity,
                'manual_receipt',
                null,
                (float) ($product->cost ?? 0),
                [],
                [
                    'movement_type' => 'receipt',
                    'user_id' => Auth::id(),
                    'reason' => trim($validated['reason'] ?? '') ?: 'Ingreso manual de stock.',
                ]
            );
        });

        return response()->json(['status' => 200, 'message' => 'Stock agregado y registrado en el kardex.']);
    }
    /*
    public function logProduct()
    {
        $title = 'Producto';
        $subtitle = 'Historial de Productos';
        $products = LogStock::join('products', 'log_stocks.product_id', '=', 'products.id')
            ->join('users', 'log_stocks.user_id', '=', 'users.id')
            ->select('log_stocks.quantity', 'log_stocks.created_at', 'products.name', 'users.name')->get();
        return view('admin.product.logproduct', compact('title', 'subtitle', 'products'));
    }
    */


    public function createCombo()
    {
        $title = 'Producto';
        $subtitle = 'Crear Combo';
        $this->authorizeCatalogManagement();
        $products = Product::where('type', 'single')->where('is_active', true)->get();
        return view('admin.product.create_combo', compact('title', 'subtitle', 'products'));
    }

    public function storeMenu(Request $request, MenuRecipeService $menuRecipeService)
    {
        $this->authorizeMenuManagement();
        $validated = $this->validateMenuData($request);
        $product = $menuRecipeService->create($validated);

        return redirect()->route('product.indexMenu', ['category' => $product->category]);
    }

    public function updateMenu(Request $request, $id, MenuRecipeService $menuRecipeService)
    {
        $this->authorizeMenuManagement();
        $product = Product::query()
            ->whereIn('category', self::MENU_CATEGORIES)
            ->where('is_active', true)
            ->findOrFail($id);
        $validated = $this->validateMenuData($request, $product);
        $menuRecipeService->update($product, $validated);

        return redirect()->route('product.indexMenu', ['category' => $validated['category']]);
    }

    public function destroyMenu($id, MenuRecipeService $menuRecipeService)
    {
        $this->authorizeMenuManagement();
        $product = Product::query()->whereIn('category', self::MENU_CATEGORIES)->findOrFail($id);
        $menuRecipeService->deactivate($product);

        return redirect()->route('product.indexMenu', ['category' => $product->category]);
    }

    private function authorizeMenuManagement(): void
    {
        $this->authorizeCatalogManagement();
    }

    private function authorizeCatalogManagement(): void
    {
        abort_unless(in_array(Auth::user()->role, ['admin', 'owner', 'encargado'], true), 403);
    }

    private function validateMenuData(Request $request, ?Product $product = null): array
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255', Rule::unique('products', 'name')->ignore($product?->id)],
            'price' => 'nullable|numeric|min:0|max:99999999.99',
            'shelf_life_days' => 'nullable|integer|min:1|max:3650',
            'category' => ['required', Rule::in(self::MENU_CATEGORIES)],
            'valid_from' => 'required|date',
            'items' => 'required|array|min:1',
            'items.*.child_product_id' => 'required|integer|distinct|exists:products,id',
            'items.*.minimum_quantity' => 'required|numeric|min:0|decimal:0,4|max:999999.9999',
            'items.*.maximum_quantity' => 'required|numeric|gt:0|decimal:0,4|max:999999.9999',
        ], [
            'name.required' => 'El nombre del ítem es obligatorio.',
            'name.unique' => 'Ya existe un ítem con ese nombre en el catálogo.',
            'valid_from.required' => 'La fecha de inicio de vigencia es obligatoria.',
            'items.required' => 'La receta debe contener al menos un ingrediente.',
            'items.min' => 'La receta debe contener al menos un ingrediente.',
            'items.*.child_product_id.distinct' => 'No se puede repetir un ingrediente dentro de la receta.',
            'items.*.maximum_quantity.gt' => 'La cantidad máxima debe ser mayor que cero.',
        ]);

        $validator->after(function ($validator) use ($request) {
            if ($request->input('category') !== 'production_formula'
                && (!is_numeric($request->input('price')) || (float) $request->input('price') <= 0)) {
                $validator->errors()->add('price', 'El precio de venta debe ser mayor que cero para un producto comercializable.');
            }

            foreach ($request->input('items', []) as $index => $item) {
                if (isset($item['minimum_quantity'], $item['maximum_quantity'])
                    && is_numeric($item['minimum_quantity'])
                    && is_numeric($item['maximum_quantity'])
                    && (float) $item['minimum_quantity'] > (float) $item['maximum_quantity']) {
                    $validator->errors()->add("items.{$index}.minimum_quantity", 'La cantidad mínima no puede superar la cantidad máxima.');
                }

                foreach (['minimum_quantity', 'maximum_quantity'] as $quantityField) {
                    if (isset($item[$quantityField])
                        && is_numeric($item[$quantityField])
                        && abs((float) $item[$quantityField] - round((float) $item[$quantityField])) > 0.0000001) {
                        $validator->errors()->add("items.{$index}.{$quantityField}", 'La cantidad debe expresarse en unidades base enteras.');
                    }
                }
            }
        });

        return $validator->validate();
    }
}