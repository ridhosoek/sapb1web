<?php

use App\Http\Controllers\Admin\ApprovalNotificationController;
use App\Http\Controllers\Admin\ApprovalWorkflowController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\GoodsReceiptRecoveryController;
use App\Http\Controllers\Admin\IntegrationMonitorController;
use App\Http\Controllers\Admin\PurchaseRequestLinkController;
use App\Http\Controllers\Admin\PurchaseRequestReconciliationController;
use App\Http\Controllers\Admin\SystemConfigurationController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\ApprovalDecisionController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Finance\PaymentApprovalController;
use App\Http\Controllers\Finance\PaymentRequestController;
use App\Http\Controllers\Lookup\ItemLookupController;
use App\Http\Controllers\Lookup\ItemUomLookupController;
use App\Http\Controllers\Lookup\SerialLookupController;
use App\Http\Controllers\Lookup\VehicleLookupController;
use App\Http\Controllers\Operations\ApprovedDocumentPostController;
use App\Http\Controllers\Operations\DocumentAttachmentController;
use App\Http\Controllers\Operations\DocumentAuthorizationVerificationController;
use App\Http\Controllers\Operations\DocumentPrintController;
use App\Http\Controllers\Operations\GoodsIssueApprovalController;
use App\Http\Controllers\Operations\GoodsIssueAttachmentController;
use App\Http\Controllers\Operations\GoodsIssueController;
use App\Http\Controllers\Operations\GoodsReceiptDocumentationController;
use App\Http\Controllers\Operations\GoodsReceiptHistoryController;
use App\Http\Controllers\Operations\ItemMasterController;
use App\Http\Controllers\Operations\PurchaseProgressController;
use App\Http\Controllers\Operations\PurchaseProgressSyncController;
use App\Http\Controllers\Operations\PurchaseRequestCheckController;
use App\Http\Controllers\Operations\PurchaseRequestController;
use App\Http\Controllers\Operations\ReadyToReceiveController;
use App\Http\Controllers\Operations\SapDocumentDetailController;
use App\Http\Controllers\Operations\SparepartHistoryController;
use App\Http\Controllers\Operations\SparepartReportController;
use App\Http\Controllers\Operations\StockLedgerController;
use App\Http\Middleware\EnsureOperationalProfile;
use App\Http\Middleware\EnsureSapCompanySelected;
use App\Models\SapDocument;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

