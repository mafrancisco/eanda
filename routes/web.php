<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\BranchController;
use App\Http\Controllers\Admin\LoginHistoryController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\ChangePasswordController;
use App\Http\Controllers\BranchSwitchController;
use App\Http\Controllers\BrandIconController;
use App\Http\Controllers\Catalog\DeviceCatalogController;
use App\Http\Controllers\Catalog\ProductCategoryController;
use App\Http\Controllers\Catalog\ProductController;
use App\Http\Controllers\Catalog\ServiceCategoryController;
use App\Http\Controllers\Catalog\ServiceController;
use App\Http\Controllers\Catalog\ServicePackageController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Inventory\AdjustmentController;
use App\Http\Controllers\Inventory\CountController;
use App\Http\Controllers\Inventory\MovementController;
use App\Http\Controllers\Inventory\ProductSearchController;
use App\Http\Controllers\Inventory\ReceivingController;
use App\Http\Controllers\Inventory\StockController;
use App\Http\Controllers\Inventory\TransferController;
use App\Http\Controllers\Inventory\ValuationController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Pos\CashDrawerController;
use App\Http\Controllers\Pos\ExpenseController;
use App\Http\Controllers\Pos\PaymentController;
use App\Http\Controllers\Pos\PosController;
use App\Http\Controllers\Pos\TransactionController;
use App\Http\Controllers\Pos\TransactionPrintController;
use App\Http\Controllers\Pos\TransactionReversalController;
use App\Http\Controllers\Purchasing\PurchaseOrderController;
use App\Http\Controllers\Purchasing\SupplierController;
use App\Http\Controllers\RepairController;
use App\Http\Controllers\RepairPaymentController;
use App\Http\Controllers\RepairPrintController;
use App\Http\Controllers\RepairWorkController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\WarrantyController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');
// The favicon and home-screen icons, made from the uploaded logo. Public, because the sign-in page shows them.
Route::get('brand/icon/{size}', [BrandIconController::class, 'show'])->whereNumber('size')->name('brand.icon');

