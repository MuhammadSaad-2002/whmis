<?php

namespace App\Providers;

use App\Models\Booking;
use App\Models\Company;
use App\Models\Customer;
use App\Models\IncentiveRule;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\SampleIssue;
use App\Models\SampleReceipt;
use App\Models\StockAdjustment;
use App\Models\StockLoan;
use App\Models\User;
use App\Services\CustomerMonthlyIncentives;
use App\Support\PermissionCheck;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('view-supplier-details', fn (User $user) => $user->canViewSupplierDetails());
        Gate::define('view-customer-license', fn (User $user) => ! $user->isFieldBooker() && $user->can('customers.view'));
        Gate::define('view-customer-incentives', [CustomerMonthlyIncentives::class, 'canView']);
        Gate::define('configure-customer-incentives', fn (User $user) => $user->can('view-customer-incentives') && $user->can('customers.manage'));
        Gate::define('pay-customer-incentives', fn (User $user) => $user->can('view-customer-incentives') && $user->can('payments.manage') && $user->can('finance.post'));
        Gate::define('manage-own-account', fn (User $user) => ! $user->isFieldBooker());
        Gate::define('manage-employee-commissions', fn (User $user) => (! $user->hasAnyRole(['Booker', 'Salesman']) || $user->hasAnyRole(['Admin', 'Super Admin']))
            && app(PermissionCheck::class)->allowsAny($user, ['commission.manage']));

        Relation::enforceMorphMap([
            'finance_work_item' => \App\Models\FinanceWorkItem::class,
            'hr_department' => \App\Models\HrDepartment::class,
            'hr_designation' => \App\Models\HrDesignation::class,
            'employee' => \App\Models\Employee::class,
            'employee_salary' => \App\Models\EmployeeSalary::class,
            'employee_attendance' => \App\Models\EmployeeAttendance::class,
            'hr_leave_type' => \App\Models\HrLeaveType::class,
            'employee_leave' => \App\Models\EmployeeLeave::class,
            'payroll' => \App\Models\Payroll::class,
            'payroll_item' => \App\Models\PayrollItem::class,
            'hr_transaction' => \App\Models\HrTransaction::class,
            'customer' => Customer::class,
            'company' => Company::class,
            'product' => Product::class,
            'sales_invoice' => SalesInvoice::class,
            'purchase_invoice' => PurchaseInvoice::class,
            'stock_adjustment' => StockAdjustment::class,
            'payment' => Payment::class,
            'user' => User::class,
            'booking' => Booking::class,
            'incentive_rule' => IncentiveRule::class,
            'sales_return' => SalesReturn::class,
            'purchase_return' => PurchaseReturn::class,
            'sample_receipt' => SampleReceipt::class,
            'sample_issue' => SampleIssue::class,
            'stock_loan' => StockLoan::class,
            'role' => Role::class,
            'permission' => Permission::class,
        ]);
    }
}
