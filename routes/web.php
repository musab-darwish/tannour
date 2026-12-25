<?php

use App\Enums\Permission;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\BakeryLogoController;
use App\Http\Controllers\CostReportPrintController;
use App\Http\Controllers\DebtReportPrintController;
use App\Http\Controllers\FlourWithdrawalPrintController;
use App\Http\Controllers\InitiativeProofController;
use App\Http\Controllers\InitiativeReportController;
use App\Http\Controllers\InstitutionPaymentReceiptController;
use App\Http\Controllers\InstitutionStatementPrintController;
use App\Http\Controllers\InvoicePrintController;
use App\Http\Controllers\PayrollPayslipsPrintController;
use App\Http\Controllers\ProductionReportPrintController;
use App\Http\Controllers\SalesReportPrintController;
use App\Http\Controllers\ShiftReportPrintController;
use App\Http\Controllers\StockReportPrintController;
use App\Http\Controllers\WorkerReportPrintController;
use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Middleware\EnsureUserIsActive;
use App\Livewire\Activity;
use App\Livewire\Attendance;
use App\Livewire\Auth\ChangePassword;
use App\Livewire\Auth\Login;
use App\Livewire\Customers;
use App\Livewire\Expenses;
use App\Livewire\Flour;
use App\Livewire\Home;
use App\Livewire\Initiatives;
use App\Livewire\Institutions;
use App\Livewire\Invoices;
use App\Livewire\Materials;
use App\Livewire\Orders;
use App\Livewire\Payroll;
use App\Livewire\Prices;
use App\Livewire\ProductCounts;
use App\Livewire\Production;
use App\Livewire\Purchases;
use App\Livewire\Reports;
use App\Livewire\Roles;
use App\Livewire\Sales;
use App\Livewire\Settings;
use App\Livewire\Shifts;
use App\Livewire\StockCounts;
use App\Livewire\Suppliers;
use App\Livewire\Transfers;
use App\Livewire\Users;
use App\Livewire\Workers;
use App\Models\FlourDeposit;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\ProductionBatch;
use App\Models\StockCount;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::livewire('/login', Login::class)->name('login');
});

