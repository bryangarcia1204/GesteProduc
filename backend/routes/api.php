<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BusinessController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\Tenant\CashController;
use App\Http\Controllers\Tenant\CategoryController;
use App\Http\Controllers\Tenant\CustomerController;
use App\Http\Controllers\Tenant\DebtController;
use App\Http\Controllers\Tenant\KitchenController;
use App\Http\Controllers\Tenant\OrderAuditController;
use App\Http\Controllers\Tenant\OrderController;
use App\Http\Controllers\Tenant\ProductController;
use App\Http\Controllers\Tenant\RecipeController;
use App\Http\Controllers\Tenant\ReportController;
use App\Http\Controllers\Tenant\ReservationController;
use App\Http\Controllers\Tenant\ShiftFindingController;
use App\Http\Controllers\Tenant\SiteController;
use App\Http\Controllers\Tenant\SupplierController;
use App\Http\Controllers\Tenant\TableController;
use Illuminate\Support\Facades\Route;

// ---- Public -----------------------------------------------------------------
Route::post('register', [AuthController::class, 'register'])->middleware('throttle:5,1');
Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::get('business-types', [BusinessController::class, 'types']);

// ---- Public: each business' own address (subdomain / port / domain) ---------
Route::get('portal/resolve', [PortalController::class, 'resolve'])->middleware('throttle:120,1');
Route::get('portal/ports', [PortalController::class, 'ports']);
Route::get('public/{business}', [PortalController::class, 'page'])->middleware('throttle:120,1');
Route::post('portal/{business}/login', [PortalController::class, 'login'])->middleware('throttle:10,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('me', [AuthController::class, 'me']);
    Route::post('logout', [AuthController::class, 'logout']);

    // Any member (staff included) can read the business it belongs to
    Route::get('businesses/{business}', [BusinessController::class, 'show']);

    // ---- Central: only GesteProduc accounts (not staff accounts) -----------
    Route::middleware('platform')->group(function () {
        Route::get('businesses', [BusinessController::class, 'index']);
        Route::post('businesses', [BusinessController::class, 'store'])->middleware('throttle:5,1');
        Route::get('overview', [BusinessController::class, 'overview']);
        Route::delete('businesses/{business}', [BusinessController::class, 'destroy']);
    });
    Route::put('businesses/{business}', [BusinessController::class, 'update']);
    Route::post('businesses/{business}/domain/verify', [BusinessController::class, 'verifyDomain'])->middleware('throttle:10,1');
    Route::get('businesses/{business}/members', [BusinessController::class, 'members']);
    Route::post('businesses/{business}/members', [BusinessController::class, 'addMember']);
    Route::put('businesses/{business}/members/{userId}', [BusinessController::class, 'updateMember'])->whereNumber('userId');
    Route::delete('businesses/{business}/members/{userId}', [BusinessController::class, 'removeMember'])->whereNumber('userId');

    // ---- Tenant: runs against the business' dedicated database -------------
    Route::prefix('b/{business}')->middleware('business')->group(function () {
        $admin = 'role:owner,admin';
        $sell = 'role:owner,admin,cajero,mesero';
        $cash = 'role:owner,admin,cajero';

        Route::get('dashboard', [ReportController::class, 'dashboard']);

        // public page designer
        Route::middleware($admin)->group(function () {
            Route::get('site', [SiteController::class, 'show']);
            Route::put('site', [SiteController::class, 'update']);
        });
        Route::get('reports/sales', [ReportController::class, 'sales'])->middleware($admin);

        // catalog
        Route::get('categories', [CategoryController::class, 'index']);
        Route::middleware($admin)->group(function () {
            Route::post('categories', [CategoryController::class, 'store']);
            Route::put('categories/{id}', [CategoryController::class, 'update']);
            Route::delete('categories/{id}', [CategoryController::class, 'destroy']);
        });

        Route::get('products', [ProductController::class, 'index']);
        Route::get('products/barcode/{code}', [ProductController::class, 'barcode'])->middleware('module:barcode');
        Route::middleware($admin)->group(function () {
            Route::post('products', [ProductController::class, 'store']);
            Route::put('products/{id}', [ProductController::class, 'update']);
            Route::delete('products/{id}', [ProductController::class, 'destroy']);
            Route::post('products/{id}/stock', [ProductController::class, 'adjustStock']);
            Route::post('products/{id}/waste', [ProductController::class, 'waste']);
            Route::post('products/{id}/recipe-cost', [ProductController::class, 'useRecipeCost']);
            Route::get('inventory/movements', [ProductController::class, 'movements']);
            Route::get('inventory/waste', [ProductController::class, 'wastes']);
        });

        // orders / POS
        Route::middleware($sell)->group(function () {
            Route::get('orders', [OrderController::class, 'index']);
            Route::post('orders', [OrderController::class, 'store']);
            Route::get('orders/{id}', [OrderController::class, 'show']);
            Route::put('orders/{id}', [OrderController::class, 'update']);
            Route::post('orders/{id}/items', [OrderController::class, 'addItems']);
            Route::put('orders/{id}/items/{itemId}', [OrderController::class, 'updateItem']);
            Route::delete('orders/{id}/items/{itemId}', [OrderController::class, 'removeItem']);
            Route::post('orders/{id}/fire', [OrderController::class, 'fire']);
            Route::post('orders/{id}/cancel', [OrderController::class, 'cancel']);
        });
        Route::post('orders/{id}/pay', [OrderController::class, 'pay'])->middleware($cash);

        // cash register
        Route::middleware($cash)->group(function () use ($admin) {
            Route::get('cash/current', [CashController::class, 'current']);
            Route::get('cash/history', [CashController::class, 'history']);
            Route::get('cash/close-sheet', [CashController::class, 'closeSheet']);
            Route::post('cash/open', [CashController::class, 'open']);
            Route::post('cash/movement', [CashController::class, 'movement']);
            Route::post('cash/close', [CashController::class, 'close']);
            Route::get('cash/settings', [CashController::class, 'settings']);
            Route::put('cash/settings', [CashController::class, 'updateSettings'])->middleware($admin);
            Route::get('cash/closes', [CashController::class, 'closes'])->middleware($admin);
            Route::get('cash/closes/{id}', [CashController::class, 'closeDetail'])->middleware($admin)->whereNumber('id');
        });

        // worker debts (owner/admin manage; everyone else only sees and reports their own)
        Route::get('debts', [DebtController::class, 'index']);
        Route::post('debts/{id}/report-recovery', [DebtController::class, 'reportRecovery']);
        // anyone may register a card/transfer payment of their own debt: it waits for an owner/admin confirmation
        Route::post('debts/{id}/payments', [DebtController::class, 'pay']);
        Route::get('debts/{id}/payments/{paymentId}/proof', [DebtController::class, 'proof']);
        Route::middleware($admin)->group(function () {
            Route::get('debts/summary', [DebtController::class, 'summary']);
            Route::get('debts/pending-payments', [DebtController::class, 'pendingPayments']);
            Route::post('debts/{id}/payments/{paymentId}/confirm', [DebtController::class, 'confirmPayment']);
            Route::post('debts/{id}/payments/{paymentId}/reject', [DebtController::class, 'rejectPayment']);
            Route::post('debts/{id}/validate-recovery', [DebtController::class, 'validateRecovery']);
            Route::post('debts/{id}/reject-recovery', [DebtController::class, 'rejectRecovery']);
        });

        // orders left without marchar at a shift close: the worker explains, owner/admin decide
        Route::get('shift-findings', [ShiftFindingController::class, 'index']);
        Route::post('shift-findings/{id}/decide', [ShiftFindingController::class, 'decide'])->middleware($admin);

        // audit trail of orders: history of an order and suspicious cancellations (owner/admin)
        Route::middleware($admin)->group(function () {
            Route::get('orders/{id}/events', [OrderAuditController::class, 'events'])->whereNumber('id');
            Route::get('audit/suspicious', [OrderAuditController::class, 'suspicious']);
        });

        // kitchen / bar display
        Route::middleware('module:kitchen')->group(function () use ($admin) {
            Route::get('kitchen', [KitchenController::class, 'index']);
            Route::put('kitchen/items/{itemId}', [KitchenController::class, 'update']);
            Route::put('kitchen/items/{itemId}/recipe', [KitchenController::class, 'changeRecipe'])->middleware('role:owner,admin,cocina');

            // recipes of the prepared products (owner/admin)
            Route::middleware($admin)->group(function () {
                Route::get('recipes', [RecipeController::class, 'index']);
                Route::post('recipes', [RecipeController::class, 'store']);
                Route::put('recipes/{id}', [RecipeController::class, 'update']);
                Route::delete('recipes/{id}', [RecipeController::class, 'destroy']);
            });
        });

        // tables
        Route::middleware('module:tables')->group(function () use ($admin) {
            Route::get('tables', [TableController::class, 'index']);
            Route::post('tables', [TableController::class, 'store'])->middleware($admin);
            Route::put('tables/{id}', [TableController::class, 'update']);
            Route::delete('tables/{id}', [TableController::class, 'destroy'])->middleware($admin);
        });

        // reservations
        Route::middleware(['module:reservations', $sell])->group(function () {
            Route::get('reservations', [ReservationController::class, 'index']);
            Route::get('reservations/alerts', [ReservationController::class, 'alerts']);
            Route::post('reservations', [ReservationController::class, 'store']);
            Route::put('reservations/{id}', [ReservationController::class, 'update']);
            Route::delete('reservations/{id}', [ReservationController::class, 'destroy']);
        });

        // customers / credit
        Route::middleware(['module:customers', $sell])->group(function () use ($admin) {
            Route::get('customers', [CustomerController::class, 'index']);
            Route::post('customers', [CustomerController::class, 'store']);
            Route::get('customers/{id}', [CustomerController::class, 'show']);
            Route::put('customers/{id}', [CustomerController::class, 'update']);
            Route::delete('customers/{id}', [CustomerController::class, 'destroy']);
            Route::post('customers/{id}/payments', [CustomerController::class, 'pay']);
            Route::post('customers/{id}/fund', [CustomerController::class, 'fund'])->middleware($admin);
        });

        // suppliers & purchases
        Route::middleware(['module:suppliers', $admin])->group(function () {
            Route::get('suppliers', [SupplierController::class, 'index']);
            Route::post('suppliers', [SupplierController::class, 'store']);
            Route::put('suppliers/{id}', [SupplierController::class, 'update']);
            Route::delete('suppliers/{id}', [SupplierController::class, 'destroy']);
            Route::get('purchases', [SupplierController::class, 'purchases']);
            Route::post('purchases', [SupplierController::class, 'storePurchase']);
        });
    });
});
