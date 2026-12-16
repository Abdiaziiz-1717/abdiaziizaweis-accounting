<?php

use Abdiaziizaweis\Accounting\Http\Controllers\AccountingAccountController;
use Abdiaziizaweis\Accounting\Http\Controllers\AccountingBootstrapController;
use Abdiaziizaweis\Accounting\Http\Controllers\AccountingExpenseCategoryMappingController;
use Abdiaziizaweis\Accounting\Http\Controllers\AccountingFixedAssetController;
use Abdiaziizaweis\Accounting\Http\Controllers\AccountingHealthController;
use Abdiaziizaweis\Accounting\Http\Controllers\AccountingJournalEntryController;
use Abdiaziizaweis\Accounting\Http\Controllers\AccountingPaymentMethodMappingController;
use Abdiaziizaweis\Accounting\Http\Controllers\AccountingReportController;
use Abdiaziizaweis\Accounting\Http\Controllers\AccountingSettingsController;
use Abdiaziizaweis\Accounting\Http\Controllers\AccountingTransactionController;
use Abdiaziizaweis\Accounting\Http\Controllers\AccountingTransferController;
use Abdiaziizaweis\Accounting\Http\Controllers\CustomReportController;
use Abdiaziizaweis\Accounting\Http\Controllers\OperationMappingController;
use Illuminate\Support\Facades\Route;

/*
| Routes sit behind config('accounting.middleware'), usually auth + context.
| When config('accounting.permissions.enabled') is true, destructive routes
| also require the mapped Gate via accounting.permission middleware.
*/

$permission = static function (string $key): array {
    if (! config('accounting.permissions.enabled', false)) {
        return [];
    }

    $ability = config("accounting.permissions.map.{$key}");
    if (! is_string($ability) || $ability === '') {
        return [];
    }

    return ['accounting.permission:'.$ability];
};

Route::get('/health', [AccountingHealthController::class, 'index']);

Route::post('/bootstrap', [AccountingBootstrapController::class, 'seed'])
    ->middleware($permission('bootstrap'));
Route::get('/settings', [AccountingSettingsController::class, 'show']);
Route::patch('/settings', [AccountingSettingsController::class, 'update'])
    ->middleware($permission('settings.write'));
Route::patch('/settings/close-period', [AccountingSettingsController::class, 'closePeriod'])
    ->middleware($permission('settings.close'));
Route::patch('/settings/reopen-period', [AccountingSettingsController::class, 'reopenPeriod'])
    ->middleware($permission('settings.close'));

Route::get('/accounts', [AccountingAccountController::class, 'index']);
Route::post('/accounts', [AccountingAccountController::class, 'store'])
    ->middleware($permission('accounts.write'));
Route::get('/accounts/trashed/list', [AccountingAccountController::class, 'trashed']);
Route::get('/accounts/{id}', [AccountingAccountController::class, 'show']);
Route::patch('/accounts/{id}', [AccountingAccountController::class, 'update'])
    ->middleware($permission('accounts.write'));
Route::delete('/accounts/{id}', [AccountingAccountController::class, 'destroy'])
    ->middleware($permission('accounts.write'));
Route::post('/accounts/{id}/restore', [AccountingAccountController::class, 'restore'])
    ->middleware($permission('accounts.write'));
Route::delete('/accounts/{id}/force', [AccountingAccountController::class, 'forceDestroy'])
    ->middleware($permission('accounts.write'));

Route::get('/journal-entries', [AccountingJournalEntryController::class, 'index']);
Route::post('/journal-entries', [AccountingJournalEntryController::class, 'store'])
    ->middleware($permission('journals.write'));
Route::get('/journal-entries/trashed/list', [AccountingJournalEntryController::class, 'trashed']);
Route::get('/journal-entries/{id}', [AccountingJournalEntryController::class, 'show']);
Route::patch('/journal-entries/{id}', [AccountingJournalEntryController::class, 'update'])
    ->middleware($permission('journals.write'));