Route::get('/approvals/{step}/{token}', [ApprovalDecisionController::class, 'show'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('approvals.show');
Route::post('/approvals/{step}/{token}', [ApprovalDecisionController::class, 'decide'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('approvals.decide');
Route::get('/v/{document}/{authorization}', DocumentAuthorizationVerificationController::class)
    ->whereNumber('document')
    ->where('authorization', 'checked|approved')
    ->middleware(['signed', 'throttle:60,1'])
    ->name('document-authorizations.show');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
});

Route::middleware(['auth', 'auth.session', EnsureSapCompanySelected::class, EnsureOperationalProfile::class])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/account/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('/account/password', [PasswordController::class, 'update'])
        ->middleware('throttle:5,1')
        ->name('password.update');
    Route::get('/purchase-progress', PurchaseProgressController::class)->name('purchase-progress.index');
    Route::post('/purchase-progress/{document}/sync', PurchaseProgressSyncController::class)
        ->whereNumber('document')
        ->name('purchase-progress.sync');
    Route::get('/sparepart-expense-report', SparepartReportController::class)->name('sparepart-report.index');
    Route::get('/item-master', [ItemMasterController::class, 'index'])->name('item-master.index');
    Route::get('/item-master/{item}', [ItemMasterController::class, 'show'])
        ->whereNumber('item')
        ->name('item-master.show');
    Route::get('/stock-monitoring', fn () => to_route('sparepart-report.index'))->name('stock-monitoring.index');
    Route::get('/stock-monitoring/{stock}/ledger', StockLedgerController::class)
        ->whereNumber('stock')
        ->name('stock-monitoring.show');
    Route::get('/documents/{document}', SapDocumentDetailController::class)
        ->whereNumber('document')
        ->name('documents.show');
    Route::get('/documents/{document}/print', DocumentPrintController::class)
        ->whereNumber('document')
        ->name('documents.print');
    Route::post('/purchase-requests/{document}/check', PurchaseRequestCheckController::class)
        ->whereNumber('document')
        ->middleware('throttle:10,1')
        ->name('purchase-requests.check');
    Route::get('/document-attachments/{attachment}', DocumentAttachmentController::class)
        ->whereNumber('attachment')
        ->name('document-attachments.show');
    Route::post('/documents/{document}/post-approved', ApprovedDocumentPostController::class)
        ->whereNumber('document')
        ->middleware('can:manage-approval-workflows')
        ->name('documents.post-approved');

    Route::get('/purchase-requests', [PurchaseRequestController::class, 'index'])->name('purchase-requests.index');
    Route::get('/ready-to-receive', ReadyToReceiveController::class)->name('ready-to-receive.index');
    Route::get('/ready-to-receive/history', [GoodsReceiptHistoryController::class, 'index'])->name('ready-to-receive.history');
    Route::get('/ready-to-receive/history/{goodsReceipt}', [GoodsReceiptHistoryController::class, 'show'])
        ->whereNumber('goodsReceipt')
        ->name('ready-to-receive.history.show');
    Route::get('/ready-to-receive/{purchaseOrder}', [GoodsReceiptDocumentationController::class, 'show'])
        ->whereNumber('purchaseOrder')
        ->name('ready-to-receive.show');
    Route::get('/goods-issues', [GoodsIssueController::class, 'index'])->name('goods-issues.index');
    Route::post('/goods-issues/{document}/attachments', GoodsIssueAttachmentController::class)
        ->whereNumber('document')
        ->middleware('throttle:10,1')
        ->name('goods-issues.attachments.store');
    Route::get('/goods-issue-approvals', [GoodsIssueApprovalController::class, 'index'])
        ->middleware('can:approve-goods-issues')
        ->name('goods-issue-approvals.index');
    Route::post('/goods-issue-approvals/{step}', [GoodsIssueApprovalController::class, 'decide'])
        ->whereNumber('step')
        ->middleware(['can:approve-goods-issues', 'throttle:10,1'])
        ->name('goods-issue-approvals.decide');

    Route::middleware('can:create,'.SapDocument::class)->group(function () {
        Route::get('/purchase-requests/create', [PurchaseRequestController::class, 'create'])->name('purchase-requests.create');
        Route::post('/purchase-requests', [PurchaseRequestController::class, 'store'])->name('purchase-requests.store');
        Route::get('/purchase-requests/sparepart-history', SparepartHistoryController::class)
            ->middleware('throttle:60,1')
            ->name('purchase-requests.sparepart-history');
        Route::post('/ready-to-receive/{purchaseOrder}/attachments', [GoodsReceiptDocumentationController::class, 'store'])
            ->whereNumber('purchaseOrder')
            ->middleware('throttle:20,1')
            ->name('ready-to-receive.attachments.store');
        Route::post('/ready-to-receive/{purchaseOrder}/receive', [GoodsReceiptDocumentationController::class, 'receive'])
            ->whereNumber('purchaseOrder')
            ->middleware('throttle:10,1')
            ->name('ready-to-receive.receive');
        Route::get('/goods-issues/create', [GoodsIssueController::class, 'create'])->name('goods-issues.create');
        Route::post('/goods-issues', [GoodsIssueController::class, 'store'])->name('goods-issues.store');
    });

    Route::get('/admin/integration-monitor', IntegrationMonitorController::class)
        ->middleware('can:view-integration-monitor')
        ->name('admin.integration-monitor');
    Route::get('/admin/audit-logs', AuditLogController::class)
        ->middleware('can:view-audit-logs')
        ->name('admin.audit-logs.index');
    Route::post('/admin/goods-receipt-commands/{command}/release', GoodsReceiptRecoveryController::class)
        ->whereNumber('command')
        ->middleware(['can:release-uncertain-goods-receipts', 'throttle:10,1'])
        ->name('admin.goods-receipt-commands.release');
    Route::post('/admin/purchase-requests/{document}/reconcile', PurchaseRequestReconciliationController::class)
        ->whereNumber('document')
        ->middleware(['can:reconcile-uncertain-purchase-requests', 'throttle:10,1'])
        ->name('admin.purchase-requests.reconcile');
    Route::controller(PurchaseRequestLinkController::class)
        ->prefix('/admin/purchase-requests/{document}/link')
        ->middleware(['can:reconcile-uncertain-purchase-requests', 'throttle:10,1'])
        ->group(function () {
            Route::get('/', 'show')->whereNumber('document')->name('admin.purchase-requests.link');
            Route::post('/', 'store')->whereNumber('document')->name('admin.purchase-requests.link.store');
        });
    Route::resource('/admin/users', UserManagementController::class)
        ->only(['index', 'create', 'store', 'show', 'edit', 'update'])
        ->middleware('can:manage-users')
        ->names('admin.users');
    Route::resource('/admin/approval-workflows', ApprovalWorkflowController::class)
        ->only(['index', 'create', 'store', 'edit', 'update'])
        ->middleware('can:manage-approval-workflows')
        ->names('admin.approval-workflows');
    Route::post('/admin/approval-steps/{step}/email', ApprovalNotificationController::class)
        ->whereNumber('step')
        ->middleware('can:manage-approval-workflows')
        ->name('admin.approval-steps.email');

    Route::controller(PaymentRequestController::class)
        ->middleware('can:view-payment-requests')
        ->group(function () {
            Route::get('/payment-requests', 'index')->name('payment-requests.index');
            Route::get('/payment-requests/create', 'create')->name('payment-requests.create');
        });
    Route::get('/payment-approvals', PaymentApprovalController::class)
        ->middleware('can:approve-payment-requests')
        ->name('payment-approvals.index');
    Route::get('/admin/configuration', SystemConfigurationController::class)
        ->middleware('can:view-system-configuration')
        ->name('admin.configuration');

    Route::get('/lookups/vehicles', VehicleLookupController::class)->name('lookups.vehicles');
    Route::get('/lookups/items', ItemLookupController::class)->name('lookups.items');
    Route::get('/lookups/items/{item}/uoms', ItemUomLookupController::class)
        ->whereNumber('item')
        ->middleware('can:create,'.SapDocument::class)
        ->name('lookups.items.uoms');
    Route::get('/lookups/serials', SerialLookupController::class)->middleware('throttle:60,1')->name('lookups.serials');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
});
