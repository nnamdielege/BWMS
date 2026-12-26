<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\DeliveryAreaController;
use App\Http\Controllers\Admin\InvitationController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\BarcodeCaptureController;
use App\Http\Controllers\BarcodeController;
use App\Http\Controllers\BatchTrackingController;
use App\Http\Controllers\BrandingController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Finance\AllocationSettingsController;
use App\Http\Controllers\Finance\IncomeAllocationController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\Orders\ConsolidationController;
use App\Http\Controllers\Orders\CustomerController;
use App\Http\Controllers\Orders\OrderController;
use App\Http\Controllers\Orders\PickListController;
use App\Http\Controllers\Orders\SubstitutionController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductCostController;
use App\Http\Controllers\ProductImportController;
use App\Http\Controllers\ProductPackController;
use App\Http\Controllers\Purchasing\PurchaseOrderController;
use App\Http\Controllers\Purchasing\PurchasingBudgetController;
use App\Http\Controllers\Purchasing\PurchasingReportController;
use App\Http\Controllers\Purchasing\ReceiptController;
use App\Http\Controllers\Purchasing\ReorderController;
use App\Http\Controllers\Purchasing\SupplierController;
use App\Http\Controllers\Purchasing\SupplierCreditController;
use App\Http\Controllers\Purchasing\SupplierPalletController;
use App\Http\Controllers\RangeController;
use App\Http\Controllers\Reports\Insights;
use App\Http\Controllers\Reports\MarginReportController;
use App\Http\Controllers\Reports\SpoilageReportController;
use App\Http\Controllers\Reports\SubstitutionReportController;
use App\Http\Controllers\Stock\AdjustmentController;
use App\Http\Controllers\Stock\CountTaskController;
use App\Http\Controllers\Stock\ExpiringController;
use App\Http\Controllers\Stock\GiveawayController;
use App\Http\Controllers\Stock\MovementController;
use App\Http\Controllers\Stock\QuarantineController;
use App\Http\Controllers\Stock\StockController;
use App\Http\Controllers\Stock\StocktakeController;
use App\Http\Controllers\Stock\TransferController;
use App\Http\Controllers\Sync\SyncController;
use App\Http\Controllers\Warehouse\PickPackController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

// Company logo for email clients (public by design; serves only the logo).
Route::get('branding/logo', [BrandingController::class, 'logo'])->middleware('throttle:60,1')->name('branding.logo');