Route::delete('/journal-entries/{id}', [AccountingJournalEntryController::class, 'destroy'])
    ->middleware($permission('journals.write'));
Route::post('/journal-entries/{id}/restore', [AccountingJournalEntryController::class, 'restore'])
    ->middleware($permission('journals.write'));

Route::get('/transactions', [AccountingTransactionController::class, 'index']);
Route::get('/transactions/unmapped', [AccountingTransactionController::class, 'unmapped']);
Route::post('/transactions/bulk-map', [AccountingTransactionController::class, 'bulkMap'])
    ->middleware($permission('transactions.map'));
Route::get('/transactions/{id}', [AccountingTransactionController::class, 'show']);
Route::post('/transactions/{id}/map', [AccountingTransactionController::class, 'map'])
    ->middleware($permission('transactions.map'));
Route::post('/transactions/{id}/unmap', [AccountingTransactionController::class, 'unmap'])
    ->middleware($permission('transactions.unmap'));

Route::get('/operations', [OperationMappingController::class, 'index']);
Route::get('/operations/{operationKey}', [OperationMappingController::class, 'show'])
    ->where('operationKey', '.*');
Route::put('/operations/{operationKey}', [OperationMappingController::class, 'replace'])
    ->where('operationKey', '.*')
    ->middleware($permission('operations.write'));

Route::get('/payment-method-mappings', [AccountingPaymentMethodMappingController::class, 'index']);
Route::post('/payment-method-mappings/upsert', [AccountingPaymentMethodMappingController::class, 'upsert'])
    ->middleware($permission('payment_method_mappings.write'));

Route::get('/expense-category-mappings', [AccountingExpenseCategoryMappingController::class, 'index']);
Route::post('/expense-category-mappings/upsert', [AccountingExpenseCategoryMappingController::class, 'upsert'])
    ->middleware($permission('expense_category_mappings.write'));

Route::get('/transfers', [AccountingTransferController::class, 'index']);
Route::post('/transfers', [AccountingTransferController::class, 'store'])
    ->middleware($permission('transfers.write'));
Route::get('/transfers/{id}', [AccountingTransferController::class, 'show']);
Route::delete('/transfers/{id}', [AccountingTransferController::class, 'destroy'])
    ->middleware($permission('transfers.write'));

Route::get('/fixed-assets', [AccountingFixedAssetController::class, 'index']);
Route::post('/fixed-assets', [AccountingFixedAssetController::class, 'store'])
    ->middleware($permission('fixed_assets.write'));
Route::post('/fixed-assets/run', [AccountingFixedAssetController::class, 'run'])
    ->middleware($permission('fixed_assets.write'));
Route::get('/fixed-assets/{id}', [AccountingFixedAssetController::class, 'show']);
Route::post('/fixed-assets/{id}/depreciate-units', [AccountingFixedAssetController::class, 'depreciateUnits'])
    ->middleware($permission('fixed_assets.write'));
Route::post('/fixed-assets/{id}/dispose', [AccountingFixedAssetController::class, 'dispose'])
    ->middleware($permission('fixed_assets.write'));

Route::prefix('reports')->group(function () {
    Route::get('/custom', [CustomReportController::class, 'index']);
    Route::get('/custom/{name}', [CustomReportController::class, 'show']);
    Route::get('/trial-balance', [AccountingReportController::class, 'trialBalance']);
    Route::get('/profit-and-loss', [AccountingReportController::class, 'profitAndLoss']);
    Route::get('/balance-sheet', [AccountingReportController::class, 'balanceSheet']);
    Route::get('/cash-flow', [AccountingReportController::class, 'cashFlow']);
    Route::get('/account-statement', [AccountingReportController::class, 'accountStatement']);
    Route::get('/journal-activity-by-month', [AccountingReportController::class, 'journalActivityByMonth']);
});
