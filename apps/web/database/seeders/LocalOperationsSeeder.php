<?php

namespace Database\Seeders;

use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseDetail;
use App\Models\PurchasePayment;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleLotConsumption;
use App\Models\SalePayment;
use App\Models\SaleRecipeConsumption;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Services\InventoryLotService;
use App\Services\MenuRecipeService;
use App\Services\StockService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class LocalOperationsSeeder extends Seeder
{
    public function run(): void
    {
        $this->ensureLocalDatabase();

        DB::transaction(function () {
            if (Setting::where('key', 'local_initial_data_loaded')->exists()) {
                return;
            }

            $admin = User::where('email', 'admin@owens.com')->firstOrFail();
            $cashier = User::where('email', 'cajero@owens.com')->firstOrFail();

            Auth::login($admin);

            try {
                $suppliers = $this->createSuppliers();
                $ingredients = $this->createIngredients($admin);
                $this->createPurchases($suppliers, $ingredients, $admin);

                Setting::firstOrCreate(
                    ['key' => 'manage_stock'],
                    ['value' => 'true']
                );

                $recipes = app(MenuRecipeService::class);
                $stockService = app(StockService::class);
                $menuProducts = $this->createMenu($recipes, $ingredients);
                $this->createSales($recipes, $stockService, $menuProducts, $cashier);
                Setting::create(['key' => 'local_initial_data_loaded', 'value' => 'true']);
            } finally {
                Auth::logout();
            }
        });
    }

    private function ensureLocalDatabase(): void
    {
        if (!app()->environment('local', 'testing')) {
            throw new \RuntimeException('La carga de datos iniciales solo está habilitada en entornos local o de pruebas.');
        }

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            throw new \RuntimeException('Los datos iniciales solo se pueden cargar en SQLite local.');
        }

        $database = $connection->getDatabaseName();
        if (app()->environment('testing') && $database === ':memory:') {
            return;
        }

        $expectedPath = realpath(database_path('database.sqlite'));
        $databasePath = realpath($database);
        if ($expectedPath === false || $databasePath !== $expectedPath) {
            throw new \RuntimeException('Los datos iniciales solo admiten apps/web/database/database.sqlite.');
        }
    }

    private function createSuppliers(): array
    {
        return [
            'meat' => Supplier::create([
                'name' => 'Carnes y Chacinados (Ejemplo local)',
                'contact_info' => 'Proveedor ficticio de carga inicial local; reemplazar antes de operar.',
            ]),
            'bakery' => Supplier::create([
                'name' => 'Panificados y Lácteos (Ejemplo local)',
                'contact_info' => 'Proveedor ficticio de carga inicial local; reemplazar antes de operar.',
            ]),
            'produce' => Supplier::create([
                'name' => 'Verdulería (Ejemplo local)',
                'contact_info' => 'Proveedor ficticio de carga inicial local; reemplazar antes de operar.',
            ]),
            'drinks' => Supplier::create([
                'name' => 'Bebidas y Almacén (Ejemplo local)',
                'contact_info' => 'Proveedor ficticio de carga inicial local; reemplazar antes de operar.',
            ]),
        ];
    }

    private function createIngredients(User $admin): array
    {
        $definitions = [
            'beef' => ['Medallón de carne', 'kg', 'g', 1000, 7],
            'bun' => ['Pan de hamburguesa', 'unidad', 'unidad', 1, 5],
            'cheddar' => ['Feta de cheddar', 'unidad', 'unidad', 1, 30],
            'bacon' => ['Panceta', 'kg', 'g', 1000, 14],
            'fries' => ['Papas fritas', 'kg', 'g', 1000, 30],
            'garlic_sauce' => ['Salsa de ajo', 'kg', 'g', 1000, 30],
            'coca_cola' => ['Lata de Coca Cola 354 ml', 'unidad', 'unidad', 1, 180],
            'onions' => ['Cebolla caramelizada', 'kg', 'g', 1000, 14],
            'crispy_onions' => ['Cebolla crispy', 'kg', 'g', 1000, 30],
        ];

        $ingredients = [];
        foreach ($definitions as $key => [$name, $purchaseUnit, $baseUnit, $conversionFactor, $shelfLife]) {
            $ingredients[$key] = Product::create([
                'name' => $name,
                'price' => 0,
                'cost' => 0,
                'stock' => 0,
                'type' => 'supply',
                'category' => 'other',
                'purchase_unit' => $purchaseUnit,
                'usage_unit' => $baseUnit,
                'conversion_factor' => $conversionFactor,
                'usage_factor' => 1,
                'base_unit' => $baseUnit,
                'shelf_life_days' => $shelfLife,
                'is_active' => true,
                'user_id' => $admin->id,
            ]);
        }

        return $ingredients;
    }

    private function createPurchases(array $suppliers, array $ingredients, User $admin): void
    {
        $purchases = [
            [
                'supplier' => 'meat',
                'days_ago' => 1,
                'items' => [
                    ['ingredient' => 'beef', 'quantity' => 12, 'unit_cost' => 12000, 'expiration_days' => 7],
                    ['ingredient' => 'bacon', 'quantity' => 4, 'unit_cost' => 15000, 'expiration_days' => 14],
                ],
            ],
            [
                'supplier' => 'bakery',
                'days_ago' => 2,
                'items' => [
                    ['ingredient' => 'bun', 'quantity' => 120, 'unit_cost' => 650, 'expiration_days' => 5],
                    ['ingredient' => 'cheddar', 'quantity' => 180, 'unit_cost' => 400, 'expiration_days' => 30],
                ],
            ],
            [
                'supplier' => 'produce',
                'days_ago' => 1,
                'items' => [
                    ['ingredient' => 'fries', 'quantity' => 15, 'unit_cost' => 2500, 'expiration_days' => 30],
                    ['ingredient' => 'onions', 'quantity' => 3, 'unit_cost' => 2200, 'expiration_days' => 14],
                    ['ingredient' => 'crispy_onions', 'quantity' => 1, 'unit_cost' => 5500, 'expiration_days' => 30],
                ],
            ],
            [
                'supplier' => 'drinks',
                'days_ago' => 3,
                'items' => [
                    ['ingredient' => 'garlic_sauce', 'quantity' => 5, 'unit_cost' => 4000, 'expiration_days' => 30],
                    ['ingredient' => 'coca_cola', 'quantity' => 48, 'unit_cost' => 1200, 'expiration_days' => 180],
                ],
            ],
        ];

        $stockService = app(StockService::class);
        $inventoryLotService = app(InventoryLotService::class);

        foreach ($purchases as $purchaseData) {
            $totalCost = collect($purchaseData['items'])
                ->sum(fn ($item) => $item['quantity'] * $item['unit_cost']);
            $purchaseDate = now()->subDays($purchaseData['days_ago'])->setTime(9, 0);
            $purchase = Purchase::create([
                'supplier_id' => $suppliers[$purchaseData['supplier']]->id,
                'total_cost' => $totalCost,
                'date' => $purchaseDate,
                'user_id' => $admin->id,
                'payment_method' => 'transfer',
            ]);

            PurchasePayment::create([
                'purchase_id' => $purchase->id,
                'payment_method' => 'transfer',
                'amount' => $totalCost,
            ]);

            foreach ($purchaseData['items'] as $item) {
                $product = $ingredients[$item['ingredient']];
                $lineTotal = $item['quantity'] * $item['unit_cost'];
                $baseQuantity = $stockService->addStock($product, $item['quantity'], $item['unit_cost']);
                $detail = PurchaseDetail::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $product->id,
                    'quantity' => $item['quantity'],
                    'base_quantity' => $baseQuantity,
                    'expiration_date' => $purchaseDate->copy()->addDays($item['expiration_days'])->toDateString(),
                    'unit_cost' => $item['unit_cost'],
                    'total_cost' => $lineTotal,
                ]);

                $inventoryLotService->createLot(
                    $product->fresh(),
                    $baseQuantity,
                    'purchase',
                    $detail->expiration_date?->toDateString(),
                    $lineTotal / $baseQuantity,
                    [
                        'purchase_detail_id' => $detail->id,
                        'manufactured_at' => $purchaseDate->toDateString(),
                    ],
                    [
                        'movement_type' => 'purchase',
                        'reference_type' => 'purchase',
                        'reference_id' => $purchase->id,
                        'user_id' => $admin->id,
                        'reason' => 'Recepción de compra de ejemplo #' . $purchase->id . '.',
                    ]
                );
            }
        }
    }

    private function createMenu(MenuRecipeService $recipes, array $ingredients): array
    {
        $menuProducts = [];
        $burgerTypes = [
            'cheese' => 'Cheese Burger',
            'bacon' => 'Bacon Burger',
            'bacon_crispy' => 'Bacon Crispy',
            'american' => 'American Burger',
        ];
        $sizes = [
            ['Simple', 1, 8500],
            ['Doble', 2, 11500],
            ['Triple', 3, 14500],
        ];

        foreach ($burgerTypes as $typeKey => $typeName) {
            foreach ($sizes as [$sizeName, $pattyCount, $basePrice]) {
                $components = [
                    'bun' => 1,
                    'beef' => 100 * $pattyCount,
                    'cheddar' => $pattyCount,
                    'fries' => 120,
                    'garlic_sauce' => 25,
                ];

                if ($typeKey === 'bacon') {
                    $components['bacon'] = 20 * $pattyCount;
                } elseif ($typeKey === 'bacon_crispy') {
                    $components['bacon'] = 20 * $pattyCount;
                    $components['crispy_onions'] = 10;
                } elseif ($typeKey === 'american') {
                    $components['onions'] = 25;
                }

                $price = $basePrice + match ($typeKey) {
                    'bacon' => 1500,
                    'bacon_crispy' => 2000,
                    'american' => 1000,
                    default => 0,
                };
                $key = $typeKey . '_' . strtolower($sizeName);
                $menuProducts[$key] = $this->publishMenuProduct(
                    $recipes,
                    $typeName . ' - ' . $sizeName,
                    'burger',
                    $price,
                    $components,
                    $ingredients
                );
            }
        }

        $extras = [
            'extra_fries' => ['Extra Papas', 'fries', 150, 1500],
            'extra_bacon' => ['Extra Bacon', 'bacon', 30, 1800],
            'extra_cheddar' => ['Extra Cheddar', 'cheddar', 1, 1300],
            'extra_coke' => ['Lata de Coca Cola', 'coca_cola', 1, 2200],
            'extra_garlic_sauce' => ['Extra Salsa de Ajo', 'garlic_sauce', 30, 800],
        ];
        foreach ($extras as $key => [$name, $ingredient, $quantity, $price]) {
            $menuProducts[$key] = $this->publishMenuProduct(
                $recipes,
                $name,
                'extra',
                $price,
                [$ingredient => $quantity],
                $ingredients
            );
        }

        $comboDefinitions = [
            'combo_1' => ['Combo 1 - Cheese Simple x2', 17500, ['cheese_simple' => 2, 'coca_cola' => 1]],
            'combo_2' => ['Combo 2 - Cheese Simple x3', 29500, ['cheese_simple' => 3, 'coca_cola' => 3]],
            'combo_3' => ['Combo 3 - Bacon Doble x2', 19500, ['bacon_doble' => 2, 'coca_cola' => 1]],
            'combo_4' => ['Combo 4 - American Doble', 10500, ['american_doble' => 1, 'coca_cola' => 1]],
            'combo_5' => ['Combo 5 - Bacon Simple', 9500, ['bacon_simple' => 1, 'coca_cola' => 1]],
        ];
        $productsByKey = array_merge($ingredients, $menuProducts);
        foreach ($comboDefinitions as $key => [$name, $price, $components]) {
            $menuProducts[$key] = $this->publishMenuProduct(
                $recipes,
                $name,
                'combo',
                $price,
                $components,
                array_merge($productsByKey, $menuProducts)
            );
        }

        return $menuProducts;
    }

    private function publishMenuProduct(
        MenuRecipeService $recipes,
        string $name,
        string $category,
        float $price,
        array $components,
        array $productsByKey
    ): Product {
        $items = [];
        foreach ($components as $key => $quantity) {
            $items[] = [
                'child_product_id' => $productsByKey[$key]->id,
                'minimum_quantity' => $quantity,
                'maximum_quantity' => $quantity,
            ];
        }

        return $recipes->create([
            'name' => $name,
            'category' => $category,
            'price' => $price,
            'shelf_life_days' => in_array($category, ['burger', 'extra', 'production_formula'], true) ? 1 : null,
            'valid_from' => now()->toDateString(),
            'items' => $items,
        ]);
    }

    private function createSales(
        MenuRecipeService $recipes,
        StockService $stockService,
        array $products,
        User $admin
    ): void {
        $cashRegister = CashRegister::create([
            'user_id' => $admin->id,
            'opening_amount' => 20000,
            'status' => 'open',
            'opened_at' => now()->startOfDay()->addHours(9),
        ]);

        $orders = [
            ['time' => [11, 10], 'payment' => 'cash', 'items' => ['cheese_simple' => 1, 'extra_bacon' => 1]],
            ['time' => [12, 20], 'payment' => 'transfer', 'items' => ['combo_4' => 1]],
            ['time' => [13, 5], 'payment' => 'cash', 'items' => ['bacon_doble' => 1]],
        ];

        foreach ($orders as $order) {
            $saleItems = [];
            $total = 0;
            foreach ($order['items'] as $productKey => $quantity) {
                $product = $products[$productKey];
                $subtotal = (float) $product->price * $quantity;
                $saleItems[] = [
                    'product' => $product,
                    'quantity' => $quantity,
                    'subtotal' => $subtotal,
                ];
                $total += $subtotal;
            }

            $saleDate = now()->startOfDay()->setTime($order['time'][0], $order['time'][1]);
            $sale = Sale::create([
                'sale_date' => $saleDate,
                'total_price' => $total,
                'user_id' => $admin->id,
                'cash_session_id' => $cashRegister->id,
                'payment_method' => $order['payment'],
            ]);

            foreach ($saleItems as $item) {
                /** @var Product $product */
                $product = $item['product'];
                $recipe = $recipes->applyRecipeForSale(
                    $product,
                    $item['quantity'],
                    $stockService,
                    true,
                    [
                        'movement_type' => 'sale',
                        'reference_type' => 'sale',
                        'reference_id' => $sale->id,
                        'user_id' => $admin->id,
                        'reason' => 'Consumo por venta de ejemplo #' . $sale->id . '.',
                    ]
                );
                $detail = SaleDetail::create([
                    'sale_id' => $sale->id,
                    'product_id' => $product->id,
                    'price' => $product->price,
                    'quantity' => $item['quantity'],
                    'subtotal' => $item['subtotal'],
                    'cost' => $product->cost,
                    'recipe_version_id' => $recipe['recipe_version_id'],
                ]);

                foreach ($recipe['consumptions'] as $consumption) {
                    SaleRecipeConsumption::create([
                        'sale_detail_id' => $detail->id,
                        'ingredient_product_id' => $consumption['ingredient_product_id'],
                        'quantity' => $consumption['quantity'],
                    ]);

                    foreach ($consumption['lot_allocations'] as $allocation) {
                        SaleLotConsumption::create([
                            'sale_detail_id' => $detail->id,
                            'inventory_lot_id' => $allocation['inventory_lot_id'],
                            'quantity' => $allocation['quantity'],
                        ]);
                    }
                }
            }

            SalePayment::create([
                'sale_id' => $sale->id,
                'payment_method' => $order['payment'],
                'amount' => $total,
            ]);

            if ($order['payment'] === 'cash') {
                CashMovement::create([
                    'cash_session_id' => $cashRegister->id,
                    'type' => 'sale',
                    'amount' => $total,
                    'description' => 'Venta de ejemplo #' . $sale->id,
                    'related_id' => $sale->id,
                    'related_type' => Sale::class,
                ]);
            }
        }
    }
}