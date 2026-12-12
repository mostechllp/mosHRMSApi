<?php

namespace Database\Seeders;

use App\Http\Controllers\Api\Admin\Accounts\AccountantReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\ActivityReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\AutomationReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\BankingReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\BudgetReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\BusinessOverviewReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\CurrencyReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\PayableReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\PayablesReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\PaymentReceivedReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\ProjectsTimesheetReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\ProjectTimesheetReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\PurchaseExpenseReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\PurchasesExpensesReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\ReceivableReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\ReceivablesReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\RecurringInvoiceReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\RetentionReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\SalesReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\TaxReportApiController;
use App\Models\AccountsReportDefinition;
use Illuminate\Database\Seeder;

class AccountsReportDefinitionSeeder extends Seeder
{
    public function run(): void
    {
        $definitions = self::definitions();

        foreach ($definitions as $index => $def) {
            AccountsReportDefinition::updateOrCreate(
                ['slug' => $def['slug']],
                array_merge($def, [
                    'sort_order' => $index + 1,
                    'is_active'  => true,
                ])
            );
        }
    }

    /**
     * Canonical catalog of all built-in Accounts reports.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function definitions(): array
    {
        $items = [];

        $add = function (
            string $slug,
            string $name,
            string $category,
            string $categorySlug,
            string $controller,
            string $runAction,
            ?string $exportAction = null,
            ?string $formOptionsPath = null,
            bool $employeeAccessible = false,
            ?string $serviceClass = null,
            ?string $routePath = null
        ) use (&$items) {
            $route = $routePath ?? "reports/{$slug}";
            $items[] = [
                'slug'                  => $slug,
                'name'                  => $name,
                'category'              => $category,
                'category_slug'         => $categorySlug,
                'description'           => "{$name} ({$category})",
                'route_path'            => $route,
                'form_options_path'     => $formOptionsPath,
                'export_path'           => $exportAction ? "{$route}/export" : null,
                'controller_class'      => $controller,
                'run_action'            => $runAction,
                'export_action'         => $exportAction,
                'service_class'         => $serviceClass,
                'default_filters'       => ['date_range' => 'this_month'],
                'available_columns'     => null,
                'supports_scheduling'   => true,
                'supports_custom_clone' => true,
                'employee_accessible'   => $employeeAccessible,
            ];
        };

        // 1. Business Overview
        $bo = BusinessOverviewReportApiController::class;
        foreach ([
            ['profit-and-loss', 'Profit and Loss', 'profitAndLoss', 'exportProfitAndLoss'],
            ['profit-and-loss-schedule-iii', 'Profit and Loss (Schedule III)', 'profitAndLossScheduleIii', 'exportProfitAndLossScheduleIii'],
            ['horizontal-profit-and-loss', 'Horizontal Profit and Loss', 'horizontalProfitAndLoss', 'exportHorizontalProfitAndLoss'],
            ['cash-flow-statement', 'Cash Flow Statement', 'cashFlowStatement', 'exportCashFlowStatement'],
            ['balance-sheet', 'Balance Sheet', 'balanceSheet', 'exportBalanceSheet'],
            ['horizontal-balance-sheet', 'Horizontal Balance Sheet', 'horizontalBalanceSheet', 'exportHorizontalBalanceSheet'],
            ['balance-sheet-schedule-iii', 'Balance Sheet (Schedule III)', 'balanceSheetScheduleIii', 'exportBalanceSheetScheduleIii'],
            ['business-performance-ratios', 'Business Performance Ratios', 'businessPerformanceRatios', 'exportBusinessPerformanceRatios'],
            ['cash-flow-forecasting', 'Cash Flow Forecasting', 'cashFlowForecasting', 'exportCashFlowForecasting'],
            ['movement-of-equity', 'Movement of Equity', 'movementOfEquity', 'exportMovementOfEquity'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Business Overview', 'business-overview', $bo, $run, $exp, "reports/{$slug}/form-options", true);
        }

        // 2. Sales
        $sales = SalesReportApiController::class;
        foreach ([
            ['sales-by-customer', 'Sales by Customer', 'salesByCustomer', 'exportSalesByCustomer'],
            ['sales-by-item', 'Sales by Item', 'salesByItem', 'exportSalesByItem'],
            ['sales-by-salesperson', 'Sales by Salesperson', 'salesBySalesperson', 'exportSalesBySalesperson'],
            ['sales-summary', 'Sales Summary', 'salesSummary', 'exportSalesSummary'],
            ['sales-channel-integrations-sync-summary', 'Sales Channel Integrations Sync Summary', 'salesChannelSyncSummary', 'exportSalesChannelSyncSummary'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Sales', 'sales', $sales, $run, $exp, 'reports/sales/form-options', false);
        }

        // 3. Receivables
        $rec = ReceivablesReportApiController::class;
        foreach ([
            ['ar-aging-summary', 'AR Aging Summary', 'arAgingSummary', 'exportArAgingSummary'],
            ['ar-aging-details', 'AR Aging Details', 'arAgingDetails', 'exportArAgingDetails'],
            ['invoice-details', 'Invoice Details', 'invoiceDetails', 'exportInvoiceDetails'],
            ['sales-order-details', 'Sales Order Details', 'salesOrderDetails', 'exportSalesOrderDetails'],
            ['delivery-challan-details', 'Delivery Challan Details', 'deliveryChallanDetails', 'exportDeliveryChallanDetails'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Receivables', 'receivables', $rec, $run, $exp, 'reports/receivables/form-options', false);
        }

        $recExt = ReceivableReportApiController::class;
        foreach ([
            ['quote-details', 'Quote Details', 'quoteDetails', 'exportQuoteDetails'],
            ['quote-item-details', 'Quote Item Details', 'quoteItemDetails', 'exportQuoteItemDetails'],
            ['customer-balance-summary', 'Customer Balance Summary', 'customerBalanceSummary', 'exportCustomerBalanceSummary'],
            ['receivable-summary', 'Receivable Summary', 'receivableSummary', 'exportReceivableSummary'],
            ['receivable-details', 'Receivable Details', 'receivableDetails', 'exportReceivableDetails'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Receivables', 'receivables', $recExt, $run, $exp, 'reports/receivables-extended/form-options', false);
        }

        // 4. Payments Received
        $pr = PaymentReceivedReportApiController::class;
        foreach ([
            ['payments-received', 'Payments Received', 'index', 'export'],
            ['time-to-get-paid', 'Time to Get Paid', 'timeToGetPaid', 'exportTimeToGetPaid'],
            ['credit-note-details', 'Credit Note Details', 'creditNoteDetails', 'exportCreditNoteDetails'],
            ['refund-history', 'Refund History', 'refundHistory', 'exportRefundHistory'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Payments Received', 'payments-received', $pr, $run, $exp, 'reports/payments-received/form-options', false);
        }

        // 5. Recurring Invoices
        $add(
            'recurring-invoice-details',
            'Recurring Invoice Details',
            'Recurring Invoices',
            'recurring-invoices',
            RecurringInvoiceReportApiController::class,
            'recurringInvoiceDetails',
            'exportRecurringInvoiceDetails',
            'reports/recurring-invoices/form-options',
            true
        );

        // 6. Payables
        $pay = PayablesReportApiController::class;
        foreach ([
            ['vendor-balance-summary', 'Vendor Balance Summary', 'vendorBalanceSummary', 'exportVendorBalanceSummary'],
            ['ap-aging-summary', 'AP Aging Summary', 'apAgingSummary', 'exportApAgingSummary'],
            ['ap-aging-details', 'AP Aging Details', 'apAgingDetails', 'exportApAgingDetails'],
            ['bill-details', 'Bill Details', 'billDetails', 'exportBillDetails'],
            ['vendor-credit-details', 'Vendor Credit Details', 'vendorCreditDetails', 'exportVendorCreditDetails'],
            ['payments-made', 'Payments Made', 'paymentsMade', 'exportPaymentsMade'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Payables', 'payables', $pay, $run, $exp, 'reports/payables/form-options', true);
        }

        $payExt = PayableReportApiController::class;
        foreach ([
            ['payables-refund-history', 'Payables Refund History', 'refundHistory', 'exportRefundHistory', 'reports/payables/refund-history'],
            ['purchase-order-details', 'Purchase Order Details', 'purchaseOrderDetails', 'exportPurchaseOrderDetails', 'reports/purchase-order-details'],
            ['purchase-orders-by-vendor', 'Purchase Orders by Vendor', 'purchaseOrdersByVendor', 'exportPurchaseOrdersByVendor', 'reports/purchase-orders-by-vendor'],
            ['purchase-order-by-item', 'Purchase Order by Item', 'purchaseOrderByItem', 'exportPurchaseOrderByItem', 'reports/purchase-order-by-item'],
            ['payable-summary', 'Payable Summary', 'payableSummary', 'exportPayableSummary', 'reports/payable-summary'],
            ['payable-details', 'Payable Details', 'payableDetails', 'exportPayableDetails', 'reports/payable-details'],
        ] as [$slug, $name, $run, $exp, $routePath]) {
            $add($slug, $name, 'Payables', 'payables', $payExt, $run, $exp, 'reports/payables-extended/form-options', false, null, $routePath);
        }

        // 7. Purchases and Expenses
        $pe = PurchasesExpensesReportApiController::class;
        foreach ([
            ['purchases-by-vendor', 'Purchases by Vendor', 'purchasesByVendor', 'exportPurchasesByVendor'],
            ['purchases-by-item', 'Purchases by Item', 'purchasesByItem', 'exportPurchasesByItem'],
            ['expense-details', 'Expense Details', 'expenseDetails', 'exportExpenseDetails'],
            ['expenses-by-category', 'Expenses by Category', 'expensesByCategory', 'exportExpensesByCategory'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Purchases and Expenses', 'purchases-and-expenses', $pe, $run, $exp, 'reports/purchases-and-expenses/form-options', true);
        }

        $peExt = PurchaseExpenseReportApiController::class;
        foreach ([
            ['expenses-by-customer', 'Expenses by Customer', 'expensesByCustomer', 'exportExpensesByCustomer'],
            ['expenses-by-project', 'Expenses by Project', 'expensesByProject', 'exportExpensesByProject'],
            ['expenses-by-employee', 'Expenses by Employee', 'expensesByEmployee', 'exportExpensesByEmployee'],
            ['billable-expense-details', 'Billable Expense Details', 'billableExpenseDetails', 'exportBillableExpenseDetails'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Purchases and Expenses', 'purchases-and-expenses', $peExt, $run, $exp, 'reports/purchases-expenses/form-options', false);
        }

        // 8. Taxes
        $tax = TaxReportApiController::class;
        foreach ([
            ['tds-summary', 'TDS Summary', 'tdsSummary', 'exportTdsSummary'],
            ['tds-receivable-summary', 'TDS Receivable Summary', 'tdsReceivableSummary', 'exportTdsReceivableSummary'],
            ['tcs-payable-summary', 'TCS Payable Summary', 'tcsPayableSummary', 'exportTcsPayableSummary'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Taxes', 'taxes', $tax, $run, $exp, 'reports/taxes/form-options', true);
        }

        // 9. Banking
        $add('reconciliation-status', 'Reconciliation Status', 'Banking', 'banking', BankingReportApiController::class, 'reconciliationStatus', 'exportReconciliationStatus', 'reports/banking/form-options', true);

        // 10. Projects and Timesheet
        $pt = ProjectsTimesheetReportApiController::class;
        foreach ([
            ['timesheet-details', 'Timesheet Details', 'timesheetDetails', 'exportTimesheetDetails'],
            ['timesheet-profitability-summary', 'Timesheet Profitability Summary', 'timesheetProfitabilitySummary', 'exportTimesheetProfitabilitySummary'],
            ['project-summary', 'Project Summary', 'projectSummary', 'exportProjectSummary'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Projects and Timesheet', 'projects-timesheet', $pt, $run, $exp, 'reports/projects-timesheet/form-options', true);
        }

        $ptExt = ProjectTimesheetReportApiController::class;
        foreach ([
            ['project-details', 'Project Details', 'projectDetails', 'exportProjectDetails'],
            ['projects-cost-summary', 'Projects Cost Summary', 'projectsCostSummary', 'exportProjectsCostSummary'],
            ['projects-revenue-summary', 'Projects Revenue Summary', 'projectsRevenueSummary', 'exportProjectsRevenueSummary'],
            ['projects-performance-summary', 'Projects Performance Summary', 'projectsPerformanceSummary', 'exportProjectsPerformanceSummary'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Projects and Timesheet', 'projects-timesheet', $ptExt, $run, $exp, 'reports/projects-timesheet-extended/form-options', false);
        }

        // 11. Retention
        $add('renewal-failures', 'Renewal Failures', 'Retention', 'retention', RetentionReportApiController::class, 'renewalFailures', 'exportRenewalFailures', 'reports/retention/form-options', true);

        // 12. Budgets
        $add('budget-vs-actuals', 'Budget vs Actuals', 'Budgets', 'budgets', BudgetReportApiController::class, 'budgetVsActuals', 'exportBudgetVsActuals', 'reports/budgets/form-options', false);

        // 13. Currency
        $cur = CurrencyReportApiController::class;
        $add('realized-gain-or-loss', 'Realized Gain or Loss', 'Currency', 'currency', $cur, 'realizedGainOrLoss', 'exportRealizedGainOrLoss', 'reports/currency/form-options', false);
        $add('unrealized-gain-or-loss', 'Unrealized Gain or Loss', 'Currency', 'currency', $cur, 'unrealizedGainOrLoss', 'exportUnrealizedGainOrLoss', 'reports/currency/form-options', false);

        // 14. Activity
        $act = ActivityReportApiController::class;
        foreach ([
            ['system-mails', 'System Mails', 'systemMails', 'exportSystemMails'],
            ['activity-logs', 'Activity Logs', 'activityLogs', 'exportActivityLogs'],
            ['exception-report', 'Exception Report', 'exceptionReport', 'exportExceptionReport'],
            ['portal-activities', 'Portal Activities', 'portalActivities', 'exportPortalActivities'],
            ['customer-reviews', 'Customer Reviews', 'customerReviews', 'exportCustomerReviews'],
            ['api-usage', 'API Usage', 'apiUsage', 'exportApiUsage'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Activity', 'activity', $act, $run, $exp, 'reports/activity/form-options', false);
        }

        // 15. Automation
        $auto = AutomationReportApiController::class;
        foreach ([
            ['scheduled-date-workflow-rules', 'Scheduled Date Workflow Rules', 'scheduledDateWorkflowRules', 'exportScheduledDateWorkflowRules'],
            ['scheduled-time-workflow-actions', 'Scheduled Time Workflow Actions', 'scheduledTimeWorkflowActions', 'exportScheduledTimeWorkflowActions'],
            ['workflow-execution-logs', 'Workflow Execution Logs', 'workflowExecutionLogs', 'exportWorkflowExecutionLogs'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Automation', 'automation', $auto, $run, $exp, 'reports/automation/form-options', false);
        }

        // 16. Accountant
        $acc = AccountantReportApiController::class;
        foreach ([
            ['account-type-summary', 'Account Type Summary', 'accountTypeSummary', 'exportAccountTypeSummary'],
            ['general-ledger', 'General Ledger', 'generalLedger', 'exportGeneralLedger'],
            ['detailed-general-ledger', 'Detailed General Ledger', 'detailedGeneralLedger', 'exportDetailedGeneralLedger'],
            ['trial-balance', 'Trial Balance', 'trialBalance', 'exportTrialBalance'],
            ['account-transactions', 'Account Transactions', 'accountTransactions', 'exportAccountTransactions'],
            ['account-type-transactions', 'Account Type Transactions', 'accountTypeTransactions', 'exportAccountTypeTransactions'],
            ['day-book', 'Day Book', 'dayBook', 'exportDayBook'],
            ['journal-report', 'Journal Report', 'journalReport', 'exportJournalReport'],
        ] as [$slug, $name, $run, $exp]) {
            $add($slug, $name, 'Accountant', 'accountant', $acc, $run, $exp, 'reports/accountant/form-options', true);
        }

        return $items;
    }
}