Route::middleware('auth')->group(function () {
    Route::get('password/change', [ChangePasswordController::class, 'edit'])->name('password.change');
    Route::put('password/change', [ChangePasswordController::class, 'update'])
        ->middleware('throttle:6,1')->name('password.change.update');

    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('dashboard/branches/{branch}', [DashboardController::class, 'branch'])->whereNumber('branch')->name('dashboard.branch');
    Route::post('branch/switch', BranchSwitchController::class)->name('branch.switch');

    Route::get('customers/duplicates', [CustomerController::class, 'duplicates'])->name('customers.duplicates');
    Route::resource('customers', CustomerController::class);

    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::patch('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::patch('notifications/{id}/read', [NotificationController::class, 'read'])->whereUuid('id')->name('notifications.read');

    Route::get('repairs/mine', [RepairController::class, 'mine'])->name('repairs.mine');
    Route::get('repairs/customers', [RepairController::class, 'customers'])->name('repairs.customers');
    Route::get('repairs/{repair}/print/{document}', [RepairPrintController::class, 'show'])->name('repairs.print');
    Route::post('repairs/{repair}/passcode', [RepairController::class, 'revealPasscode'])->middleware('throttle:10,1')->name('repairs.passcode.reveal');
    Route::patch('repairs/{repair}/technician', [RepairController::class, 'assign'])->name('repairs.assign');
    Route::post('repairs/{repair}/diagnoses', [RepairWorkController::class, 'diagnose'])->name('repairs.diagnoses.store');
    Route::post('repairs/{repair}/charges', [RepairWorkController::class, 'addCharge'])->name('repairs.charges.store');
    Route::delete('repairs/{repair}/charges/{charge}', [RepairWorkController::class, 'removeCharge'])->whereNumber('charge')->name('repairs.charges.destroy');
    Route::post('repairs/{repair}/parts', [RepairWorkController::class, 'addPart'])->name('repairs.parts.store');
    Route::post('repairs/{repair}/parts/{part}/return', [RepairWorkController::class, 'returnPart'])->whereNumber('part')->name('repairs.parts.return');
    Route::post('repairs/{repair}/payments', [RepairPaymentController::class, 'store'])->name('repairs.payments.store');
    Route::post('repairs/{repair}/approval', [RepairWorkController::class, 'approveEstimate'])->name('repairs.approval.store');
    Route::patch('repairs/{repair}/status', [RepairController::class, 'changeStatus'])->name('repairs.status');
    Route::get('repairs/{repair}/photos/{photo}', [RepairController::class, 'photo'])->whereNumber('photo')->name('repairs.photos.show');
    Route::resource('repairs', RepairController::class)->only(['index', 'create', 'store', 'show', 'update']);

    Route::middleware('can:warranties.lookup')->group(function () {
        Route::get('warranties', [WarrantyController::class, 'index'])->name('warranties.index');
        Route::post('warranties/{warranty}/claim', [WarrantyController::class, 'claim'])->name('warranties.claim');
    });
    Route::middleware('can:warranties.manage')->group(function () {
        Route::post('warranties/{warranty}/void', [WarrantyController::class, 'invalidate'])->name('warranties.invalidate');
        Route::post('warranties/{warranty}/extend', [WarrantyController::class, 'extend'])->name('warranties.extend');
    });

    Route::prefix('suppliers')->name('suppliers.')->group(function () {
        Route::middleware('can:suppliers.manage')->group(function () {
            Route::get('create', [SupplierController::class, 'create'])->name('create');
            Route::post('/', [SupplierController::class, 'store'])->name('store');
            Route::get('{supplier}/edit', [SupplierController::class, 'edit'])->whereNumber('supplier')->name('edit');
            Route::put('{supplier}', [SupplierController::class, 'update'])->whereNumber('supplier')->name('update');
            Route::patch('{supplier}/status', [SupplierController::class, 'status'])->whereNumber('supplier')->name('status');
            Route::post('{supplier}/products', [SupplierController::class, 'saveProduct'])->whereNumber('supplier')->name('products.save');
            Route::delete('{supplier}/products/{product}', [SupplierController::class, 'removeProduct'])->whereNumber('supplier')->whereNumber('product')->name('products.remove');
        });
        Route::middleware('can:suppliers.view')->group(function () {
            Route::get('/', [SupplierController::class, 'index'])->name('index');
            Route::get('{supplier}', [SupplierController::class, 'show'])->whereNumber('supplier')->name('show');
        });
    });

    Route::middleware('can:pos.use')->prefix('pos')->name('pos.')->group(function () {
        Route::get('/', [PosController::class, 'index'])->name('index');
        Route::get('hardware', [PosController::class, 'hardware'])->name('hardware');
        Route::get('hardware/print/{size}', [PosController::class, 'hardwarePrint'])->name('hardware.print');
        Route::get('search', [PosController::class, 'search'])->name('search');
        Route::get('customers', [PosController::class, 'customers'])->name('customers');
        Route::post('quote', [PosController::class, 'quote'])->name('quote');
        Route::post('checkout', [PosController::class, 'checkout'])->name('checkout');
    });
    Route::post('cash-drawer/open', [CashDrawerController::class, 'open'])->middleware('can:cash-drawer.open-close')->name('cash-drawer.open');
    Route::middleware('can:cash-drawer.open-close')->prefix('cash-drawers')->name('cash-drawers.')->group(function () {
        Route::get('/', [CashDrawerController::class, 'index'])->name('index');
        Route::get('{drawer}', [CashDrawerController::class, 'show'])->whereNumber('drawer')->name('show');
        Route::post('{drawer}/movements', [CashDrawerController::class, 'movement'])->whereNumber('drawer')->name('movements.store');
        Route::post('{drawer}/close', [CashDrawerController::class, 'close'])->whereNumber('drawer')->name('close');
        Route::post('{drawer}/reconcile', [CashDrawerController::class, 'reconcile'])->middleware('can:cash-drawer.reconcile')->whereNumber('drawer')->name('reconcile');
    });
    Route::middleware('can:expenses.record')->prefix('expenses')->name('expenses.')->group(function () {
        Route::get('/', [ExpenseController::class, 'index'])->name('index');
        Route::post('/', [ExpenseController::class, 'store'])->name('store');
        Route::get('{expense}/receipt', [ExpenseController::class, 'receipt'])->whereNumber('expense')->name('receipt');
        Route::post('{expense}/void', [ExpenseController::class, 'void'])->middleware('can:expenses.approve')->whereNumber('expense')->name('void');
    });
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('/', [ReportController::class, 'index'])->name('index');
        Route::get('downloads/{notification}', [ReportController::class, 'download'])->whereUuid('notification')->name('downloads.show');
        // Each report checks its own permission. An unknown key is a 404.
        Route::get('{key}', [ReportController::class, 'show'])->where('key', '[a-z-]+')->name('show');
        Route::get('{key}/print', [ReportController::class, 'print'])->where('key', '[a-z-]+')->name('print');
        Route::get('{key}/export/{format}', [ReportController::class, 'export'])->where('key', '[a-z-]+')->whereIn('format', ['xlsx', 'pdf'])->middleware('throttle:20,1')->name('export');
    });
    Route::get('balances', [TransactionController::class, 'balances'])->middleware('can:transactions.view')->name('balances.index');
    Route::middleware('can:transactions.view')->prefix('transactions')->name('transactions.')->group(function () {
        Route::get('/', [TransactionController::class, 'index'])->name('index');
        Route::get('{transaction}', [TransactionController::class, 'show'])->whereNumber('transaction')->name('show');
        Route::get('{transaction}/print/{document}', [TransactionPrintController::class, 'show'])->whereNumber('transaction')->name('print');
        Route::post('{transaction}/void', [TransactionReversalController::class, 'void'])->whereNumber('transaction')->name('void');
        Route::post('{transaction}/refund', [TransactionReversalController::class, 'refund'])->whereNumber('transaction')->name('refund');
        Route::post('{transaction}/printed', [TransactionPrintController::class, 'printed'])->whereNumber('transaction')->name('printed');
        Route::post('{transaction}/payments', [PaymentController::class, 'store'])->middleware('can:payments.accept')->whereNumber('transaction')->name('payments.store');
    });

    Route::prefix('purchasing/orders')->name('purchasing.orders.')->whereNumber('order')->group(function () {
        Route::middleware('can:purchase-orders.create')->group(function () {
            Route::get('create', [PurchaseOrderController::class, 'create'])->name('create');
            Route::post('/', [PurchaseOrderController::class, 'store'])->name('store');
            Route::get('{order}/edit', [PurchaseOrderController::class, 'edit'])->name('edit');
            Route::put('{order}', [PurchaseOrderController::class, 'update'])->name('update');
            Route::post('{order}/submit', [PurchaseOrderController::class, 'submit'])->name('submit');
        });
        Route::middleware('can:suppliers.view')->group(function () {
            Route::get('/', [PurchaseOrderController::class, 'index'])->name('index');
            Route::get('{order}', [PurchaseOrderController::class, 'show'])->name('show');
        });
        Route::middleware('can:purchase-orders.approve')->group(function () {
            Route::post('{order}/approve', [PurchaseOrderController::class, 'approve'])->name('approve');
            Route::post('{order}/reject', [PurchaseOrderController::class, 'reject'])->name('reject');
            Route::post('{order}/close', [PurchaseOrderController::class, 'close'])->name('close');
        });
        // Drafts are cancelled by their authors and placed orders by approvers. The service decides which.
        Route::post('{order}/cancel', [PurchaseOrderController::class, 'cancel'])->name('cancel');
        Route::post('{order}/receive', [PurchaseOrderController::class, 'receive'])->name('receive');
        Route::post('{order}/payments', [PurchaseOrderController::class, 'pay'])->name('pay');
    });

    Route::prefix('inventory')->name('inventory.')->group(function () {
        Route::middleware('can:inventory.view')->group(function () {
            Route::get('stocks', [StockController::class, 'index'])->name('stocks.index');
            Route::get('product-search', ProductSearchController::class)->name('products.search');
        });
        Route::middleware('can:inventory.history')->group(function () {
            Route::get('movements', [MovementController::class, 'index'])->name('movements.index');
            Route::get('valuation', [ValuationController::class, 'index'])->middleware('can:products.view-cost')->name('valuation.index');
            Route::get('receiving', [ReceivingController::class, 'index'])->name('receiving.index');
            Route::get('adjustments', [AdjustmentController::class, 'index'])->name('adjustments.index');
            Route::get('transfers', [TransferController::class, 'index'])->name('transfers.index');
            Route::get('counts', [CountController::class, 'index'])->name('counts.index');
        });
        Route::middleware('can:inventory.count')->group(function () {
            Route::get('counts/create', [CountController::class, 'create'])->name('counts.create');
            Route::post('counts', [CountController::class, 'store'])->name('counts.store');
            Route::post('counts/{count}/start', [CountController::class, 'start'])->whereNumber('count')->name('counts.start');
            Route::post('counts/{count}/save', [CountController::class, 'save'])->whereNumber('count')->name('counts.save');
            Route::post('counts/{count}/submit', [CountController::class, 'submit'])->whereNumber('count')->name('counts.submit');
            Route::post('counts/{count}/cancel', [CountController::class, 'cancel'])->whereNumber('count')->name('counts.cancel');
        });
        Route::middleware('can:inventory.count-post')->group(function () {
            Route::post('counts/{count}/recount', [CountController::class, 'recount'])->whereNumber('count')->name('counts.recount');
            Route::post('counts/{count}/post', [CountController::class, 'post'])->whereNumber('count')->name('counts.post');
        });
        Route::middleware('can:inventory.receive')->group(function () {
            Route::get('receiving/create', [ReceivingController::class, 'create'])->name('receiving.create');
            Route::post('receiving', [ReceivingController::class, 'store'])->name('receiving.store');
        });
        // Creating an adjustment needs the permission for its reason, which the request checks.
        Route::get('adjustments/create', [AdjustmentController::class, 'create'])->name('adjustments.create');
        Route::post('adjustments', [AdjustmentController::class, 'store'])->name('adjustments.store');
        Route::middleware('can:transfers.request')->group(function () {
            Route::get('transfers/create', [TransferController::class, 'create'])->name('transfers.create');
            Route::post('transfers', [TransferController::class, 'store'])->name('transfers.store');
        });
        Route::middleware('can:inventory.history')->group(function () {
            Route::get('counts/{count}', [CountController::class, 'show'])->whereNumber('count')->name('counts.show');
            Route::get('transfers/{transfer}', [TransferController::class, 'show'])->whereNumber('transfer')->name('transfers.show');
            Route::get('receiving/{receipt}', [ReceivingController::class, 'show'])->whereNumber('receipt')->name('receiving.show');
            Route::get('adjustments/{adjustment}', [AdjustmentController::class, 'show'])->whereNumber('adjustment')->name('adjustments.show');
        });
        // Cancelling is allowed to the requester, so the service checks it rather than a permission here.
        Route::post('transfers/{transfer}/cancel', [TransferController::class, 'cancel'])->whereNumber('transfer')->name('transfers.cancel');
        Route::middleware('can:transfers.approve')->group(function () {
            Route::post('transfers/{transfer}/approve', [TransferController::class, 'approve'])->whereNumber('transfer')->name('transfers.approve');
            Route::post('transfers/{transfer}/reject', [TransferController::class, 'reject'])->whereNumber('transfer')->name('transfers.reject');
            Route::post('transfers/{transfer}/resolve', [TransferController::class, 'resolve'])->whereNumber('transfer')->name('transfers.resolve');
        });
        Route::post('transfers/{transfer}/release', [TransferController::class, 'release'])->middleware('can:transfers.release')->whereNumber('transfer')->name('transfers.release');
        Route::post('transfers/{transfer}/receive', [TransferController::class, 'receive'])->middleware('can:transfers.receive')->whereNumber('transfer')->name('transfers.receive');
        Route::middleware('can:inventory.adjust-approve')->group(function () {
            Route::post('adjustments/{adjustment}/approve', [AdjustmentController::class, 'approve'])->whereNumber('adjustment')->name('adjustments.approve');
            Route::post('adjustments/{adjustment}/reject', [AdjustmentController::class, 'reject'])->whereNumber('adjustment')->name('adjustments.reject');
        });
    });

    Route::prefix('catalog')->name('catalog.')->group(function () {
        Route::middleware('can:products.view')->group(function () {
            Route::get('products', [ProductController::class, 'index'])->name('products.index');
            Route::get('product-categories', [ProductCategoryController::class, 'index'])->name('product-categories.index');
            Route::get('devices', [DeviceCatalogController::class, 'index'])->name('devices.index');
        });
        Route::middleware('can:products.manage')->group(function () {
            Route::get('products/create', [ProductController::class, 'create'])->name('products.create');
            // POST so the image can be sent as multipart form data.
            Route::post('products', [ProductController::class, 'store'])->name('products.store');
            Route::get('products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
            Route::post('products/{product}', [ProductController::class, 'update'])->name('products.update');
            Route::patch('products/{product}/status', [ProductController::class, 'status'])->name('products.status');
            Route::post('product-categories', [ProductCategoryController::class, 'store'])->name('product-categories.store');
            Route::put('product-categories/{category}', [ProductCategoryController::class, 'update'])->name('product-categories.update');
            Route::post('devices/brands', [DeviceCatalogController::class, 'storeBrand'])->name('devices.brands.store');
            Route::delete('devices/brands/{brand}', [DeviceCatalogController::class, 'destroyBrand'])->name('devices.brands.destroy');
            Route::post('devices/models', [DeviceCatalogController::class, 'storeModel'])->name('devices.models.store');
            Route::delete('devices/models/{model}', [DeviceCatalogController::class, 'destroyModel'])->name('devices.models.destroy');
        });

        Route::middleware('can:services.view')->group(function () {
            Route::get('services', [ServiceController::class, 'index'])->name('services.index');
            Route::get('service-categories', [ServiceCategoryController::class, 'index'])->name('service-categories.index');
            Route::get('packages', [ServicePackageController::class, 'index'])->name('packages.index');
        });
        Route::middleware('can:services.manage')->group(function () {
            Route::get('services/create', [ServiceController::class, 'create'])->name('services.create');
            Route::post('services', [ServiceController::class, 'store'])->name('services.store');
            Route::get('services/{service}/edit', [ServiceController::class, 'edit'])->name('services.edit');
            Route::put('services/{service}', [ServiceController::class, 'update'])->name('services.update');
            Route::patch('services/{service}/status', [ServiceController::class, 'status'])->name('services.status');
            Route::post('service-categories', [ServiceCategoryController::class, 'store'])->name('service-categories.store');
            Route::put('service-categories/{category}', [ServiceCategoryController::class, 'update'])->name('service-categories.update');
            Route::get('packages/create', [ServicePackageController::class, 'create'])->name('packages.create');
            Route::post('packages', [ServicePackageController::class, 'store'])->name('packages.store');
            Route::get('packages/{package}/edit', [ServicePackageController::class, 'edit'])->name('packages.edit');
            Route::put('packages/{package}', [ServicePackageController::class, 'update'])->name('packages.update');
            Route::patch('packages/{package}/status', [ServicePackageController::class, 'status'])->name('packages.status');
        });
    });

    Route::prefix('admin')->name('admin.')->group(function () {
        Route::resource('branches', BranchController::class)->except(['show', 'destroy']);
        Route::patch('branches/{branch}/status', [BranchController::class, 'status'])->name('branches.status');

        Route::resource('users', UserController::class)->except(['show', 'destroy']);
        Route::patch('users/{user}/status', [UserController::class, 'status'])->name('users.status');
        Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])
            ->middleware('throttle:10,1')->name('users.reset-password');

        Route::resource('roles', RoleController::class)->except(['show']);

        Route::get('audit', [AuditLogController::class, 'index'])->name('audit.index');
        Route::get('login-history', [LoginHistoryController::class, 'index'])->name('login-history.index');

        Route::get('settings/{group}', [SettingsController::class, 'edit'])
            ->whereIn('group', ['business', 'receipt', 'sales', 'purchasing', 'operations'])->name('settings.edit');
        // POST so the logo can be sent as multipart form data.
        Route::post('settings/{group}', [SettingsController::class, 'update'])
            ->whereIn('group', ['business', 'receipt', 'sales', 'purchasing', 'operations'])->name('settings.update');
    });
});

require __DIR__.'/settings.php';