Route::middleware(['auth', 'active', '2fa.admin'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // Catalogue
    Route::get('products', [ProductController::class, 'index'])
        ->middleware('can:viewAny,App\Models\Product')->name('products.index');
    Route::get('products/create', [ProductController::class, 'create'])
        ->middleware('can:create,App\Models\Product')->name('products.create');
    Route::post('products', [ProductController::class, 'store'])
        ->middleware('can:create,App\Models\Product')->name('products.store');
    Route::get('products/{product}/edit', [ProductController::class, 'edit'])
        ->middleware('can:viewAny,App\Models\Product')->name('products.edit');
    Route::put('products/{product}', [ProductController::class, 'update'])
        ->middleware('can:update,product')->name('products.update');
    Route::get('products-search', [ProductController::class, 'search'])
        ->middleware('can:viewAny,App\Models\Product')->name('products.search');
    Route::get('barcodes/{barcode}', [ProductController::class, 'lookupBarcode'])
        ->middleware('can:viewAny,App\Models\Product')->name('barcodes.lookup');
    // Cost back-fill (D-11): report needs reports.view, changes need products.manage.
    Route::get('product-costs', [ProductCostController::class, 'index'])->middleware('can:reports.view')->name('product-costs.index');
    Route::get('product-costs/export', [ProductCostController::class, 'export'])->middleware('can:reports.view')->name('product-costs.export');
    Route::put('product-costs/{product}', [ProductCostController::class, 'update'])->middleware('can:products.manage')->name('product-costs.update');
    Route::post('product-costs/import/preview', [ProductCostController::class, 'preview'])->middleware('can:products.manage')->name('product-costs.preview');
    Route::post('product-costs/import/apply', [ProductCostController::class, 'apply'])->middleware('can:products.manage')->name('product-costs.apply');

    // Bulk product import: admin and warehouse manager (products.manage). Catalogue only.
    Route::middleware('can:products.manage')->prefix('product-import')->name('product-import.')->group(function () {
        Route::get('/', [ProductImportController::class, 'index'])->name('index');
        Route::get('template', [ProductImportController::class, 'template'])->name('template');
        Route::post('fetch', [ProductImportController::class, 'fetch'])->name('fetch');
        Route::post('upload', [ProductImportController::class, 'upload'])->name('upload');
        Route::put('revise', [ProductImportController::class, 'revise'])->name('revise');
        Route::post('apply', [ProductImportController::class, 'apply'])->name('apply');
    });

    // Barcode capture on a handheld: admins, managers and warehouse staff. Moving a barcode off another pack: managers and admins.
    Route::get('capture-barcodes', [BarcodeCaptureController::class, 'index'])->middleware('can:barcodes.capture')->name('barcode-capture.index');
    Route::post('capture-barcodes', [BarcodeCaptureController::class, 'store'])->middleware('can:barcodes.capture')->name('barcode-capture.store');
    Route::post('capture-barcodes/move', [BarcodeCaptureController::class, 'move'])->middleware('can:products.manage')->name('barcode-capture.move');
    // Barcode lookup (anyone who sees products); change, remove, move: managers and admins.
    Route::get('barcode-lookup', [BarcodeController::class, 'index'])->middleware('can:products.view')->name('barcodes.index');
    Route::put('barcode-lookup/{barcode}', [BarcodeController::class, 'update'])->middleware('can:products.manage')->name('barcodes.update');
    Route::delete('barcode-lookup/{barcode}', [BarcodeController::class, 'destroy'])->middleware('can:products.manage')->name('barcodes.destroy');
    Route::post('barcode-lookup/{barcode}/move', [BarcodeController::class, 'move'])->middleware('can:products.manage')->name('barcodes.move');

    // Batch tracking for products already holding stock: admin and warehouse manager.
    Route::get('batch-tracking', [BatchTrackingController::class, 'index'])->middleware('can:products.manage')->name('batch-tracking.index');
    Route::post('batch-tracking', [BatchTrackingController::class, 'apply'])->middleware('can:products.manage')->name('batch-tracking.apply');
    Route::post('batch-tracking/disable', [BatchTrackingController::class, 'disable'])->middleware('can:products.manage')->name('batch-tracking.disable');

    Route::get('product-packs', [ProductPackController::class, 'index'])->middleware('can:products.view')->name('product-packs.index');
    Route::get('product-packs/export', [ProductPackController::class, 'export'])->middleware('can:products.view')->name('product-packs.export');
    Route::post('product-packs/preview', [ProductPackController::class, 'preview'])->middleware('can:products.manage')->name('product-packs.preview');
    Route::post('product-packs/apply', [ProductPackController::class, 'apply'])->middleware('can:products.manage')->name('product-packs.apply');

    Route::post('ranges', [RangeController::class, 'store'])
        ->middleware('can:create,App\Models\Product')->name('ranges.store');
    Route::post('categories', [CategoryController::class, 'store'])
        ->middleware('can:create,App\Models\Product')->name('categories.store');

    Route::get('locations', [LocationController::class, 'index'])
        ->middleware('can:viewAny,App\Models\Location')->name('locations.index');
    Route::post('locations', [LocationController::class, 'store'])
        ->middleware('can:create,App\Models\Location')->name('locations.store');
    Route::put('locations/{location}', [LocationController::class, 'update'])
        ->middleware('can:update,location')->name('locations.update');

    // Stock
    Route::get('stock', [StockController::class, 'index'])->middleware('can:stock.view')->name('stock.index');
    Route::get('stock/movements', [MovementController::class, 'index'])->middleware('can:stock.view')->name('stock.movements');
    // Quarantine register (managers, admins) and expiring soon. Before stock/{product}.
    Route::get('stock/quarantine', [QuarantineController::class, 'index'])->middleware('can:stock.adjust')->name('quarantine.index');
    Route::post('stock/quarantine/write-off', [QuarantineController::class, 'writeOff'])->middleware('can:stock.adjust')->name('quarantine.write-off');
    Route::post('stock/quarantine/return', [QuarantineController::class, 'returnToSupplier'])->middleware('can:stock.adjust')->name('quarantine.return');
    Route::post('stock/quarantine/release', [QuarantineController::class, 'release'])->middleware('can:stock.transfer')->name('quarantine.release');
    Route::get('stock/expiring', [ExpiringController::class, 'index'])->middleware('can:stock.view')->name('expiring.index');
    Route::put('stock/expiring/settings', [ExpiringController::class, 'settings'])->middleware('can:reports.margin')->name('expiring.settings');
    // Give away: samples, gifts, favours, staff and internal use (managers, admins). Before stock/{product}.
    Route::get('stock/give-away', [GiveawayController::class, 'index'])->middleware('can:stock.adjust')->name('giveaways.index');
    Route::post('stock/give-away', [GiveawayController::class, 'store'])->middleware('can:stock.adjust')->name('giveaways.store');
    Route::put('stock/give-away/budget', [GiveawayController::class, 'budget'])->middleware('can:reports.margin')->name('giveaways.budget');
    Route::get('stock/{product}', [StockController::class, 'show'])->middleware('can:stock.view')->name('stock.show');
    Route::post('stock/{product}/adjustments', [AdjustmentController::class, 'store'])->middleware('can:stock.adjust')->name('stock.adjust');
    Route::post('stock/{product}/transfers', [TransferController::class, 'store'])->middleware('can:stock.transfer')->name('stock.transfer');

    Route::get('stocktakes', [StocktakeController::class, 'index'])->middleware('can:stocktakes.count')->name('stocktakes.index');
    Route::post('stocktakes', [StocktakeController::class, 'store'])->middleware('can:stocktakes.manage')->name('stocktakes.store');
    Route::get('stocktakes/{stocktake}', [StocktakeController::class, 'show'])->middleware('can:stocktakes.count')->name('stocktakes.show');
    Route::get('stocktakes/{stocktake}/export/{kind}/{format}', [StocktakeController::class, 'export'])->middleware('can:stocktakes.count')
        ->whereIn('kind', ['results', 'count-sheet'])->whereIn('format', ['xlsx', 'csv', 'pdf'])->name('stocktakes.export');
    Route::put('stocktakes/{stocktake}/lines/{line}', [StocktakeController::class, 'count'])->middleware('can:stocktakes.count')->name('stocktakes.count');
    Route::post('stocktakes/{stocktake}/lines', [StocktakeController::class, 'addLine'])->middleware('can:stocktakes.count')->name('stocktakes.lines.store');
    Route::post('stocktakes/{stocktake}/upload', [StocktakeController::class, 'upload'])->middleware('can:stocktakes.manage')->name('stocktakes.upload');
    Route::post('stocktakes/{stocktake}/upload/apply', [StocktakeController::class, 'applyUpload'])->middleware('can:stocktakes.manage')->name('stocktakes.upload.apply');
    Route::delete('stocktakes/{stocktake}/upload', [StocktakeController::class, 'discardUpload'])->middleware('can:stocktakes.manage')->name('stocktakes.upload.discard');
    Route::post('stocktakes/{stocktake}/post', [StocktakeController::class, 'post'])->middleware('can:stocktakes.manage')->name('stocktakes.post');
    Route::post('stocktakes/{stocktake}/cancel', [StocktakeController::class, 'cancel'])->middleware('can:stocktakes.manage')->name('stocktakes.cancel');
    Route::post('count-tasks/{countTask}/dismiss', [CountTaskController::class, 'dismiss'])->middleware('can:stocktakes.manage')->name('count-tasks.dismiss');

    // Purchasing
    Route::get('suppliers', [SupplierController::class, 'index'])->middleware('can:suppliers.view')->name('suppliers.index');
    Route::get('suppliers/create', [SupplierController::class, 'create'])->middleware('can:suppliers.manage')->name('suppliers.create');
    Route::post('suppliers', [SupplierController::class, 'store'])->middleware('can:suppliers.manage')->name('suppliers.store');
    Route::get('suppliers/{supplier}/edit', [SupplierController::class, 'edit'])->middleware('can:suppliers.view')->name('suppliers.edit');
    Route::put('suppliers/{supplier}', [SupplierController::class, 'update'])->middleware('can:suppliers.manage')->name('suppliers.update');
    // Pallet & minimum order (supplier page).
    Route::post('suppliers/{supplier}/pallet-specs', [SupplierPalletController::class, 'storeSpec'])->middleware('can:suppliers.manage')->name('suppliers.pallet-specs.store');
    Route::put('suppliers/{supplier}/pallet-specs/{spec}', [SupplierPalletController::class, 'updateSpec'])->middleware('can:suppliers.manage')->name('suppliers.pallet-specs.update');
    Route::put('suppliers/{supplier}/pallet-minimum', [SupplierPalletController::class, 'minimum'])->middleware('can:suppliers.manage')->name('suppliers.pallet-minimum');
    Route::put('suppliers/{supplier}/pallet-assignments', [SupplierPalletController::class, 'assign'])->middleware('can:suppliers.manage')->name('suppliers.pallet-assignments');

    // Reorder suggestions: anyone who sees POs; drafts and settings need purchase_orders.manage.
    Route::get('purchasing/reorder', [ReorderController::class, 'index'])->middleware('can:purchase_orders.view')->name('reorder.index');
    Route::put('purchasing/reorder/settings', [ReorderController::class, 'settings'])->middleware('can:purchase_orders.manage')->name('reorder.settings');
    Route::post('purchasing/reorder/draft', [ReorderController::class, 'draft'])->middleware('can:purchase_orders.manage')->name('reorder.draft');

    // Cash-aware purchasing: weekly budgets, cash out, slow movers.
    Route::get('purchasing/budgets', [PurchasingBudgetController::class, 'index'])->middleware('can:purchase_orders.view')->name('purchasing-budgets.index');
    Route::post('purchasing/budgets', [PurchasingBudgetController::class, 'store'])->middleware('can:purchase_orders.manage')->name('purchasing-budgets.store');
    Route::delete('purchasing/budgets/{budget}', [PurchasingBudgetController::class, 'destroy'])->middleware('can:purchase_orders.manage')->name('purchasing-budgets.destroy');
    Route::get('purchasing/cash-out', [PurchasingReportController::class, 'cashOut'])->middleware('can:purchase_orders.view')->name('purchasing.cash-out');
    Route::get('purchasing/slow-movers', [PurchasingReportController::class, 'slowMovers'])->middleware('can:purchase_orders.view')->name('purchasing.slow-movers');
    Route::get('purchasing/supplier-credits', [SupplierCreditController::class, 'index'])->middleware('can:purchase_orders.view')->name('supplier-credits.index');
    Route::post('purchasing/supplier-credits/{credit}/received', [SupplierCreditController::class, 'receive'])->middleware('can:purchase_orders.manage')->name('supplier-credits.receive');
    Route::post('purchase-orders/suggest', [PurchaseOrderController::class, 'suggest'])->middleware('can:purchase_orders.manage')->name('purchase-orders.suggest');
    // The PO form's pallet panel and "Fill pallet": calculations only, nothing is saved.
    Route::post('purchase-orders/pallet-preview', [PurchaseOrderController::class, 'palletPreview'])->middleware('can:purchase_orders.manage')->name('purchase-orders.pallet-preview');
    Route::post('purchase-orders/pallet-fill', [PurchaseOrderController::class, 'palletFill'])->middleware('can:purchase_orders.manage')->name('purchase-orders.pallet-fill');

    Route::get('purchase-orders', [PurchaseOrderController::class, 'index'])->middleware('can:purchase_orders.view')->name('purchase-orders.index');
    Route::get('purchase-orders/create', [PurchaseOrderController::class, 'create'])->middleware('can:purchase_orders.manage')->name('purchase-orders.create');
    Route::post('purchase-orders', [PurchaseOrderController::class, 'store'])->middleware('can:purchase_orders.manage')->name('purchase-orders.store');
    Route::get('purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show'])->middleware('can:purchase_orders.view')->name('purchase-orders.show');
    Route::get('purchase-orders/{purchaseOrder}/edit', [PurchaseOrderController::class, 'edit'])->middleware('can:purchase_orders.manage')->name('purchase-orders.edit');
    Route::put('purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update'])->middleware('can:purchase_orders.manage')->name('purchase-orders.update');
    Route::post('purchase-orders/{purchaseOrder}/approve', [PurchaseOrderController::class, 'approve'])->middleware('can:purchase_orders.manage')->name('purchase-orders.approve');
    Route::post('purchase-orders/{purchaseOrder}/paid', [PurchaseOrderController::class, 'markPaid'])->middleware('can:purchase_orders.manage')->name('purchase-orders.paid');
    Route::post('purchase-orders/{purchaseOrder}/sent', [PurchaseOrderController::class, 'markSent'])->middleware('can:purchase_orders.manage')->name('purchase-orders.sent');
    Route::post('purchase-orders/{purchaseOrder}/email', [PurchaseOrderController::class, 'email'])->middleware('can:purchase_orders.manage')->name('purchase-orders.email');
    Route::post('purchase-orders/{purchaseOrder}/emails/{email}/retry', [PurchaseOrderController::class, 'retryEmail'])->middleware('can:purchase_orders.manage')->name('purchase-orders.email.retry');
    Route::post('purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])->middleware('can:purchase_orders.manage')->name('purchase-orders.cancel');
    Route::post('purchase-orders/{purchaseOrder}/close', [PurchaseOrderController::class, 'closeShort'])->middleware('can:purchase_orders.manage')->name('purchase-orders.close');
    Route::get('purchase-orders/{purchaseOrder}/pdf', [PurchaseOrderController::class, 'pdf'])->middleware('can:purchase_orders.view')->name('purchase-orders.pdf');
    Route::get('purchase-orders/{purchaseOrder}/receive', [ReceiptController::class, 'create'])->middleware('can:receiving.perform')->name('purchase-orders.receive');
    Route::post('purchase-orders/{purchaseOrder}/receipts', [ReceiptController::class, 'store'])->middleware('can:receiving.perform')->name('purchase-orders.receipts.store');

    // Orders & fulfilment
    Route::get('customers', [CustomerController::class, 'index'])->middleware('can:orders.view')->name('customers.index');
    Route::get('customers/create', [CustomerController::class, 'create'])->middleware('can:orders.manage')->name('customers.create');
    Route::post('customers', [CustomerController::class, 'store'])->middleware('can:orders.manage')->name('customers.store');
    Route::get('customers/{customer}/edit', [CustomerController::class, 'edit'])->middleware('can:orders.view')->name('customers.edit');
    Route::put('customers/{customer}', [CustomerController::class, 'update'])->middleware('can:orders.manage')->name('customers.update');

    Route::get('orders', [OrderController::class, 'index'])->middleware('can:orders.view')->name('orders.index');
    Route::get('orders/create', [OrderController::class, 'create'])->middleware('can:orders.manage')->name('orders.create');
    Route::post('orders', [OrderController::class, 'store'])->middleware('can:orders.manage')->name('orders.store');
    Route::middleware('can:orders.manage')->prefix('orders/consolidate')->name('orders.consolidate.')->group(function () {
        Route::get('/', [ConsolidationController::class, 'index'])->name('index');
        Route::post('move', [ConsolidationController::class, 'move'])->name('move');
        Route::post('{order}/undo', [ConsolidationController::class, 'undo'])->name('undo');
        Route::put('trips', [ConsolidationController::class, 'trips'])->name('trips');
        Route::put('notice', [ConsolidationController::class, 'notice'])->name('notice');
    });
    Route::get('orders/next-date/{customer}', [OrderController::class, 'nextDate'])->middleware('can:orders.manage')->name('orders.next-date');
    Route::get('orders/{order}', [OrderController::class, 'show'])->middleware('can:orders.view')->name('orders.show');
    Route::post('orders/{order}/release-hold', [OrderController::class, 'releaseHold'])->middleware('can:orders.manage')->name('orders.release-hold');
    Route::put('orders/{order}/delivery-date', [OrderController::class, 'changeDeliveryDate'])->middleware('can:orders.manage')->name('orders.delivery-date');
    Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->middleware('can:orders.manage')->name('orders.cancel');
    Route::post('orders/{order}/clear-flags', [OrderController::class, 'clearFlags'])->middleware('can:orders.manage')->name('orders.clear-flags');
    Route::post('orders/{order}/lines/{line}/cancel-qty', [OrderController::class, 'cancelLineQty'])->middleware('can:orders.manage')->name('orders.lines.cancel-qty');
    // Substitutions: managers and admins, from the order page or a short pick on the handheld.
    Route::post('orders/{order}/lines/{line}/substitute', [SubstitutionController::class, 'store'])->middleware('can:orders.manage')->name('orders.substitute');
    Route::post('orders/{order}/substitutions/{substitution}/undo', [SubstitutionController::class, 'undo'])->middleware('can:orders.manage')->name('orders.substitutions.undo');

    Route::get('pick-lists', [PickListController::class, 'index'])->middleware('can:picking.perform')->name('pick-lists.index');
    Route::post('pick-lists', [PickListController::class, 'store'])->middleware('can:picking.perform')->name('pick-lists.store');
    Route::get('pick-lists/{pickList}', [PickListController::class, 'show'])->middleware('can:picking.perform')->name('pick-lists.show');
    Route::put('pick-lists/{pickList}/picked', [PickListController::class, 'record'])->middleware('can:picking.perform')->name('pick-lists.record');
    Route::post('pick-lists/{pickList}/dispatch', [PickListController::class, 'dispatch'])->middleware('can:picking.perform')->name('pick-lists.dispatch');
    Route::post('pick-lists/{pickList}/excess/{orderLine}', [PickListController::class, 'excess'])->middleware('can:picking.perform')->name('pick-lists.excess');
    Route::post('pick-lists/{pickList}/cancel', [PickListController::class, 'cancel'])->middleware('can:picking.perform')->name('pick-lists.cancel');

    // Mobile pick & pack by delivery run.
    Route::middleware('can:picking.perform')->prefix('pick')->name('pick.')->group(function () {
        Route::get('/', [PickPackController::class, 'queue'])->name('queue');
        Route::post('runs/{run}/start', [PickPackController::class, 'start'])->name('start');
        Route::get('runs/{run}', [PickPackController::class, 'manifest'])->name('manifest');
        Route::get('trips/{date}', [PickPackController::class, 'trips'])->where('date', '\d{4}-\d{2}-\d{2}')->name('trips');
        Route::post('runs/{run}/dispatch', [PickPackController::class, 'dispatchRun'])->name('dispatch');
        Route::post('lists/{pickList}/claim', [PickPackController::class, 'claim'])->name('claim');
        Route::get('lists/{pickList}', [PickPackController::class, 'work'])->name('work');
        Route::put('lists/{pickList}/lines/{line}', [PickPackController::class, 'record'])->name('record');
        Route::get('lists/{pickList}/pack', [PickPackController::class, 'packPage'])->name('pack');
        Route::put('lists/{pickList}/pack-progress', [PickPackController::class, 'progress'])->name('progress');
        Route::post('lists/{pickList}/orders/{order}/pack', [PickPackController::class, 'pack'])->name('pack.store');
        Route::get('lists/{pickList}/orders/{order}/slip', [PickPackController::class, 'slip'])->name('slip');
    });
    Route::put('orders/{order}/run', [OrderController::class, 'assignRun'])->middleware('can:orders.manage')->name('orders.run');
    Route::get('locations/labels', [LocationController::class, 'labels'])->middleware('can:locations.view')->name('locations.labels');

    // Reports: stock value at cost/sell and drop profitability. Managers and admins.
    Route::middleware('can:reports.margin')->prefix('reports/margin')->name('reports.margin.')->group(function () {
        Route::get('/', [MarginReportController::class, 'index'])->name('index');
        Route::put('settings', [MarginReportController::class, 'settings'])->name('settings');
        Route::get('export/{view}/{format}', [MarginReportController::class, 'export'])
            ->whereIn('view', ['stock', 'drops', 'real'])->whereIn('format', ['xlsx', 'csv'])->name('export');
    });
    Route::middleware('can:reports.margin')->prefix('reports/spoilage')->name('reports.spoilage.')->group(function () {
        Route::get('/', [SpoilageReportController::class, 'index'])->name('index');
        Route::get('export/{format}', [SpoilageReportController::class, 'export'])->whereIn('format', ['xlsx', 'csv'])->name('export');
    });
    Route::middleware('can:reports.margin')->prefix('reports/substitutions')->name('reports.substitutions.')->group(function () {
        Route::get('/', [SubstitutionReportController::class, 'index'])->name('index');
        Route::get('export/{format}', [SubstitutionReportController::class, 'export'])->whereIn('format', ['xlsx', 'csv'])->name('export');
    });
    // Stock insight reports (filters, page, XLSX/CSV export). Managers and admins.
    foreach ([
        'received' => Insights\StockReceivedController::class,
        'sold' => Insights\StockSoldController::class,
        'reconciliation' => Insights\ReconciliationController::class,
        'exceptions' => Insights\ExceptionsController::class,
        'giveaways' => Insights\GiveawayReportController::class,
    ] as $slug => $controller) {
        Route::middleware('can:reports.margin')->prefix("reports/{$slug}")->name("reports.{$slug}.")->group(function () use ($controller) {
            Route::get('/', [$controller, 'index'])->name('index');
            Route::get('export/{format}', [$controller, 'export'])->whereIn('format', ['xlsx', 'csv'])->name('export');
        });
    }
    Route::put('reports/exceptions/settings', [Insights\ExceptionsController::class, 'settings'])->middleware('can:reports.margin')->name('reports.exceptions.settings');

    // Finance → Income allocation (Profit First): admins only. Advice; never moves money.
    Route::middleware('can:finance.allocate')->prefix('finance/allocation')->name('finance.allocation.')->group(function () {
        Route::get('/', [IncomeAllocationController::class, 'index'])->name('index');
        Route::post('receipts', [IncomeAllocationController::class, 'storeReceipt'])->name('receipts.store');
        Route::post('receipts/import', [IncomeAllocationController::class, 'import'])->name('receipts.import');
        Route::delete('receipts/{receipt}', [IncomeAllocationController::class, 'destroyReceipt'])->name('receipts.destroy');
        Route::get('export', [IncomeAllocationController::class, 'export'])->name('export');
        Route::post('done', [IncomeAllocationController::class, 'done'])->name('done');
        Route::get('runs/{run}/export', [IncomeAllocationController::class, 'runExport'])->name('runs.export');
        Route::get('settings', [AllocationSettingsController::class, 'edit'])->name('settings');
        Route::put('settings', [AllocationSettingsController::class, 'update'])->name('settings.update');
        Route::post('staff', [AllocationSettingsController::class, 'storeStaff'])->name('staff.store');
        Route::put('staff/{staff}', [AllocationSettingsController::class, 'updateStaff'])->name('staff.update');
        Route::delete('staff/{staff}', [AllocationSettingsController::class, 'destroyStaff'])->name('staff.destroy');
    });

    Route::get('sync', [SyncController::class, 'index'])->middleware('can:sync.view')->name('sync.index');
    Route::post('sync/listings/{listing}/push', [SyncController::class, 'push'])->middleware('can:sync.manage')->name('sync.push');
    Route::put('sync/listings/{listing}', [SyncController::class, 'toggle'])->middleware('can:sync.manage')->name('sync.listings.update');
    Route::post('sync/listings-enable-all', [SyncController::class, 'enableAll'])->middleware('can:sync.manage')->name('sync.listings.enable-all');
    Route::post('sync/retry-failed', [SyncController::class, 'retryFailed'])->middleware('can:sync.manage')->name('sync.retry-failed');
    Route::post('sync/inbox/{inbox}/replay', [SyncController::class, 'replay'])->middleware('can:sync.manage')->name('sync.inbox.replay');
    Route::post('sync/inbox/{inbox}/dismiss', [SyncController::class, 'dismiss'])->middleware('can:sync.manage')->name('sync.inbox.dismiss');
    Route::post('sync/unmapped/{variant}/map', [SyncController::class, 'map'])->middleware('can:sync.manage')->name('sync.unmapped.map');
    Route::put('sync/substitutions/{substitution}', [SubstitutionController::class, 'channelDone'])->middleware('can:sync.manage')->name('sync.substitutions.update');

    Route::prefix('admin')->name('admin.')->group(function () {
        Route::get('settings', [SettingsController::class, 'edit'])->middleware('can:settings.manage')->name('settings.edit');
        Route::get('delivery-areas', [DeliveryAreaController::class, 'index'])->middleware('can:settings.manage')->name('delivery-areas.index');
        Route::post('delivery-areas', [DeliveryAreaController::class, 'store'])->middleware('can:settings.manage')->name('delivery-areas.store');
        Route::put('delivery-areas/{area}', [DeliveryAreaController::class, 'update'])->middleware('can:settings.manage')->name('delivery-areas.update');
        Route::put('settings', [SettingsController::class, 'update'])->middleware('can:settings.manage')->name('settings.update');
        Route::post('settings/test-email', [SettingsController::class, 'testEmail'])->middleware('can:settings.manage')->name('settings.test-email');
        Route::post('settings/logo', [SettingsController::class, 'storeLogo'])->middleware('can:settings.manage')->name('settings.logo.store');
        Route::delete('settings/logo', [SettingsController::class, 'destroyLogo'])->middleware('can:settings.manage')->name('settings.logo.destroy');

        Route::get('users', [UserController::class, 'index'])
            ->middleware('can:viewAny,App\Models\User')->name('users.index');
        Route::put('users/{user}/roles', [UserController::class, 'updateRoles'])
            ->middleware('can:updateRoles,user')->name('users.roles');
        Route::put('users/{user}/email', [UserController::class, 'updateEmail'])
            ->middleware('can:updateRoles,user')->name('users.email');
        Route::put('users/{user}/active', [UserController::class, 'setActive'])
            ->middleware('can:setActive,user')->name('users.active');
        Route::delete('users/{user}/two-factor', [UserController::class, 'resetTwoFactor'])
            ->middleware('can:setActive,user')->name('users.reset-two-factor');

        Route::post('invitations', [InvitationController::class, 'store'])
            ->middleware('can:create,App\Models\UserInvitation')->name('invitations.store');
        Route::post('invitations/{invitation}/resend', [InvitationController::class, 'resend'])
            ->middleware('can:create,App\Models\UserInvitation')->name('invitations.resend');
        Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])
            ->middleware('can:create,App\Models\UserInvitation')->name('invitations.destroy');

        Route::get('audit-log', [AuditLogController::class, 'index'])
            ->middleware('can:viewAny,App\Models\AuditLog')->name('audit.index');
    });
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
