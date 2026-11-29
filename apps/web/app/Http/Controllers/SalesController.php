<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\SaleDetail;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Product;
use App\Models\CashRegister;
use App\Models\CashMovement;
use App\Models\SaleRecipeConsumption;
use App\Services\MenuRecipeService;
use App\Models\SaleLotConsumption;
use App\Services\InventoryLotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SalesController extends Controller
{

    protected $stockService;
    protected $cashRegisterService;
    protected $afipService;
    protected $menuRecipeService;
    protected $inventoryLotService;

    public function __construct(
        \App\Services\StockService $stockService, 
        \App\Services\CashRegisterService $cashRegisterService,
        \App\Services\AfipService $afipService,
        MenuRecipeService $menuRecipeService,
        InventoryLotService $inventoryLotService
    )
    {
        $this->stockService = $stockService;
        $this->cashRegisterService = $cashRegisterService;
        $this->afipService = $afipService;
        $this->menuRecipeService = $menuRecipeService;
        $this->inventoryLotService = $inventoryLotService;
    }

    public function index(Request $request)
    {
        $perPage = $request->input('per_page', 10);
        
        $sales = Sale::with(['user', 'saleDetails.product', 'saleDetails.recipeVersion', 'payments'])
            ->latest()
            ->paginate($perPage)
            ->withQueryString();
        
        $manageStock = \App\Models\Setting::where('key', 'manage_stock')->value('value') ?? 'true';
        $products = $this->saleableProducts($manageStock)->orderBy('name')->get();
        
        return \Inertia\Inertia::render('Sales/Index', [
            'sales' => $sales,
            'products' => $products,
            'afip_config' => config('afip')
        ]);
    }

    public function create()
    {
        $manageStock = \App\Models\Setting::where('key', 'manage_stock')->value('value') ?? 'true';
        $products = $this->saleableProducts($manageStock)->orderBy('name')->get();
        return \Inertia\Inertia::render('Sales/Create', [
            'products' => $products
        ]);
    }


    public function store(Request $request)
    {
        $validate = $request->validate([
            'product_id' => 'required|array|min:1',
            'product_id.*' => ['required', 'integer', Rule::exists('products', 'id')->where('is_active', true)],
            'quantity' => 'required|array|min:1',
            'quantity.*' => 'required|integer|min:1',
            'payment_method' => 'required|in:cash,debit_card,credit_card,transfer,qr,multiple',
            'split_payments' => 'required_if:payment_method,multiple|array|min:1',
            'split_payments.*.method' => 'required_if:payment_method,multiple|in:cash,debit_card,credit_card,transfer,qr',
            'split_payments.*.amount' => 'required_if:payment_method,multiple|numeric|decimal:0,2|min:0.01',
        ], [
            'product_id.required' => 'Debes agregar al menos un producto.',
            'product_id.*.exists' => 'El producto seleccionado no está activo en el catálogo.',
            'payment_method.required' => 'Selecciona un método de pago.',
            'split_payments.required_if' => 'Debes especificar los pagos divididos.',
        ]);

        $productIds = array_values($validate['product_id']);
        $quantities = array_values($validate['quantity']);

        if (count($productIds) !== count($quantities)) {
            return redirect()->back()->withErrors([
                'quantity' => 'Debe indicar una cantidad por cada producto.',
            ]);
        }

        $products = Product::whereIn('id', $productIds)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');
        $saleItems = [];
        $totalCents = 0;

        foreach ($productIds as $index => $productId) {
            $product = $products->get((int) $productId);
            if (!$product) {
                return redirect()->back()->withErrors([
                    'product_id' => 'Uno de los productos seleccionados ya no está disponible.',
                ]);
            }

            if ($product->category === 'production_formula') {
                return redirect()->back()->withErrors([
                    'product_id' => 'Los intermedios elaborados solo pueden venderse como parte de un producto de menú.',
                ]);
            }

            $priceCents = (int) round((float) $product->price * 100);
            $subtotalCents = $priceCents * (int) $quantities[$index];
            $totalCents += $subtotalCents;

            $saleItems[] = [
                'product' => $product,
                'quantity' => (int) $quantities[$index],
                'price' => $priceCents / 100,
                'subtotal' => $subtotalCents / 100,
            ];
        }

        $totalPrice = $totalCents / 100;

        if ($request->payment_method === 'multiple') {
            $splitTotalCents = collect($validate['split_payments'])
                ->sum(fn ($payment) => (int) round((float) $payment['amount'] * 100));

            if ($splitTotalCents !== $totalCents) {
                return redirect()->back()->withErrors([
                    'split_payments' => 'La suma de los pagos divididos debe ser igual al total de la venta.',
                ]);
            }
        }

        DB::beginTransaction();

        try {
            $cashRegister = $this->cashRegisterService->getOpenRegister();

            // Data penjualan yang será será guardada
            $sale_data = [
                'sale_date' => now(),
                'user_id' => Auth::user()->id,
                'cash_session_id' => $cashRegister->id,
                'total_price' => $totalPrice,
                'payment_method' => $request->payment_method,
            ];

            $savedSale = Sale::create($sale_data);

            foreach ($saleItems as $item) {
                $product = $item['product'];
                $quantitySold = $item['quantity'];
                $directLotAllocations = [];

                try {
                    $manageStock = \App\Models\Setting::where('key', 'manage_stock')->value('value') ?? 'true';
                    $isMenu = in_array($product->category, ['burger', 'extra', 'combo', 'production_formula'], true);
                    $recipe = null;
                    if ($isMenu) {
                        $recipe = $this->menuRecipeService->applyRecipeForSale(
                            $product,
                            $quantitySold,
                            $this->stockService,
                            $manageStock === 'true',
                            [
                                'movement_type' => 'sale',
                                'reference_type' => 'sale',
                                'reference_id' => $savedSale->id,
                                'user_id' => Auth::id(),
                                'reason' => 'Consumo por venta #' . $savedSale->id . '.',
                            ]
                        );
                    } elseif ($manageStock === 'true' && $product->type === 'single') {
                        // Venta Directa
                        $directLotAllocations = $this->stockService->processStock($product, $quantitySold, 'deduct', [
                            'movement_type' => 'sale',
                            'reference_type' => 'sale',
                            'reference_id' => $savedSale->id,
                            'user_id' => Auth::id(),
                            'reason' => 'Consumo por venta #' . $savedSale->id . '.',
                        ]);
                    }
                } catch (\Exception $e) {
                    DB::rollBack();
                    return redirect()->back()->with('error', $e->getMessage());
                }

                $saleDetail = SaleDetail::create([
                    'sale_id' => $savedSale->id,
                    'product_id' => $product->id,
                    'price' => $item['price'],
                    'quantity' => $quantitySold,
                    'subtotal' => $item['subtotal'],
                    'cost' => $product->cost ?? 0, // SAVE HISTORICAL COST
                    'recipe_version_id' => $recipe['recipe_version_id'] ?? null,
                ]);

                foreach ($recipe['consumptions'] ?? [] as $consumption) {
                    SaleRecipeConsumption::create([
                        'sale_detail_id' => $saleDetail->id,
                        'ingredient_product_id' => $consumption['ingredient_product_id'],
                        'quantity' => $consumption['quantity'],
                    ]);

                    foreach ($consumption['lot_allocations'] as $allocation) {
                        SaleLotConsumption::create([
                            'sale_detail_id' => $saleDetail->id,
                            'inventory_lot_id' => $allocation['inventory_lot_id'],
                            'quantity' => $allocation['quantity'],
                        ]);
                    }
                }

                foreach ($directLotAllocations as $allocation) {
                    SaleLotConsumption::create([
                        'sale_detail_id' => $saleDetail->id,
                        'inventory_lot_id' => $allocation['lot']->id,
                        'quantity' => $allocation['quantity'],
                    ]);
                }
            }

            // Handle payments (split or single)
            if ($request->payment_method === 'multiple') {
                // Create sale payment records
                foreach ($validate['split_payments'] as $payment) {
                    SalePayment::create([
                        'sale_id' => $savedSale->id,
                        'payment_method' => $payment['method'],
                        'amount' => $payment['amount'],
                    ]);

                    // Only create cash movement for cash portions
                    if ($payment['method'] === 'cash') {
                        // Generate description with product names
                        $productNames = SaleDetail::where('sale_id', $savedSale->id)
                            ->join('products', 'sale_details.product_id', '=', 'products.id')
                            ->pluck('products.name')
                            ->implode(', ');

                        $this->cashRegisterService->recordMovement(
                            $payment['amount'], 
                            'sale', 
                            'Venta de ' . $productNames . ' (Pago parcial en efectivo)', 
                            $savedSale->id
                        );
                    }
                }
            } else {
                // Single payment method
                if ($request->payment_method === 'cash') {
                    // Generate description with product names
                    $productNames = SaleDetail::where('sale_id', $savedSale->id)
                        ->join('products', 'sale_details.product_id', '=', 'products.id')
                        ->pluck('products.name')
                        ->implode(', ');

                    $this->cashRegisterService->recordMovement(
                        $totalPrice,
                        'sale',
                        'Venta de ' . $productNames,
                        $savedSale->id
                    );
                }
            }

            DB::commit();

            // INTEGRACION AFIP: Intentar generar factura electrónica
            try {
                // Obtenemos el próximo número de comprobante para Factura C (Id: 11)
                $puntoVenta = 1; 
                $tipoCbte = 11; // Factura C
                $lastNro = $this->afipService->getLastVoucher($puntoVenta, $tipoCbte);
                $nextNro = $lastNro + 1;

                $afipData = [
                    'puntoVenta'     => $puntoVenta,
                    'tipoComprobante' => $tipoCbte,
                    'cbteNro'        => $nextNro,
                    'docTipo'        => 99, // Sin identificar (Consumidor Final)
                    'docNro'         => 0,
                    'total'          => $savedSale->total_price
                ];

                $afipResponse = $this->afipService->requestCAE($afipData);

                if ((string)$afipResponse->Resultado === 'A') {
                    $savedSale->update([
                        'afip_cae'         => (string)$afipResponse->CAE,
                        'afip_cae_fch_vto' => \Carbon\Carbon::createFromFormat('Ymd', (string)$afipResponse->CAEFchVto)->format('Y-m-d'),
                        'afip_cbte_nro'    => $nextNro,
                        'afip_cbte_tipo'   => $tipoCbte,
                        'afip_resultado'   => 'A'
                    ]);
                }
            } catch (\Exception $e) {
                // Si falla AFIP, logueamos pero no revertimos la venta (para no perder el registro local)
                \Log::error("Error AFIP en Venta #{$savedSale->id}: " . $e->getMessage());
            }

            return redirect()->route('sales.index')->with('highlight_id', $savedSale->id);
        } catch (\Exception $e) {
            DB::rollBack();
            if ($e->getMessage() === 'REGISTER_CLOSED') {
                return redirect()->back()->withErrors(['register_closed' => 'No hay caja abierta.']);
            }
            return response()->json(['status' => 500, 'message' => 'Ocurrió un error: ' . $e->getMessage()]);
        }
    }

    public function payCash($id)
    {
        $title = 'Ventas';
        $subtitle = 'Pago en Efectivo';
        $sale = Sale::find($id);
        $saleDetails = SaleDetail::join('products', 'sale_details.product_id', '=', 'products.id')
            ->where('sale_id', $id)->get();
        return view('admin.sales.pay_cash', compact('title', 'subtitle', 'sale', 'saleDetails'));
    }
    public function storeCashPayment(Request $request)
    {
        $validate = $request->validate([
            'amount_paid' => 'required',
        ], [
            'amount_paid.required' => 'El monto pagado es obligatorio.',
        ]);

        $saved = Payment::create([
            'sale_id' => $request->id,
            'payment_date' => date('Y-m-d H:i:s'),
            'amount_paid' => $request->amount_paid,
            'change' => $request->change,
            'payment_status' => 'Lunas',
            'payment_method' => 'Cash',
        ]);

        if ($saved) {
            return response()->json(['status' => 200, 'message' => 'Pago exitoso', 'id' => $request->id]);
        } else {
            return response()->json(['status' => 500, 'message' => 'Pago fallido']);
        }

    }
    public function receipt($id)
    {
        $sale = Sale::find($id);
        $saleDetails = SaleDetail::join('products', 'sale_details.product_id', '=', 'products.id')
            ->where('sale_id', $id)
            ->select('sale_details.*', 'products.name as product_name')
            ->get();
        $payment = Payment::where('sale_id', $id)->get();
        $amountPaid = 0;
        $change = 0;
        foreach ($payment as $item) {
            $amountPaid = $item->amount_paid;
            $change = $item->change;
        }
        return view('admin.sales.receipt', compact('sale', 'saleDetails', 'amountPaid', 'change'));
    }

    public function destroy($id)
    {
        try {
            DB::beginTransaction();
            
            $sale = Sale::whereKey($id)->lockForUpdate()->first();
            if (!$sale) {
                DB::rollBack();
                return redirect()->route('sales.index')->with('error', 'Venta no encontrada.');
            }

            // Restaurar stock y eliminar detalles
            $manageStock = \App\Models\Setting::where('key', 'manage_stock')->value('value') ?? 'true';
            $saleDetails = SaleDetail::with(['recipeConsumptions.ingredient', 'lotConsumptions'])->where('sale_id', $id)->get();
            foreach ($saleDetails as $detail) {
                $product = Product::find($detail->product_id);
                if ($manageStock === 'true') {
                    if ($detail->lotConsumptions->isNotEmpty()) {
                        $this->inventoryLotService->restoreAllocations($detail->lotConsumptions->map(fn ($consumption) => [
                            'inventory_lot_id' => $consumption->inventory_lot_id,
                            'quantity' => $consumption->quantity,
                        ])->all(), [
                            'movement_type' => 'sale_return',
                            'reference_type' => 'sale',
                            'reference_id' => $sale->id,
                            'user_id' => Auth::id(),
                            'reason' => 'Restitución por anulación de venta #' . $sale->id . '.',
                        ]);
                    } else {
                        foreach ($detail->recipeConsumptions as $consumption) {
                            $this->inventoryLotService->restoreUntrackedStock($consumption->ingredient, (int) $consumption->quantity, [
                                'reference_id' => $sale->id,
                                'reason' => 'Restitución de saldo legado por anulación de venta #' . $sale->id . '.',
                            ]);
                        }

                        if ($product) {
                            $isMenu = in_array($product->category, ['burger', 'extra', 'combo', 'production_formula'], true);
                            if (!$isMenu && $product->type === 'single') {
                                $this->inventoryLotService->restoreUntrackedStock($product, (int) $detail->quantity, [
                                    'reference_id' => $sale->id,
                                    'reason' => 'Restitución de saldo legado por anulación de venta #' . $sale->id . '.',
                                ]);
                            }
                        }
                    }
                }
                $detail->delete();
            }

            // Eliminar movimiento de caja si existe
            $this->cashRegisterService->deleteRelatedMovements('sale', $id);
            
            // Eliminar pagos si existen
            $sale->payments()->delete();
            
            // Eliminar la venta
            $sale->delete();
            
            DB::commit();
            return redirect()->route('sales.index')->with('success', 'Venta eliminada y stock restaurado.');
            
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->route('sales.index')->with('error', 'Error al eliminar la venta: ' . $e->getMessage());
        }
    }

    private function saleableProducts(string $manageStock)
    {
        return Product::query()
            ->where('is_active', true)
            ->where(function ($query) use ($manageStock) {
                $query->where(function ($menu) {
                    $menu->whereIn('category', ['burger', 'extra', 'combo'])
                        ->where(function ($recipe) {
                            $recipe->whereHas('recipeVersions', fn ($version) => $version->whereNull('effective_until'))
                                ->orWhereHas('components');
                        });
                })->orWhere(function ($single) use ($manageStock) {
                    $single->where('type', 'single');
                    if ($manageStock === 'true') {
                        $single->where('stock', '>', 0);
                    }
                });
            });
    }
}
