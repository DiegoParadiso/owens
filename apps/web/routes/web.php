<?php

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use App\Http\Controllers\UserController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\CashRegisterController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ProductionController;
use App\Http\Controllers\InventoryLotController;
use App\Http\Controllers\SettingsController;





Route::get('/', function () {
    return Inertia::render('Landing');
})->name('landing');

Route::get('/hacer-pedido', function () {
    return Inertia::render('BurgerSelector');
})->name('burger.select');

Route::get('/admin', function () {
    return Inertia::render('Auth/Login');
})->name('login');

$loginThrottle = app()->environment('local', 'testing') ? 'throttle:60,1' : 'throttle:5,1';
Route::post('/admin/login', [UserController::class, 'loginCheck'])
    ->middleware([$loginThrottle])
    ->name('login.check');

// Rutas técnicas de desarrollo (aisladas exclusivamente para local/testing)
if (app()->environment('local', 'testing')) {
    Route::prefix('dev')->name('dev.')->group(function () {
        Route::get('/retroalimentaciones', function () {
            return Inertia::render('Dev/RetroalimentacionesShowcase');
        })->name('retroalimentaciones');
    });
}

// Rutas protegidas con autenticación
Route::middleware(['auth'])->prefix('admin')->group(function () {
    Route::get('/logout', [UserController::class, 'logout'])->name('logout');
    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('role:admin,owner')->name('dashboard');
    
    // Vista en Construcción para módulos futuros
    Route::get('/coming-soon', function () {
        return Inertia::render('ComingSoon');
    })->middleware('role:admin,owner,cajero,cocinero,encargado')->name('coming.soon');

    // Menu (formerly Combos)
    Route::get('/menu', [ProductController::class, 'indexMenu'])->middleware('role:admin,owner,encargado')->name('product.indexMenu');
    Route::post('/menu', [ProductController::class, 'storeMenu'])->middleware('role:admin,owner,encargado')->name('product.storeMenu');
    Route::put('/menu/{id}', [ProductController::class, 'updateMenu'])->middleware('role:admin,owner,encargado')->name('product.updateMenu');
    Route::delete('/menu/{id}', [ProductController::class, 'destroyMenu'])->middleware('role:admin,owner,encargado')->name('product.destroyMenu');

    // Products
    Route::get('/products', [ProductController::class, 'index'])->middleware('role:admin,owner,encargado')->name('product.index');
    Route::post('/products', [ProductController::class, 'store'])->middleware('role:admin,owner,encargado')->name('product.store');
    Route::put('/products/{product}', [ProductController::class, 'update'])->middleware('role:admin,owner,encargado')->name('product.update');
    Route::delete('/products/{id}', [ProductController::class, 'destroy'])->middleware('role:admin,owner,encargado')->name('product.destroy');

    // Production and FEFO lot management
    Route::get('/production', [ProductionController::class, 'index'])->middleware('role:admin,owner,encargado')->name('production.index');
    Route::get('/production/requirements', [ProductionController::class, 'requirements'])->middleware('role:admin,owner,encargado')->name('production.requirements');
    Route::post('/production', [ProductionController::class, 'store'])->middleware('role:admin,owner,encargado')->name('production.store');

    // Inventory lot corrections and audit history
    Route::get('/inventory/lots', [InventoryLotController::class, 'index'])->middleware('role:admin,owner,encargado,auditor')->name('inventory.lots.index');
    Route::post('/inventory/lots/{lot}/adjustment', [InventoryLotController::class, 'adjust'])->middleware('role:admin,owner,encargado')->name('inventory.lots.adjust');
    Route::post('/inventory/lots/{lot}/waste', [InventoryLotController::class, 'recordWaste'])->middleware('role:admin,owner,encargado')->name('inventory.lots.waste');
    Route::post('/inventory/lots/{lot}/expired-disposal', [InventoryLotController::class, 'disposeExpired'])->middleware('role:admin,owner,encargado')->name('inventory.lots.expired-disposal');

    // Sales
    Route::get('/sales', [SalesController::class, 'index'])->middleware('role:admin,owner,cajero')->name('sales.index');
    Route::get('/sales/create', [SalesController::class, 'create'])->middleware('role:admin,owner,cajero')->name('sales.create');
    Route::post('/sales', [SalesController::class, 'store'])->middleware('role:admin,owner,cajero')->name('sales.store');
    Route::delete('/sales/{id}', [SalesController::class, 'destroy'])->middleware('role:admin,owner,cajero')->name('sales.destroy');



    // Expenses
    Route::get('/expenses', [ExpenseController::class, 'index'])->middleware('role:admin,owner,auditor')->name('expense.index');
    Route::post('/expenses', [ExpenseController::class, 'store'])->middleware('role:admin,owner,auditor')->name('expense.store');
    Route::put('/expenses/{expense}', [ExpenseController::class, 'update'])->middleware('role:admin,owner,auditor')->name('expense.update');
    Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy'])->middleware('role:admin,owner,auditor')->name('expense.destroy');

    // Purchases
    Route::get('/purchases', [\App\Http\Controllers\PurchaseController::class, 'index'])->middleware('role:admin,owner,auditor')->name('purchase.index');
    Route::post('/purchases', [\App\Http\Controllers\PurchaseController::class, 'store'])->middleware('role:admin,owner,auditor')->name('purchase.store');
    Route::put('/purchases/{purchase}', [\App\Http\Controllers\PurchaseController::class, 'update'])->middleware('role:admin,owner,auditor')->name('purchase.update');
    Route::delete('/purchases/{purchase}', [\App\Http\Controllers\PurchaseController::class, 'destroy'])->middleware('role:admin,owner,auditor')->name('purchase.destroy');

    // Suppliers
    Route::get('/suppliers', [\App\Http\Controllers\SupplierController::class, 'index'])->middleware('role:admin,owner,auditor')->name('supplier.index');
    Route::post('/suppliers', [\App\Http\Controllers\SupplierController::class, 'store'])->middleware('role:admin,owner,auditor')->name('supplier.store');
    Route::put('/suppliers/{supplier}', [\App\Http\Controllers\SupplierController::class, 'update'])->middleware('role:admin,owner,auditor')->name('supplier.update');
    Route::delete('/suppliers/{supplier}', [\App\Http\Controllers\SupplierController::class, 'destroy'])->middleware('role:admin,owner,auditor')->name('supplier.destroy');

    // Expense Categories
    Route::get('/expense-categories', [ExpenseCategoryController::class, 'index'])->middleware('role:admin,owner,auditor')->name('expense-categories.index');
    Route::post('/expense-categories', [ExpenseCategoryController::class, 'store'])->middleware('role:admin,owner,auditor')->name('expense-categories.store');
    Route::put('/expense-categories/{category}', [ExpenseCategoryController::class, 'update'])->middleware('role:admin,owner,auditor')->name('expense-categories.update');
    Route::delete('/expense-categories/{category}', [ExpenseCategoryController::class, 'destroy'])->middleware('role:admin,owner,auditor')->name('expense-categories.destroy');

    // Cash Register
    Route::get('/cash-register', [CashRegisterController::class, 'index'])->middleware('role:admin,owner,cajero')->name('cash_register.index');
    Route::post('/cash-register', [CashRegisterController::class, 'store'])->middleware('role:admin,owner,cajero')->name('cash_register.store');
    Route::post('/cash-register/{id}/movement', [CashRegisterController::class, 'storeMovement'])->middleware('role:admin,owner,cajero')->name('cash_register.storeMovement');
    Route::post('/cash-register/{id}/close', [CashRegisterController::class, 'close'])->middleware('role:admin,owner,cajero')->name('cash_register.close');
    Route::get('/cash-register/{id}/pdf', [CashRegisterController::class, 'downloadPdf'])->middleware('role:admin,owner,cajero')->name('cash_register.downloadPdf');

    // Reports
    Route::get('/reports', [ReportController::class, 'index'])->middleware('role:admin,owner,auditor')->name('report.index');
    Route::get('/reports/pdf', [ReportController::class, 'downloadPdf'])->middleware('role:admin,owner,auditor')->name('report.pdf');
    Route::get('/reports/csv', [ReportController::class, 'downloadCsv'])->middleware('role:admin,owner,auditor')->name('report.csv');

    // Settings
    Route::get('/settings', [SettingsController::class, 'index'])->middleware('role:admin,owner')->name('settings.index');
    Route::post('/settings/users', [SettingsController::class, 'storeUser'])->middleware('role:admin,owner')->name('settings.storeUser');
    Route::put('/settings/users/{user}', [SettingsController::class, 'updateUser'])->middleware('role:admin,owner')->name('settings.updateUser');
    Route::delete('/settings/users/{user}', [SettingsController::class, 'destroyUser'])->middleware('role:admin,owner')->name('settings.destroyUser');
    Route::post('/settings/reset-database', [SettingsController::class, 'resetDatabase'])->middleware('role:admin,owner')->name('settings.resetDatabase');
    Route::post('/settings/mode', [SettingsController::class, 'updateSystemMode'])->middleware('role:admin,owner')->name('settings.updateMode');
    Route::post('/settings/stock', [SettingsController::class, 'updateStockSetting'])->middleware('role:admin,owner')->name('settings.updateStock');
});