// Everything else requires a signed-in, still-active user.
// `auth.session` ends a session as soon as its user's password changes.
Route::middleware(['auth', 'auth.session', EnsureUserIsActive::class])->group(function (): void {
    Route::post('/logout', LogoutController::class)->name('logout');
    Route::livewire('/password', ChangePassword::class)->name('password.edit');

    // A user holding a temporary password can reach only the two routes above.
    Route::middleware(EnsurePasswordIsChanged::class)->group(function (): void {
        Route::livewire('/', Home::class)->name('home');

        Route::livewire('/sell', Sales\Counter::class)
            ->middleware('can:'.Permission::CreateSales->value)
            ->name('sell');

        Route::livewire('/sell/paper', Sales\PaperBook::class)
            ->middleware('can:'.Permission::CreateSales->value)
            ->name('sell.paper');

        Route::livewire('/shift', Shifts\Current::class)
            ->middleware('can:'.Permission::ManageShifts->value)
            ->name('shift');

        Route::livewire('/shifts/{shift}/close', Shifts\Close::class)
            ->can('close', 'shift')
            ->name('shifts.close');

        Route::middleware('can:'.Permission::ManageUsers->value)->group(function (): void {
            Route::livewire('/users', Users\Index::class)->name('users.index');
            Route::livewire('/users/create', Users\Editor::class)->name('users.create');
            Route::livewire('/users/{user}/edit', Users\Editor::class)->name('users.edit');
        });

        Route::middleware('can:'.Permission::ManageRoles->value)->group(function (): void {
            Route::livewire('/roles', Roles\Index::class)->name('roles.index');
            Route::livewire('/roles/create', Roles\Editor::class)->name('roles.create');
            Route::livewire('/roles/{role}/edit', Roles\Editor::class)->name('roles.edit');
        });

        Route::middleware('can:'.Permission::ManageCustomers->value)->group(function (): void {
            Route::livewire('/customers', Customers\Index::class)->name('customers.index');
            Route::livewire('/customers/create', Customers\Editor::class)->name('customers.create');
            Route::livewire('/customers/{customer}/edit', Customers\Editor::class)->name('customers.edit');
        });

        Route::middleware('can:'.Permission::ManageInitiatives->value)->group(function (): void {
            Route::livewire('/initiatives', Initiatives\Index::class)->name('initiatives.index');
            Route::livewire('/initiatives/create', Initiatives\Editor::class)->name('initiatives.create');
            Route::livewire('/initiatives/sponsors', Initiatives\Sponsors::class)->name('initiatives.sponsors');
            Route::livewire('/initiatives/{initiative}', Initiatives\Show::class)->whereNumber('initiative')->name('initiatives.show');
            Route::livewire('/initiatives/{initiative}/bread', Initiatives\Bread::class)->name('initiatives.bread');
            Route::get('/initiatives/{initiative}/report', InitiativeReportController::class)->name('initiatives.report');
            Route::get('/initiatives/proofs/{exit}', InitiativeProofController::class)->name('initiatives.proof');
            Route::livewire('/initiatives/{initiative}/edit', Initiatives\Editor::class)->name('initiatives.edit');
        });

        Route::middleware('can:'.Permission::ManagePayroll->value)->group(function (): void {
            Route::livewire('/workers', Workers\Index::class)->name('workers.index');
            Route::livewire('/workers/create', Workers\Editor::class)->name('workers.create');
            Route::livewire('/workers/{worker}/edit', Workers\Editor::class)->name('workers.edit');
            Route::livewire('/payroll', Payroll\Draft::class)->name('payroll.draft');
            Route::livewire('/payroll/{payroll}', Payroll\Show::class)->whereNumber('payroll')->name('payroll.show');
            Route::get('/payroll/{payroll}/payslips', PayrollPayslipsPrintController::class)->whereNumber('payroll')->name('payroll.payslips');
        });

        Route::middleware('can:'.Permission::ViewReports->value)->group(function (): void {
            Route::livewire('/reports/sales', Reports\Sales::class)->name('reports.sales');
            Route::get('/reports/sales/print', SalesReportPrintController::class)->name('reports.sales.print');
            Route::livewire('/reports/production', Reports\Production::class)->name('reports.production');
            Route::get('/reports/production/print', ProductionReportPrintController::class)->name('reports.production.print');
            Route::livewire('/reports/shifts', Reports\Shifts::class)->name('reports.shifts');
            Route::get('/reports/shifts/print', ShiftReportPrintController::class)->name('reports.shifts.print');
            Route::livewire('/reports/debts', Reports\Debts::class)->name('reports.debts');
            Route::get('/reports/debts/print', DebtReportPrintController::class)->name('reports.debts.print');
            Route::livewire('/reports/stock', Reports\Stock::class)->name('reports.stock');
            Route::get('/reports/stock/print', StockReportPrintController::class)->name('reports.stock.print');
            Route::livewire('/reports/workers', Reports\Workers::class)->name('reports.workers');
            Route::get('/reports/workers/print', WorkerReportPrintController::class)->name('reports.workers.print');

            Route::middleware('can:'.Permission::ViewProfit->value)->group(function (): void {
                Route::livewire('/reports/cost', Reports\Cost::class)->name('reports.cost');
                Route::get('/reports/cost/print', CostReportPrintController::class)->name('reports.cost.print');
            });
        });

        Route::middleware('can:'.Permission::ManageExpenses->value)->group(function (): void {
            Route::livewire('/expenses', Expenses\Index::class)->name('expenses.index');
            Route::livewire('/expenses/categories', Expenses\Categories::class)->name('expenses.categories');
        });

        Route::livewire('/attendance', Attendance\Sheet::class)
            ->middleware('can:'.Permission::RecordAttendance->value)
            ->name('attendance');

        Route::livewire('/prices', Prices\Index::class)
            ->middleware('can:'.Permission::ManagePrices->value)
            ->name('prices.index');

        Route::livewire('/settings', Settings\Index::class)
            ->middleware('can:'.Permission::ManageSettings->value)
            ->name('settings.index');

        Route::livewire('/settings/transfer-methods', Settings\TransferMethods::class)
            ->middleware('can:'.Permission::ManageSettings->value)
            ->name('settings.transfer-methods');

        Route::get('/branding/logo', BakeryLogoController::class)->name('branding.logo');

        Route::livewire('/flour', Flour\Index::class)
            ->can('viewAny', FlourDeposit::class)
            ->name('flour.index');

        Route::livewire('/flour/receive', Flour\Receive::class)
            ->middleware('can:'.Permission::ManageFlourDeposits->value)
            ->name('flour.receive');

        Route::livewire('/materials', Materials\Index::class)
            ->can('viewAny', Material::class)
            ->name('materials.index');

        // Before purchases/{purchase}, so "daily" is never read as a purchase number.
        Route::livewire('/purchases/daily', Purchases\Daily::class)
            ->middleware('can:'.Permission::RecordDailyPurchases->value)
            ->name('purchases.daily');

        Route::livewire('/production/record', Production\Record::class)
            ->middleware('can:'.Permission::RecordProduction->value)
            ->name('production.record');

        Route::livewire('/production/verify', Production\Verify::class)
            ->middleware('can:'.Permission::VerifyProduction->value)
            ->name('production.verify');

        Route::livewire('/production/day', Production\Day::class)
            ->can('viewAny', ProductionBatch::class)
            ->name('production.day');

        Route::livewire('/product-counts', ProductCounts\Index::class)
            ->middleware('can:'.Permission::PerformProductCount->value)
            ->name('product-counts.index');

        Route::livewire('/stock-counts', StockCounts\Index::class)
            ->can('viewAny', StockCount::class)
            ->name('stock-counts.index');

        Route::livewire('/stock-counts/{count}', StockCounts\Show::class)
            ->can('view', 'count')
            ->whereNumber('count')
            ->name('stock-counts.show');

        Route::middleware('can:'.Permission::ManagePurchases->value)->group(function (): void {
            Route::livewire('/suppliers', Suppliers\Index::class)->name('suppliers.index');
            Route::livewire('/suppliers/{supplier}', Suppliers\Show::class)->name('suppliers.show');
            Route::livewire('/purchases', Purchases\Index::class)->name('purchases.index');
            Route::livewire('/purchases/create', Purchases\Create::class)->name('purchases.create');
            Route::livewire('/purchases/{purchase}', Purchases\Show::class)->whereNumber('purchase')->name('purchases.show');
        });

        Route::livewire('/materials/{material}', Materials\Show::class)
            ->can('viewAny', Material::class)
            ->name('materials.show');

        Route::livewire('/flour/deposits', Flour\Deposits::class)
            ->can('viewAny', FlourDeposit::class)
            ->name('flour.deposits');

        Route::livewire('/flour/deposits/{deposit}', Flour\Show::class)
            ->can('view', 'deposit')
            ->name('flour.show');

        // Authorized by FlourDepositPolicy::view inside the controller.
        Route::get('/flour/withdrawals/{withdrawal}/print', FlourWithdrawalPrintController::class)->name('flour.withdrawals.print');

        Route::livewire('/invoices', Invoices\Index::class)
            ->can('viewAny', Invoice::class)
            ->name('invoices.index');

        Route::livewire('/invoices/{invoice}', Invoices\Show::class)
            ->can('view', 'invoice')
            ->name('invoices.show');

        // Authorized by InvoicePolicy::print inside the controller.
        Route::get('/invoices/{invoice}/print', InvoicePrintController::class)->name('invoices.print');

        Route::livewire('/orders', Orders\Index::class)
            ->can('viewAny', Order::class)
            ->name('orders.index');

        Route::livewire('/orders/create', Orders\Editor::class)
            ->can('manage', Order::class)
            ->name('orders.create');

        Route::livewire('/orders/{order}/edit', Orders\Editor::class)
            ->can('manage', Order::class)
            ->whereNumber('order')
            ->name('orders.edit');

        Route::livewire('/institutions/{customer}/payments/create', Institutions\Payment::class)
            ->middleware('can:'.Permission::RecordPayments->value)
            ->whereNumber('customer')
            ->name('institutions.payments.create');

        Route::livewire('/institutions/{customer}/statement', Institutions\Statement::class)
            ->can('viewStatement', 'customer')
            ->whereNumber('customer')
            ->name('institutions.statement');

        Route::get('/institutions/{customer}/statement/print', InstitutionStatementPrintController::class)
            ->can('viewStatement', 'customer')
            ->whereNumber('customer')
            ->name('institutions.statement.print');

        // The controller checks the payment's institution, and that its money has arrived.
        Route::get('/institutions/payments/{payment}/receipt', InstitutionPaymentReceiptController::class)
            ->whereNumber('payment')
            ->name('institutions.payments.receipt');

        Route::livewire('/transfers/pending', Transfers\Pending::class)
            ->middleware('can:'.Permission::ConfirmTransfers->value)
            ->name('transfers.pending');

        Route::livewire('/activity', Activity\Index::class)
            ->middleware('can:'.Permission::ViewActivityLog->value)
            ->name('activity.index');
    });
});
