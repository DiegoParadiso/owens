<?php

namespace App\Http\Controllers;

use App\Models\InventoryLot;
use App\Models\InventoryLotMovement;
use App\Models\Product;
use App\Services\InventoryLotService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class InventoryLotController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'per_page' => 'nullable|integer|in:10,25,50,100',
            'product_id' => 'nullable|integer|exists:products,id',
            'movement_type' => ['nullable', 'string', Rule::in([
                'opening_balance', 'purchase', 'purchase_reversal', 'sale', 'sale_return',
                'production_use', 'production', 'adjustment', 'waste', 'expired_disposal', 'receipt',
            ])],
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);
        $perPage = (int) ($filters['per_page'] ?? 25);

        $lots = InventoryLot::with('product:id,name,base_unit')
            ->orderBy('product_id')
            ->orderBy('expiration_date')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        $movements = InventoryLotMovement::with([
            'product:id,name,base_unit',
            'lot:id,lot_code',
            'user:id,name',
        ])
            ->when(isset($filters['product_id']), fn ($query) => $query->where('product_id', $filters['product_id']))
            ->when(isset($filters['movement_type']), fn ($query) => $query->where('movement_type', $filters['movement_type']))
            ->when(isset($filters['from']), fn ($query) => $query->whereDate('created_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($query) => $query->whereDate('created_at', '<=', $filters['to']))
            ->latest('created_at')
            ->latest('id')
            ->paginate($perPage)
            ->withQueryString();

        $products = Product::orderBy('name')->get(['id', 'name']);
        $filters['per_page'] = $perPage;
        if (isset($filters['product_id'])) {
            $filters['product_id'] = (string) $filters['product_id'];
        }

        $canManageLots = in_array($request->user()->role, ['admin', 'owner', 'encargado'], true);

        return Inertia::render('Inventory/Lots', compact('lots', 'movements', 'products', 'filters', 'canManageLots'));
    }

    public function adjust(Request $request, InventoryLot $lot, InventoryLotService $inventoryLotService)
    {
        $validated = $request->validate([
            'actual_quantity' => 'required|integer|min:0|max:2147483647',
            'reason' => 'required|string|max:255',
        ]);

        $inventoryLotService->adjust($lot, (int) $validated['actual_quantity'], (int) $request->user()->id, $validated['reason']);

        return redirect()->route('inventory.lots.index')->with('success', "Ajuste registrado para el lote {$lot->lot_code}.");
    }

    public function recordWaste(Request $request, InventoryLot $lot, InventoryLotService $inventoryLotService)
    {
        $validated = $request->validate([
            'quantity' => 'required|integer|min:1|max:2147483647',
            'reason' => 'required|string|max:255',
        ]);

        $inventoryLotService->recordWaste($lot, (int) $validated['quantity'], (int) $request->user()->id, $validated['reason']);

        return redirect()->route('inventory.lots.index')->with('success', "Merma registrada para el lote {$lot->lot_code}.");
    }

    public function disposeExpired(Request $request, InventoryLot $lot, InventoryLotService $inventoryLotService)
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:255',
        ]);

        $inventoryLotService->disposeExpired($lot, (int) $request->user()->id, $validated['reason']);

        return redirect()->route('inventory.lots.index')->with('success', "Lote vencido {$lot->lot_code} dispuesto; su saldo completo fue retirado.");
    }
}