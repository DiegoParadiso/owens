<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Models\PurchaseDetail;
use App\Models\Supplier;
use App\Models\Product;
use App\Models\PurchasePayment;
use App\Models\CashRegister;
use App\Models\CashMovement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class PurchaseController extends Controller
{
    protected $stockService;
    protected $cashRegisterService;
    protected $inventoryLotService;

    public function __construct(
        \App\Services\StockService $stockService,
        \App\Services\CashRegisterService $cashRegisterService,
        \App\Services\InventoryLotService $inventoryLotService
    )
    {
        $this->stockService = $stockService;
        $this->cashRegisterService = $cashRegisterService;
        $this->inventoryLotService = $inventoryLotService;
    }

    public function index(Request $request)
    {
        $title = 'Compras';
        $subtitle = 'Listado de Compras';
        
        $perPage = $request->input('per_page', 10);
        
        $purchases = Purchase::with(['supplier', 'details.product', 'details.inventoryLot', 'user'])
            ->latest()
            ->paginate($perPage)
            ->withQueryString();

        $suppliers = Supplier::all();
        $products = Product::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNotIn('category', ['burger', 'extra', 'combo', 'production_formula'])
                ->orWhereNull('category'))
            ->orderBy('name')
            ->get();

        return Inertia::render('Purchases/Index', compact('title', 'subtitle', 'purchases', 'suppliers', 'products'));
    }

    public function create()
    {
        $suppliers = Supplier::all();
        $products = Product::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNotIn('category', ['burger', 'extra', 'combo', 'production_formula'])
                ->orWhereNull('category'))
            ->orderBy('name')
            ->get();
        return \Inertia\Inertia::render('Purchases/Create', [
            'suppliers' => $suppliers,
            'products' => $products
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'supplier_id' => 'nullable|exists:suppliers,id',
            'date' => 'required|date',
            'product_id' => 'required|array',
            'product_id.*' => ['nullable', Rule::exists('products', 'id')
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNotIn('category', ['burger', 'extra', 'combo', 'production_formula'])
                    ->orWhereNull('category'))],
            'product_name' => 'array',
            'product_name.*' => 'nullable|string|max:255|required_without:product_id.*',
            'sale_price' => 'array',
            'sale_price.*' => 'nullable|numeric|min:0',
            'quantity' => 'required|array|min:1',
            'quantity.*' => 'required|integer|min:1',
            'expiration_date' => 'nullable|array',
            'expiration_date.*' => 'nullable|date|after_or_equal:date',
            'unit_cost' => 'required|array',
            'unit_cost.*' => 'numeric|min:0',
            'payment_method' => 'required',
            'split_payments' => 'nullable|array|required_if:payment_method,multiple',
            'split_payments.*.method' => 'required_if:payment_method,multiple|in:cash,debit_card,credit_card,transfer,qr',
            'split_payments.*.amount' => 'required_if:payment_method,multiple|numeric|min:0.01',
        ], [
            'date.required' => 'La fecha es obligatoria.',
            'product_id.required' => 'Debes agregar productos.',
            'quantity.required' => 'La cantidad es obligatoria.',
            'unit_cost.required' => 'El costo unitario es obligatorio.',
            'payment_method.required' => 'El método de pago es obligatorio.',
        ]);

        try {
            DB::beginTransaction();

            $total_cost = 0;
            foreach ($request->quantity as $key => $qty) {
                $total_cost += $qty * $request->unit_cost[$key];
            }

            $purchase = Purchase::create([
                'supplier_id' => $request->supplier_id,
                'date' => $request->date,
                'total_cost' => $total_cost,
                'user_id' => Auth::id(),
                'payment_method' => $request->payment_method,
            ]);

            // Handle payments (split or single)
            if ($request->payment_method === 'multiple' && $request->has('split_payments')) {
                // Validate that split payments sum equals total
                $splitTotal = collect($request->split_payments)->sum('amount');
                // Allow small floating point difference
                if (abs($splitTotal - $total_cost) > 0.01) {
                    DB::rollBack();
                    return redirect()->back()->with('error', 'La suma de los pagos divididos debe ser igual al total de la compra');
                }

                foreach ($request->split_payments as $payment) {
                    PurchasePayment::create([
                        'purchase_id' => $purchase->id,
                        'payment_method' => $payment['method'],
                        'amount' => $payment['amount'],
                    ]);

                    // Only create cash movement for cash portions
                    if ($payment['method'] === 'cash') {
                        $this->cashRegisterService->recordMovement(
                            $payment['amount'],
                            'purchase',
                            'Compra #' . $purchase->id . ' (Pago parcial en efectivo)',
                            $purchase->id
                        );
                    }
                }
            } else {
                // Single payment method
                if ($request->payment_method === 'cash') {
                    $this->cashRegisterService->recordMovement(
                        $total_cost,
                        'purchase',
                        'Compra #' . $purchase->id,
                        $purchase->id
                    );
                }
            }

            foreach ($request->product_id as $key => $productId) {
                $qty = $request->quantity[$key]; // Quantity in Purchase Units (e.g., Packs)
                $cost = $request->unit_cost[$key]; // Cost per Purchase Unit

                // If product_id is null, create new product
                if (!$productId) {
                    $newProduct = Product::create([
                        'name' => $request->product_name[$key],
                        'price' => ($request->product_type[$key] ?? 'single') === 'supply' ? 0 : ($request->sale_price[$key] ?? 0),
                        'stock' => 0, // Will be updated below
                        'cost' => 0, // Will be updated below
                        'type' => $request->product_type[$key] ?? 'supply',
                        'user_id' => Auth::id(),
                    ]);
                    $productId = $newProduct->id;
                } else {
                    // Update existing product details
                    $product = Product::find($productId);
                    if ($product) {
                        $product->update([
                            'type' => $request->product_type[$key] ?? $product->type,
                            'price' => ($request->product_type[$key] ?? $product->type) === 'supply' ? 0 : ($request->sale_price[$key] ?? $product->price),
                        ]);
                    }
                }

                $product = Product::whereKey($productId)->lockForUpdate()->firstOrFail();
                $baseQuantity = $this->stockService->addStock($product, (float) $qty, (float) $cost);

                $detail = PurchaseDetail::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $productId,
                    'quantity' => $qty,
                    'base_quantity' => $baseQuantity,
                    'expiration_date' => $request->input("expiration_date.{$key}"),
                    'unit_cost' => $cost,
                    'total_cost' => $qty * $cost,
                ]);
                $this->inventoryLotService->createLot(
                    $product,
                    $baseQuantity,
                    'purchase',
                    $detail->expiration_date?->toDateString(),
                    ($qty * $cost) / $baseQuantity,
                    ['purchase_detail_id' => $detail->id, 'manufactured_at' => $request->date],
                    [
                        'movement_type' => 'purchase',
                        'reference_type' => 'purchase',
                        'reference_id' => $purchase->id,
                        'user_id' => Auth::id(),
                        'reason' => 'Recepción de compra #' . $purchase->id . '.',
                    ]
                );
            }

            DB::commit();
            return redirect()->route('purchase.index')->with('highlight_id', $purchase->id);

        } catch (\Exception $e) {
            DB::rollBack();
            if ($e->getMessage() === 'REGISTER_CLOSED') {
                return redirect()->back()->withErrors(['register_closed' => 'No hay caja abierta.']);
            }
            return redirect()->back()->with('error', 'Error al registrar la compra: ' . $e->getMessage());
        }
    }

    public function update(Request $request, Purchase $purchase)
    {
        $request->validate([
            'supplier_id' => 'nullable|exists:suppliers,id',
            'date' => 'required|date',
            'product_id' => 'required|array',
            'product_id.*' => ['nullable', Rule::exists('products', 'id')
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNotIn('category', ['burger', 'extra', 'combo', 'production_formula'])
                    ->orWhereNull('category'))],
            'product_name' => 'array',
            'product_name.*' => 'nullable|string|max:255|required_without:product_id.*',
            'sale_price' => 'array',
            'sale_price.*' => 'nullable|numeric|min:0',
            'quantity' => 'required|array|min:1',
            'quantity.*' => 'required|integer|min:1',
            'expiration_date' => 'nullable|array',
            'expiration_date.*' => 'nullable|date|after_or_equal:date',
            'unit_cost' => 'required|array',
            'unit_cost.*' => 'numeric|min:0',
            'payment_method' => 'required',
            'split_payments' => 'nullable|array|required_if:payment_method,multiple',
            'split_payments.*.method' => 'required_if:payment_method,multiple|in:cash,debit_card,credit_card,transfer,qr',
            'split_payments.*.amount' => 'required_if:payment_method,multiple|numeric|min:0.01',
        ], [
            'date.required' => 'La fecha es obligatoria.',
            'product_id.required' => 'Debes agregar productos.',
            'quantity.required' => 'La cantidad es obligatoria.',
            'unit_cost.required' => 'El costo unitario es obligatorio.',
            'payment_method.required' => 'El método de pago es obligatorio.',
        ]);

        try {
            DB::beginTransaction();
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            // Reverse the original receipt before applying the edited one.
            $this->reversePurchaseStock($purchase);
            
            // Delete old details
            $purchase->details()->delete();

            // 2. Update Purchase Header
            $total_cost = 0;
            foreach ($request->quantity as $key => $qty) {
                $total_cost += $qty * $request->unit_cost[$key];
            }

            $purchase->update([
                'supplier_id' => $request->supplier_id,
                'date' => $request->date,
                'total_cost' => $total_cost,
                'user_id' => Auth::id(),
                'payment_method' => $request->payment_method,
            ]);

            // 2.1 Update Payments
            $purchase->payments()->delete();
            $this->cashRegisterService->deleteRelatedMovements('purchase', $purchase->id);

            if ($request->payment_method === 'multiple' && $request->has('split_payments')) {
                 $splitTotal = collect($request->split_payments)->sum('amount');
                 if (abs($splitTotal - $total_cost) > 0.01) {
                     DB::rollBack();
                     return redirect()->back()->with('error', 'La suma de los pagos divididos debe ser igual al total de la compra');
                 }

                 foreach ($request->split_payments as $payment) {
                     PurchasePayment::create([
                         'purchase_id' => $purchase->id,
                         'payment_method' => $payment['method'],
                         'amount' => $payment['amount'],
                     ]);
 
                     if ($payment['method'] === 'cash') {
                         // Generate description with product names
                         $productNames = collect($request->product_name)->filter()->implode(', ');
                         if (empty($productNames)) {
                              $productNames = Product::whereIn('id', $request->product_id)->pluck('name')->implode(', ');
                         }
                         
                         $this->cashRegisterService->recordMovement(
                             $payment['amount'],
                             'purchase',
                             'Compra de ' . $productNames . ' (Pago parcial en efectivo)',
                             $purchase->id
                         );
                     }
                 }
            } else {
                if ($request->payment_method === 'cash') {
                    $this->cashRegisterService->recordMovement(
                        $total_cost,
                        'purchase',
                        'Compra #' . $purchase->id,
                        $purchase->id
                    );
                }
            }

            // 3. Create new details and apply effects
            foreach ($request->product_id as $key => $productId) {
                $qty = $request->quantity[$key];
                $cost = $request->unit_cost[$key];

                // If product_id is null, create new product
                if (!$productId) {
                    $newProduct = Product::create([
                        'name' => $request->product_name[$key],
                        'price' => $request->sale_price[$key] ?? 0,
                        'stock' => 0, // Will be updated below
                        'cost' => 0,
                        'type' => 'supply',
                        'user_id' => Auth::id(),
                    ]);
                    $productId = $newProduct->id;
                } else {
                    // Update existing product details
                    $product = Product::find($productId);
                    if ($product) {
                        $product->update([
                            'type' => $request->product_type[$key] ?? $product->type,
                            'price' => ($request->product_type[$key] ?? $product->type) === 'supply' ? 0 : ($request->sale_price[$key] ?? $product->price),
                        ]);
                    }
                }

                $product = Product::whereKey($productId)->lockForUpdate()->firstOrFail();
                $baseQuantity = $this->stockService->addStock($product, (float) $qty, (float) $cost);

                $detail = PurchaseDetail::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $productId,
                    'quantity' => $qty,
                    'base_quantity' => $baseQuantity,
                    'expiration_date' => $request->input("expiration_date.{$key}"),
                    'unit_cost' => $cost,
                    'total_cost' => $qty * $cost,
                ]);
                $this->inventoryLotService->createLot(
                    $product,
                    $baseQuantity,
                    'purchase',
                    $detail->expiration_date?->toDateString(),
                    ($qty * $cost) / $baseQuantity,
                    ['purchase_detail_id' => $detail->id, 'manufactured_at' => $request->date],
                    [
                        'movement_type' => 'purchase',
                        'reference_type' => 'purchase',
                        'reference_id' => $purchase->id,
                        'user_id' => Auth::id(),
                        'reason' => 'Recepción de compra #' . $purchase->id . '.',
                    ]
                );
            }

            DB::commit();
            return redirect()->route('purchase.index')->with('success', 'Compra actualizada exitosamente');

        } catch (\Exception $e) {
            DB::rollBack();
            if ($e->getMessage() === 'REGISTER_CLOSED') {
                return redirect()->back()->withErrors(['register_closed' => 'No hay caja abierta.']);
            }
            return redirect()->back()->with('error', 'Error al actualizar la compra: ' . $e->getMessage());
        }
    }

    public function destroy(Request $request, Purchase $purchase)
    {
        try {
            DB::beginTransaction();
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            $this->reversePurchaseStock($purchase);

            // Delete cash movement
            $this->cashRegisterService->deleteRelatedMovements('purchase', $purchase->id);

            $purchase->payments()->delete();
            $purchase->details()->delete();
            $purchase->delete();

            DB::commit();
            return redirect()->route('purchase.index')->with('success', 'Compra eliminada exitosamente');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', 'Error al eliminar la compra: ' . $e->getMessage());
        }
    }

    private function reversePurchaseStock(Purchase $purchase): void
    {
        foreach ($purchase->details()->lockForUpdate()->get() as $detail) {
            $lot = \App\Models\InventoryLot::where('purchase_detail_id', $detail->id)->lockForUpdate()->first();
            if ($lot && (
                (int) $lot->remaining_quantity !== (int) $lot->received_quantity
                || $lot->saleConsumptions()->exists()
                || $lot->productionConsumptions()->exists()
            )) {
                throw new \RuntimeException("No se puede editar ni eliminar la compra: el lote {$lot->lot_code} ya tuvo consumos trazables.");
            }

            $product = Product::whereKey($detail->product_id)->lockForUpdate()->first();
            if (!$product) {
                continue;
            }

            $baseQuantity = $detail->base_quantity
                ?? (int) $this->stockService->convertPurchaseQuantityToBaseUnits($product, (float) $detail->quantity);

            $this->stockService->removePurchasedStock(
                $product,
                (int) $baseQuantity,
                (float) $detail->total_cost
            );
            $this->inventoryLotService->recordPurchaseReversal(
                $product->fresh(),
                (int) $baseQuantity,
                (float) $detail->total_cost,
                $lot,
                (int) $purchase->id,
                Auth::id()
            );
        }
    }
}
