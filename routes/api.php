<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\ForgotPasswordApiController;
use App\Http\Controllers\Api\Admin\OffboardingApiController;
use App\Http\Controllers\Api\Admin\OffboardingChecklistApiController;
use App\Http\Controllers\Api\Admin\EmployeeApiController;
use App\Http\Controllers\Api\Admin\OrganizationApiController;
use App\Http\Controllers\Api\Admin\CompanyApiController;
use App\Http\Controllers\Api\Admin\HRApiController;
use App\Http\Controllers\Api\Admin\TaskApiController;
use App\Http\Controllers\Api\Admin\HolidayApiController;
use App\Http\Controllers\Api\Admin\DashboardApiController;
use App\Http\Controllers\Api\Admin\PartyApiController;
use App\Http\Controllers\Api\Admin\Accounts\ChartOfAccountApiController;
use App\Http\Controllers\Api\Admin\Accounts\BudgetApiController;
use App\Http\Controllers\Api\Admin\Accounts\BulkUpdateApiController;
use App\Http\Controllers\Api\Admin\Accounts\PayableReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\TransactionLockingApiController;
use App\Http\Controllers\Api\Admin\Accounts\BankAccountApiController;
use App\Http\Controllers\Api\Admin\Accounts\PurchaseExpenseReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\CurrencyReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\BudgetReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\ActivityReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\AutomationReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\ProjectTimesheetReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\ReceivableReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\BillApiController;
use App\Http\Controllers\Api\Admin\Accounts\ContactPersonApiController;
use App\Http\Controllers\Api\Admin\Accounts\CreditNoteApiController;
use App\Http\Controllers\Api\Admin\Accounts\CurrencyAdjustmentApiController;
use App\Http\Controllers\Api\Admin\Accounts\CustomerApiController as AccountsCustomerApiController;
use App\Http\Controllers\Api\Admin\Accounts\DocumentApiController as AccountsDocumentApiController;
use App\Http\Controllers\Api\Admin\Accounts\DocumentFolderApiController as AccountsDocumentFolderApiController;
use App\Http\Controllers\Api\Admin\Accounts\InvoiceApiController;
use App\Http\Controllers\Api\Admin\Accounts\ItemApiController;
use App\Http\Controllers\Api\Admin\Accounts\ManualJournalApiController;
use App\Http\Controllers\Api\Admin\Accounts\PayablesReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\PaymentReceivedReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\PurchasesExpensesReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\RecurringInvoiceReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\SalesReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\TaxReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\ReceivablesReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\RetentionReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\ProjectApiController as AccountsProjectApiController;
use App\Http\Controllers\Api\Admin\Accounts\ProjectsTimesheetReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\PurchaseOrderApiController;
use App\Http\Controllers\Api\Admin\Accounts\RecurringBillApiController;
use App\Http\Controllers\Api\Admin\Accounts\RecurringExpenseApiController;
use App\Http\Controllers\Api\Admin\Accounts\AccountantReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\AccountsDashboardApiController;
use App\Http\Controllers\Api\Admin\Accounts\BankingReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\BusinessOverviewReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\ReportsHub\CustomReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\ReportsHub\ReportFavoriteApiController;
use App\Http\Controllers\Api\Admin\Accounts\ReportsHub\ReportHubApiController;
use App\Http\Controllers\Api\Admin\Accounts\ReportsHub\ReportShareApiController;
use App\Http\Controllers\Api\Admin\Accounts\ReportsHub\ScheduledReportApiController;
use App\Http\Controllers\Api\Admin\Accounts\TimesheetApiController;
use App\Http\Controllers\Api\Admin\Accounts\VendorApiController;
use App\Http\Controllers\Api\Admin\Accounts\VendorCreditApiController;
use App\Http\Controllers\Api\Admin\Accounts\DeliveryChallanApiController;
use App\Http\Controllers\Api\Admin\Accounts\PaymentMadeApiController;
use App\Http\Controllers\Api\Admin\Accounts\ExpenseApiController;
use App\Http\Controllers\Api\Admin\Accounts\PaymentReceiptApiController;
use App\Http\Controllers\Api\Admin\DocumentApiController;
use App\Http\Controllers\Api\Admin\FolderApiController;
use App\Http\Controllers\Api\Admin\LeaveApiController;
use App\Http\Controllers\Api\Admin\WfhApiController;
use App\Http\Controllers\Api\Admin\AttendanceApiController;
use App\Http\Controllers\Api\Admin\LeaveTypeApiController;
use App\Http\Controllers\Api\Admin\ReportApiController;
use App\Http\Controllers\Api\Admin\TaskReportApiController as AdminTaskReportApiController;
use App\Http\Controllers\Api\Admin\AttendanceRequestApiController as AdminAttendanceRequestApiController;
use App\Http\Controllers\Api\Admin\LeaveAllocationApiController;
use App\Http\Controllers\Api\Employee\EmployeePortalApiController;
use App\Http\Controllers\Api\Employee\EmployeeTaskApiController;
use App\Http\Controllers\Api\Employee\ProfileApiController;
use App\Http\Controllers\Api\Employee\AttendanceRequestApiController as EmployeeAttendanceRequestApiController;
use App\Http\Controllers\Api\Admin\FileApiController;
use App\Http\Controllers\Api\Admin\RoleApiController;
use App\Http\Controllers\Api\Admin\ModuleApiController;
use App\Http\Controllers\Api\Admin\UserApiController;
use App\Http\Controllers\Api\Admin\LeavePolicyController;
use App\Http\Controllers\Api\Admin\ProjectApiController;
use App\Http\Controllers\Api\Admin\ProjectAssignmentApiController;
use App\Http\Controllers\Api\Admin\ProjectCostApiController;
use App\Http\Controllers\Api\Admin\EmployeeBankDetailApiController;
use App\Http\Controllers\Api\Admin\EmployeeSalaryComponentApiController;
use App\Http\Controllers\Api\Admin\EmployeeOnboardingApiController;
use App\Http\Controllers\Api\Admin\WorkingHourApiController;
use App\Http\Controllers\Api\Admin\AssetTypeApiController;
use App\Http\Controllers\Api\Admin\AssetApiController;
use App\Http\Controllers\Api\Admin\PayrollController;
use App\Http\Controllers\Api\Admin\OffboardingChecklistCategoryController;
use App\Http\Controllers\Api\Admin\WarningApiController;
use App\Http\Controllers\Api\Admin\LeadApiController;
use App\Http\Controllers\Api\Admin\LeadFollowUpApiController;
use App\Http\Controllers\Api\Admin\LeadSettingsApiController;
use App\Http\Controllers\Api\Admin\CustomerApiController;
use App\Http\Controllers\Api\Admin\ActivityController;
use App\Http\Controllers\Api\Admin\QuotationController;
use App\Http\Controllers\Api\Admin\OpportunityApiController;
use App\Http\Controllers\Api\Admin\ProposalApiController;
use App\Http\Controllers\Api\Admin\ProductApiController;
use App\Http\Controllers\Api\Admin\OpportunitySettingsApiController;
use App\Http\Controllers\Api\Admin\CustomerSettingsApiController;
use App\Http\Controllers\Api\Admin\ActivitySettingsApiController;
use App\Http\Controllers\Api\Admin\ProductSettingsApiController;
use App\Http\Controllers\Api\Admin\CrmReportApiController;
use App\Http\Controllers\Api\Admin\CrmDashboardApiController;
use App\Http\Controllers\Api\Admin\CrmPermissionSettingsApiController;
use App\Http\Controllers\Api\Admin\QuotationSettingsApiController;
use App\Http\Controllers\Api\Admin\MeetingApiController;
use App\Http\Controllers\Api\CRM\LeadWebhookApiController;
use App\Http\Controllers\Api\Admin\Accounts\RecurringInvoiceApiController;
use App\Http\Controllers\Api\Admin\Accounts\QuoteApiController;
use App\Http\Controllers\Api\Admin\Accounts\SalesOrderApiController;
use App\Http\Controllers\Api\Admin\RegionalSettingsApiController;



/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Unified Auth Routes
Route::group(['prefix' => 'auth'], function () {
    Route::post('login', [LoginController::class, 'login']);
    Route::post('login/send-otp', [LoginController::class, 'sendLoginOtp']);
    Route::post('login/verify-otp', [LoginController::class, 'loginWithOtp']);
    Route::post('login-otp', [LoginController::class, 'loginWithOtp']);
    Route::post('logout', [LoginController::class, 'logout'])->middleware('auth:api');
    Route::get('me', [LoginController::class, 'me'])->middleware('auth:api');
    Route::post('refresh', [LoginController::class, 'refresh']);
    Route::get('me/permissions', [LoginController::class, 'getMyPermissions'])->middleware('auth:api');
    Route::get('me/sidebar-modules', [LoginController::class, 'getMySidebarModules'])->middleware('auth:api');

    Route::post('forgot-password', [ForgotPasswordApiController::class, 'sendResetCode']);
    Route::post('reset-password', [ForgotPasswordApiController::class, 'resetPassword']);
});

// Public Purchase Order Share Link APIs (no login required, validated by share_token)
Route::group(['prefix' => 'public'], function () {
    Route::get('purchase-orders/{token}', [PurchaseOrderApiController::class, 'showPublic']);
    Route::get('purchase-orders/{token}/pdf', [PurchaseOrderApiController::class, 'downloadPublicPdf']);
});

// CRM Inbound Lead Webhooks & Integrations (Facebook, Instagram, LinkedIn, WhatsApp, Zapier/Make)
Route::group(['prefix' => 'crm'], function () {
    // Meta Webhooks (Facebook Lead Ads, Instagram Lead Ads, WhatsApp Cloud API)
    Route::get('webhooks/meta', [LeadWebhookApiController::class, 'verifyMetaWebhook']);
    Route::post('webhooks/meta', [LeadWebhookApiController::class, 'handleMetaWebhook']);

    // Universal Secure Lead Webhook / Ingest API (Protected by CRM Secret Key / Token)
    Route::post('leads/webhook', [LeadWebhookApiController::class, 'ingestLead']);
    Route::post('leads/ingest', [LeadWebhookApiController::class, 'ingestLead']);
});

$registerAccountsReportsHubRoutes = static function (): void {
    Route::prefix('reports/hub')->group(function () {
        Route::get('home', [ReportHubApiController::class, 'home']);
        Route::get('categories', [ReportHubApiController::class, 'categories']);
        Route::post('visit', [ReportHubApiController::class, 'recordVisit']);

        Route::get('favorites', [ReportFavoriteApiController::class, 'index']);
        Route::post('favorites/toggle', [ReportFavoriteApiController::class, 'toggle']);

        Route::get('shared', [ReportShareApiController::class, 'sharedWithMe']);

        Route::get('my-reports', [CustomReportApiController::class, 'index']);
        Route::get('custom/create-options', [CustomReportApiController::class, 'createOptions']);
        Route::post('custom', [CustomReportApiController::class, 'store']);
        Route::get('custom/{id}', [CustomReportApiController::class, 'show'])->whereNumber('id');
        Route::put('custom/{id}', [CustomReportApiController::class, 'update'])->whereNumber('id');
        Route::delete('custom/{id}', [CustomReportApiController::class, 'destroy'])->whereNumber('id');
        Route::post('custom/{id}/clone', [CustomReportApiController::class, 'cloneReport'])->whereNumber('id');
        Route::match(['get', 'post'], 'custom/{id}/run', [CustomReportApiController::class, 'run'])->whereNumber('id');
        Route::get('custom/{id}/export', [CustomReportApiController::class, 'export'])->whereNumber('id');
        Route::get('custom/{id}/shares', [ReportShareApiController::class, 'showShares'])->whereNumber('id');
        Route::put('custom/{id}/shares', [ReportShareApiController::class, 'updateShares'])->whereNumber('id');

        Route::get('schedules', [ScheduledReportApiController::class, 'index']);
        Route::get('schedules/form-options', [ScheduledReportApiController::class, 'formOptions']);
        Route::post('schedules', [ScheduledReportApiController::class, 'store']);
        Route::get('schedules/{id}', [ScheduledReportApiController::class, 'show'])->whereNumber('id');
        Route::put('schedules/{id}', [ScheduledReportApiController::class, 'update'])->whereNumber('id');
        Route::patch('schedules/{id}/status', [ScheduledReportApiController::class, 'toggleStatus'])->whereNumber('id');
        Route::post('schedules/{id}/run-now', [ScheduledReportApiController::class, 'runNow'])->whereNumber('id');
        Route::delete('schedules/{id}', [ScheduledReportApiController::class, 'destroy'])->whereNumber('id');
        Route::get('schedules/{id}/logs', [ScheduledReportApiController::class, 'logs'])->whereNumber('id');
    });
};

// Regional & Currency Settings (readable by any authenticated user)
Route::group(['middleware' => 'auth:api'], function () {
    Route::get('settings/regional', [RegionalSettingsApiController::class, 'show']);
    Route::get('settings/regional/rate', [RegionalSettingsApiController::class, 'rate']);
});

// RBAC Management Routes
Route::group(['middleware' => 'auth:api', 'prefix' => 'admin'], function () {
    // Regional & Currency Settings (Admins only)
    Route::post('settings/regional', [RegionalSettingsApiController::class, 'update']);
    // Roles
    Route::apiResource('roles', RoleApiController::class);
    Route::get('roles/{role}/permissions', [RoleApiController::class, 'getPermissions']);
    Route::post('roles/{role}/permissions', [RoleApiController::class, 'updatePermissions']);

    // Modules
    Route::apiResource('modules', ModuleApiController::class);

    // Users
    Route::apiResource('users', UserApiController::class);
});

Route::group(['middleware' => 'auth:api', 'prefix' => 'admin'], function () use ($registerAccountsReportsHubRoutes) {
    // General File Download
    Route::get('download', [FileApiController::class, 'download']);

    // Dashboard
    Route::get('dashboard', [DashboardApiController::class, 'index'])->middleware('permission:dashboard.read');
    Route::get('dashboard/summary', [DashboardApiController::class, 'getSummaryStats'])->middleware('permission:dashboard.read');
    Route::get('dashboard/charts', [DashboardApiController::class, 'getDetailedChartData'])->middleware('permission:dashboard.read');
    Route::get('notifications', [DashboardApiController::class, 'getNotifications'])->middleware('permission:dashboard.read');
    Route::get('notifications/all', [DashboardApiController::class, 'getAllNotifications'])->middleware('permission:dashboard.read');
    Route::get('notifications/read', [DashboardApiController::class, 'getReadNotifications'])->middleware('permission:dashboard.read');
    Route::post('notifications/mark-all-as-read', [DashboardApiController::class, 'markAllAsRead'])->middleware('permission:dashboard.edit');
    Route::get('notifications/{id}', [DashboardApiController::class, 'showNotification'])->middleware('permission:dashboard.read');
    Route::post('notifications/{id}/mark-as-read', [DashboardApiController::class, 'markAsRead'])->middleware('permission:dashboard.edit');
    // Employees
    Route::get('employees', [EmployeeApiController::class, 'index'])->middleware('permission:employees.read');
    Route::get('active-employees', [EmployeeApiController::class, 'getActiveEmployees'])->middleware('permission:employees.read');
    Route::get('onboarding-employees', [EmployeeApiController::class, 'getOnboardingEmployees'])->middleware('permission:employees.read');
    Route::get('employees/{employee}', [EmployeeApiController::class, 'show'])->middleware('permission:employees.read');
    Route::post('employees', [EmployeeApiController::class, 'store'])->middleware('permission:employees.edit');
    Route::put('employees/{employee}', [EmployeeApiController::class, 'update'])->middleware('permission:employees.edit');
    Route::delete('employees/{employee}', [EmployeeApiController::class, 'destroy'])->middleware('permission:employees.delete');

    Route::post('employees/upload-temp', [EmployeeApiController::class, 'uploadTemp']);
    Route::post('employees/{employee}/update-status', [EmployeeApiController::class, 'updateStatus'])->middleware('permission:employees.edit');
    Route::put('employees/{employee}/status', [EmployeeApiController::class, 'updateStatus'])->middleware('permission:employees.edit');

    // Warning Messages
    Route::group(['prefix' => 'warnings', 'middleware' => 'permission:employees.edit'], function () {
        Route::get('/', [WarningApiController::class, 'index']);
        Route::post('/', [WarningApiController::class, 'store']);
        Route::get('/{id}', [WarningApiController::class, 'show']);
        Route::put('/{id}', [WarningApiController::class, 'update']);
        Route::delete('/{id}', [WarningApiController::class, 'destroy']);
        Route::post('/{id}/send-email', [WarningApiController::class, 'sendEmail']);
        Route::get('/{id}/attachment', [WarningApiController::class, 'downloadAttachment']);
    });

    // Onboarding
    Route::get('employees/onboard/details/{id?}', [EmployeeOnboardingApiController::class, 'getDetails'])->middleware('permission:employees.read');
    Route::post('employees/onboard/details/{id?}', [EmployeeOnboardingApiController::class, 'saveDetails'])->middleware('permission:employees.edit');
    Route::put('employees/onboard/details/{id?}', [EmployeeOnboardingApiController::class, 'updateDetails'])->middleware('permission:employees.edit');
    Route::get('employees/onboard/verification/{id?}', [EmployeeOnboardingApiController::class, 'getVerification'])->middleware('permission:employees.read');
    Route::post('employees/onboard/verification/{id?}', [EmployeeOnboardingApiController::class, 'saveVerification'])->middleware('permission:employees.edit');
    Route::put('employees/onboard/verification/{id?}', [EmployeeOnboardingApiController::class, 'updateVerification'])->middleware('permission:employees.edit');
    Route::post('employees/onboard/salary/{id?}', [EmployeeOnboardingApiController::class, 'saveSalary'])->middleware('permission:employees.edit');
    Route::put('employees/onboard/salary/{id?}', [EmployeeOnboardingApiController::class, 'saveSalary'])->middleware('permission:employees.edit');
    Route::get('employees/onboard/salary/{id?}', [EmployeeOnboardingApiController::class, 'getSalary'])->middleware('permission:employees.read');
    Route::post('employees/onboard/banks/{id?}', [EmployeeOnboardingApiController::class, 'saveBanks'])->middleware('permission:employees.edit');
    Route::put('employees/onboard/banks/{id?}', [EmployeeOnboardingApiController::class, 'saveBanks'])->middleware('permission:employees.edit');
    Route::get('employees/onboard/banks/{id?}', [EmployeeOnboardingApiController::class, 'getBanks'])->middleware('permission:employees.read');
    Route::get('employees/onboard/checklist/{id?}', [EmployeeOnboardingApiController::class, 'getChecklist'])->middleware('permission:employees.read');
    Route::post('employees/onboard/checklist/{id?}', [EmployeeOnboardingApiController::class, 'saveChecklist'])->middleware('permission:employees.edit');
    Route::put('employees/onboard/checklist/{id?}', [EmployeeOnboardingApiController::class, 'saveChecklist'])->middleware('permission:employees.edit');
    Route::post('employees/onboard/complete/{id?}', [EmployeeOnboardingApiController::class, 'complete'])->middleware('permission:employees.edit');
    Route::put('employees/onboard/complete/{id?}', [EmployeeOnboardingApiController::class, 'complete'])->middleware('permission:employees.edit');
    Route::get('employees/onboard/progress/{id?}', [EmployeeOnboardingApiController::class, 'getProgress'])->middleware('permission:employees.read');

    // Employee Bank Details
    Route::put('bank-details/{id}', [EmployeeBankDetailApiController::class, 'update'])->middleware('permission:employees.edit');
    Route::delete('bank-details/{id}', [EmployeeBankDetailApiController::class, 'destroy'])->middleware('permission:employees.edit');

    // Employee Salary Components
    Route::post('salary-components', [EmployeeSalaryComponentApiController::class, 'store'])->middleware('permission:employees.edit');
    Route::put('salary-components/{id}', [EmployeeSalaryComponentApiController::class, 'update'])->middleware('permission:employees.edit');
    Route::delete('salary-components/{id}', [EmployeeSalaryComponentApiController::class, 'destroy'])->middleware('permission:employees.edit');
    Route::get('salary-components/employee/{id}', [EmployeeSalaryComponentApiController::class, 'getSalaryComponents'])->middleware('permission:employees.edit');

    // Attendance
    Route::get('attendance/stats', [AttendanceApiController::class, 'stats'])->middleware('permission:attendance.read');
    Route::get('attendance', [AttendanceApiController::class, 'index'])->middleware('permission:attendance.read');
    Route::post('attendance', [AttendanceApiController::class, 'store'])->middleware('permission:attendance.edit');
    Route::put('attendance/{id}', [AttendanceApiController::class, 'update'])->middleware('permission:attendance.edit');
    Route::delete('attendance/{id}', [AttendanceApiController::class, 'destroy'])->middleware('permission:attendance.delete');
    Route::get('attendance/{attendanceId}/breaks', [AttendanceApiController::class, 'getBreaksByAttendanceId'])->middleware('permission:attendance.read');
    Route::get('attendance-breaks/{attendanceId}', [AttendanceApiController::class, 'getBreaksByAttendanceId'])->middleware('permission:attendance.read');
    Route::put('attendance/breaks/{id}', [AttendanceApiController::class, 'updateBreak'])->middleware('permission:attendance.edit');
    Route::delete('attendance/breaks/{id}', [AttendanceApiController::class, 'destroyBreak'])->middleware('permission:attendance.delete');
    Route::get('attendance/breaks/{id}', [AttendanceApiController::class, 'showBreak'])->middleware('permission:attendance.read');
    Route::post('attendance/upload', [AttendanceApiController::class, 'upload'])->middleware('permission:attendance.edit');
    Route::get('attendance/upload-status/{id}', [AttendanceApiController::class, 'uploadStatus'])->middleware('permission:attendance.read');
    Route::get('attendance/punch-in-today', [AttendanceApiController::class, 'punchInToday'])->middleware('permission:attendance.read');
    Route::get('attendance/punch-in-yesterday', [AttendanceApiController::class, 'punchInYesterday'])->middleware('permission:attendance.read');
    Route::get('attendance/punch-out-today', [AttendanceApiController::class, 'punchOutToday'])->middleware('permission:attendance.read');
    Route::get('attendance/late-comers', [AttendanceApiController::class, 'lateComers'])->middleware('permission:attendance.read');
    Route::get('attendance/absentees', [AttendanceApiController::class, 'absentees'])->middleware('permission:attendance.read');
    Route::post('attendance/notify-hr-missing-punch', [AttendanceApiController::class, 'notifyHrMissingPunch'])->middleware('permission:attendance.edit');
    Route::post('attendance/notify-hr-overtime', [AttendanceApiController::class, 'notifyHrOvertime'])->middleware('permission:attendance.edit');

    // Attendance Requests
    Route::get('attendance-requests', [AdminAttendanceRequestApiController::class, 'index'])->middleware('permission:attendance.read');
    Route::post('attendance-requests/{attendanceRequest}/status', [AdminAttendanceRequestApiController::class, 'updateStatus'])->middleware('permission:attendance.edit');
    Route::put('attendance-requests/{attendanceRequest}', [AdminAttendanceRequestApiController::class, 'update'])->middleware('permission:attendance.edit');
    Route::delete('attendance-requests/{attendanceRequest}', [AdminAttendanceRequestApiController::class, 'destroy'])->middleware('permission:attendance.delete');

    // Organizations & Companies
    Route::apiResource('organizations', OrganizationApiController::class);
    Route::apiResource('companies', CompanyApiController::class);
    Route::apiResource('parties', PartyApiController::class);
    Route::apiResource('documents', DocumentApiController::class);
    Route::apiResource('folders', FolderApiController::class);
    Route::post('documents/upload', [DocumentApiController::class, 'upload']);
    Route::get('documents-folders', [DocumentApiController::class, 'getFolders']);
    Route::get('shareable-users', [DocumentApiController::class, 'getShareableUsers']);

    // Projects
    Route::get('projects/eligible-managers', [ProjectApiController::class, 'getEligibleManagers']);
    Route::get('projects/statuses', [ProjectApiController::class, 'getStatuses']);
    Route::get('projects/expiry-notifications', [ProjectApiController::class, 'getExpiryNotifications']);
    Route::post('projects/send-expiry-notifications', [ProjectApiController::class, 'sendExpiryNotifications']);
    // Project Cost & Financial Analysis
    Route::get('projects/cost/export', [ProjectCostApiController::class, 'export']);
    Route::get('projects/cost/export/excel', [ProjectCostApiController::class, 'exportExcel']);
    Route::get('projects/cost/export/pdf', [ProjectCostApiController::class, 'exportPdf']);
    Route::get('projects/cost', [ProjectCostApiController::class, 'index']);
    Route::get('projects/cost/{projectId}', [ProjectCostApiController::class, 'show']);
    Route::apiResource('projects', ProjectApiController::class);
    Route::get('project-assignments', [ProjectAssignmentApiController::class, 'index']);
    Route::get('project-assignments/{id}', [ProjectAssignmentApiController::class, 'show']);
    Route::post('employees/projects', [ProjectAssignmentApiController::class, 'assign']);

    Route::get('project-cost/export', [ProjectCostApiController::class, 'export']);
    Route::get('project-cost/export/excel', [ProjectCostApiController::class, 'exportExcel']);
    Route::get('project-cost/export/pdf', [ProjectCostApiController::class, 'exportPdf']);
    Route::get('project-cost', [ProjectCostApiController::class, 'index']);
    Route::get('project-cost/{projectId}', [ProjectCostApiController::class, 'show']);

    // Tasks
    Route::get('tasks/employees', [TaskApiController::class, 'listEmployees']);
    Route::apiResource('tasks', TaskApiController::class);
    Route::get('projects/{projectId}/tasks', [TaskApiController::class, 'tasksByProject']);
    Route::patch('tasks/{taskId}/status', [EmployeeTaskApiController::class, 'updateStatus']);

    // HR Modules
    Route::get('designations', [HRApiController::class, 'indexDesignations']);
    Route::post('designations', [HRApiController::class, 'storeDesignation']);
    Route::get('designations/{designation}', [HRApiController::class, 'showDesignation']);
    Route::put('designations/{designation}', [HRApiController::class, 'updateDesignation']);
    Route::delete('designations/{designation}', [HRApiController::class, 'destroyDesignation']);

    Route::get('departments', [HRApiController::class, 'indexDepartments']);
    Route::post('departments', [HRApiController::class, 'storeDepartment']);
    Route::get('departments/{department}', [HRApiController::class, 'showDepartment']);
    Route::put('departments/{department}', [HRApiController::class, 'updateDepartment']);
    Route::delete('departments/{department}', [HRApiController::class, 'destroyDepartment']);

    // Leave Management (Admin side)
    Route::get('leaves', [LeaveApiController::class, 'index'])->middleware('permission:leaves.read');
    Route::get('leaves/{leaveRequest}', [LeaveApiController::class, 'show'])->middleware('permission:leaves.read');
    Route::post('leaves/{leaveRequest}/status', [LeaveApiController::class, 'updateStatus'])->middleware('permission:leaves.edit');

    // WFH Requests (Admin side)
    Route::get('wfh-requests', [WfhApiController::class, 'index'])->middleware('permission:leaves.read');
    Route::get('wfh-requests/{wfhRequest}', [WfhApiController::class, 'show'])->middleware('permission:leaves.read');
    Route::put('wfh-requests/{wfhRequest}', [WfhApiController::class, 'update'])->middleware('permission:leaves.edit');
    Route::delete('wfh-requests/{wfhRequest}', [WfhApiController::class, 'destroy'])->middleware('permission:leaves.delete');
    Route::post('wfh-requests/{wfhRequest}/status', [WfhApiController::class, 'updateStatus'])->middleware('permission:leaves.edit');

    // Leave Types (Admin side)
    Route::apiResource('leave-types', LeaveTypeApiController::class)->middleware('permission:leaves.read');
    Route::get('get-active-leave-types', [LeaveTypeApiController::class, 'getLeaveTypes'])->middleware('permission:leaves.read');
    Route::post('leave-types/{leaveType}/status', [LeaveTypeApiController::class, 'updateStatus'])->middleware('permission:leaves.edit');

    // Leave policy
    Route::get('/leave-policies', [LeavePolicyController::class, 'index'])->middleware('permission:leaves.read');
    Route::post('/leave-policies', [LeavePolicyController::class, 'store'])->middleware('permission:leaves.edit');
    Route::get('/leave-policies/{id}', [LeavePolicyController::class, 'show'])->middleware('permission:leaves.read');
    Route::put('/leave-policies/{id}', [LeavePolicyController::class, 'update'])->middleware('permission:leaves.edit');
    Route::delete('/leave-policies/{id}', [LeavePolicyController::class, 'destroy'])->middleware('permission:leaves.delete');

    // Working Hours
    Route::get('working-hours', [WorkingHourApiController::class, 'index'])->middleware('permission:settings.read');
    Route::post('working-hours', [WorkingHourApiController::class, 'store'])->middleware('permission:settings.edit');

    // Leave Allocations
    Route::get('leave-allocations', [LeaveAllocationApiController::class, 'index'])->middleware('permission:leaves.read');
    Route::get('leave-allocations/{employee}', [LeaveAllocationApiController::class, 'show'])->middleware('permission:leaves.read');
    Route::post('leave-allocations/{employee}', [LeaveAllocationApiController::class, 'update'])->middleware('permission:leaves.edit');

    // Task Reports (Admin)
    Route::apiResource('task-reports', AdminTaskReportApiController::class)->middleware('permission:reports.read');

    // Holidays (Admin)
    Route::apiResource('holidays', HolidayApiController::class)->middleware('permission:settings.read');

    Route::group(['prefix' => 'payroll', 'middleware' => 'permission:payroll.read'], function () {
        Route::get('stats', [PayrollController::class, 'stats']);
        Route::get('employees', [PayrollController::class, 'getEmployees']);
        Route::get('/', [PayrollController::class, 'index']);
        Route::get('history', [PayrollController::class, 'history']);
        Route::get('working-days', [PayrollController::class, 'getWorkingDays']);
        Route::get('leaves', [PayrollController::class, 'getLeaves']);
        Route::get('draft/{employee_id}', [PayrollController::class, 'getDraft']);
        Route::get('employee-summary/{employee_id}', [PayrollController::class, 'employeeSalarySummary']);
        Route::get('{id}/download', [PayrollController::class, 'downloadPayslip']);
        Route::get('{id}', [PayrollController::class, 'show']);

        Route::post('calculate', [PayrollController::class, 'calculateMonthlySalary'])->middleware('permission:payroll.edit');
        Route::post('overtime', [PayrollController::class, 'calculateOvertime'])->middleware('permission:payroll.edit');
        Route::post('summary', [PayrollController::class, 'calculateTotals'])->middleware('permission:payroll.edit');
        Route::post('save-step', [PayrollController::class, 'saveStep'])->middleware('permission:payroll.edit');
        Route::post('submit', [PayrollController::class, 'submitPayroll'])->middleware('permission:payroll.edit');
        Route::post('generate', [PayrollController::class, 'generatePayroll'])->middleware('permission:payroll.edit');
        Route::post('convert-salary', [PayrollController::class, 'convertSalary'])->middleware('permission:payroll.edit');
        Route::post('{id}/send-payslip', [PayrollController::class, 'sendPayslip'])->middleware('permission:payroll.edit');
        Route::put('{id}', [PayrollController::class, 'update'])->middleware('permission:payroll.edit');
        Route::delete('{id}', [PayrollController::class, 'destroy'])->middleware('permission:payroll.edit');
    });

    // Reports
    Route::group(['prefix' => 'reports', 'middleware' => 'permission:reports.read'], function () {
        Route::get('attendance', [ReportApiController::class, 'attendanceReport']);
        Route::get('leaves', [ReportApiController::class, 'leaveReport']);
        Route::get('employees', [ReportApiController::class, 'employeeReport']);
        Route::get('employee-details', [ReportApiController::class, 'employeeDetails']);
        Route::get('employee-nearest-expiry', [ReportApiController::class, 'employeeNearestExpiry']);
        Route::get('employee-upcoming-renewals', [ReportApiController::class, 'employeeUpcomingRenewals']);
        Route::get('company-nearest-expiry', [ReportApiController::class, 'companyNearestExpiry']);
        Route::get('company-upcoming-renewals', [ReportApiController::class, 'companyUpcomingRenewals']);
        Route::get('pending-leaves', [ReportApiController::class, 'pendingLeavesReport']);
        Route::get('task-reports', [ReportApiController::class, 'taskReport']);
        Route::get('task-reports/export', [ReportApiController::class, 'taskReportExport']);
        Route::post('export', [ReportApiController::class, 'export'])->middleware('permission:reports.read');
    });

    // Offboarding Routes
    Route::group(['prefix' => 'offboarding'], function () {
        Route::get('/', [OffboardingApiController::class, 'index'])->middleware('permission:offboarding.read');
        Route::post('/initiate', [OffboardingApiController::class, 'initiate'])->middleware('permission:offboarding.edit');
        Route::post('/save-handover', [OffboardingApiController::class, 'saveHandover'])->middleware('permission:offboarding.edit');
        Route::get('/{id}/handover', [OffboardingApiController::class, 'getHandover'])->middleware('permission:offboarding.read');
        Route::post('/{id}/handover', [OffboardingApiController::class, 'saveHandover'])->middleware('permission:offboarding.edit');
        Route::post('/save-leave-verification', [OffboardingApiController::class, 'saveLeaveVerification'])->middleware('permission:offboarding.edit');
        Route::get('/{id}/leave-verification', [OffboardingApiController::class, 'getLeaveVerification'])->middleware('permission:offboarding.read');
        Route::post('/{id}/leave-verification', [OffboardingApiController::class, 'saveLeaveVerification'])->middleware('permission:offboarding.edit');
        Route::post('/save-access-removal', [OffboardingApiController::class, 'saveAccessRemoval'])->middleware('permission:offboarding.edit');
        Route::get('/{id}/access-removal', [OffboardingApiController::class, 'getAccessRemoval'])->middleware('permission:offboarding.read');
        Route::post('/{id}/access-removal', [OffboardingApiController::class, 'saveAccessRemoval'])->middleware('permission:offboarding.edit');
        Route::put('/update-initiate', [OffboardingApiController::class, 'initiate'])->middleware('permission:offboarding.edit');
        Route::get('/reporting-managers', [OffboardingApiController::class, 'reportingManagers'])->middleware('permission:offboarding.read');
        Route::get('/employees', [OffboardingApiController::class, 'getAllEmployees'])->middleware('permission:offboarding.read');
        Route::get('/stats', [OffboardingApiController::class, 'getStats'])->middleware('permission:offboarding.read');
        Route::get('/employees/salary-packages/{id}', [OffboardingApiController::class, 'getSalaryPackages'])->middleware('permission:offboarding.edit');
        Route::get('/{id}/visa-status', [OffboardingApiController::class, 'getVisaStatus'])->middleware('permission:offboarding.read');
        Route::post('/{id}/visa-status', [OffboardingApiController::class, 'updateVisaStatus'])->middleware('permission:offboarding.edit');
        Route::post('/{id}/visa-status/complete', [OffboardingApiController::class, 'completeVisaStatus'])->middleware('permission:offboarding.edit');
        Route::post('/{id}/checklists', [OffboardingApiController::class, 'updateChecklist'])->middleware('permission:offboarding.edit');
        Route::post('/{id}/assets', [OffboardingApiController::class, 'updateAssets'])->middleware('permission:offboarding.edit');
        Route::post('/{id}/interview', [OffboardingApiController::class, 'submitInterview'])->middleware('permission:offboarding.edit');
        Route::get('/{id}/settlement', [OffboardingApiController::class, 'getSettlement'])->middleware('permission:offboarding.read');
        Route::post('/{id}/settlement', [OffboardingApiController::class, 'updateSettlement'])->middleware('permission:offboarding.edit');
        Route::post('/save-settlement', [OffboardingApiController::class, 'updateSettlement'])->middleware('permission:offboarding.edit');
        Route::post('/{id}/letters', [OffboardingApiController::class, 'generateLetters'])->middleware('permission:offboarding.edit');
        Route::post('/{id}/letters/upload', [OffboardingApiController::class, 'uploadLetter'])->middleware('permission:offboarding.edit');
        Route::post('/{id}/letters/complete', [OffboardingApiController::class, 'updateLetters'])->middleware('permission:offboarding.edit');
        Route::post('/{id}/complete', [OffboardingApiController::class, 'completeOffboarding'])->middleware('permission:offboarding.edit');
        Route::get('/{id}/progress', [OffboardingApiController::class, 'getProgress'])->middleware('permission:offboarding.read');
        Route::get('/{id}', [OffboardingApiController::class, 'show'])->middleware('permission:offboarding.read');
        Route::delete('/{id}', [OffboardingApiController::class, 'destroy'])->middleware('permission:offboarding.delete');
    });

    //Checklists
    Route::prefix('checklists')->group(function () {
        Route::get('/{id}', [OffboardingChecklistApiController::class, 'index']);
        Route::post('/{id}', [OffboardingChecklistApiController::class, 'store']);
        Route::put('/item/{id}', [OffboardingChecklistApiController::class, 'update']);
        Route::patch('/item/{id}/status', [OffboardingChecklistApiController::class, 'updateStatus']);
        Route::delete('/item/{id}', [OffboardingChecklistApiController::class, 'destroy']);
    });

    Route::prefix('checklist-categories')->group(function () {
        Route::get('/', [OffboardingChecklistCategoryController::class, 'index']);
        Route::post('/', [OffboardingChecklistCategoryController::class, 'store']);
        Route::get('/{id}', [OffboardingChecklistCategoryController::class, 'show']);
        Route::put('/{id}', [OffboardingChecklistCategoryController::class, 'update']);
        Route::delete('/{id}', [OffboardingChecklistCategoryController::class, 'destroy']);
    });

    // Asset Management
    Route::group(['prefix' => 'assets'], function () {
        Route::apiResource('types', AssetTypeApiController::class);

        Route::get('/', [AssetApiController::class, 'index']);
        Route::post('/', [AssetApiController::class, 'store']);
        Route::get('/{id}', [AssetApiController::class, 'show']);
        Route::put('/{id}', [AssetApiController::class, 'update']);
        Route::delete('/{id}', [AssetApiController::class, 'destroy']);

        Route::post('/{id}/assign', [AssetApiController::class, 'assign']);
        Route::post('/{id}/revoke', [AssetApiController::class, 'revoke']);
    });

    // ── Meeting Management ────────────────────────────────────────────────
    Route::get('meetings/form-options', [MeetingApiController::class, 'formOptions'])->middleware('permission:crm.read');
    Route::get('meetings/participants/search', [MeetingApiController::class, 'searchParticipants'])->middleware('permission:crm.read');
    Route::patch('meetings/{meeting}/status', [MeetingApiController::class, 'updateStatus'])->middleware('permission:crm.edit');
    Route::post('meetings/{meeting}/status', [MeetingApiController::class, 'updateStatus'])->middleware('permission:crm.edit');
    Route::get('meetings', [MeetingApiController::class, 'index'])->middleware('permission:crm.read');
    Route::post('meetings', [MeetingApiController::class, 'store'])->middleware('permission:crm.edit');
    Route::get('meetings/{meeting}', [MeetingApiController::class, 'show'])->middleware('permission:crm.read');
    Route::put('meetings/{meeting}', [MeetingApiController::class, 'update'])->middleware('permission:crm.edit');
    Route::patch('meetings/{meeting}', [MeetingApiController::class, 'update'])->middleware('permission:crm.edit');
    Route::delete('meetings/{meeting}', [MeetingApiController::class, 'destroy'])->middleware('permission:crm.delete');


    // CRM Leads Management
    Route::group(['prefix' => 'crm'], function () {
        // CRM Dashboard
        Route::get('dashboard', [CrmDashboardApiController::class, 'index'])->middleware('permission:crm.read');

        Route::get('leads/form-options', [LeadApiController::class, 'formOptions'])->middleware('permission:crm.read');
        Route::get('leads/stats', [LeadApiController::class, 'stats'])->middleware('permission:crm.read');
        Route::post('leads/{lead}/convert', [LeadApiController::class, 'convert'])->middleware('permission:crm.edit');
        Route::post('leads/{lead}/update-status', [LeadApiController::class, 'updateStatus'])->middleware('permission:crm.edit');

        // Export Leads (Excel, CSV, PDF)
        Route::get('leads/export', [LeadApiController::class, 'export'])->middleware('permission:crm.read');
        Route::get('leads/export/excel', [LeadApiController::class, 'exportExcel'])->middleware('permission:crm.read');
        Route::get('leads/export/pdf', [LeadApiController::class, 'exportPdf'])->middleware('permission:crm.read');

        // Lead Resource Routes
        Route::get('leads', [LeadApiController::class, 'index'])->middleware('permission:crm.read');
        Route::post('leads', [LeadApiController::class, 'store'])->middleware('permission:crm.edit');
        Route::get('leads/{lead}', [LeadApiController::class, 'show'])->middleware('permission:crm.read');
        Route::put('leads/{lead}', [LeadApiController::class, 'update'])->middleware('permission:crm.edit');
        Route::delete('leads/{lead}', [LeadApiController::class, 'destroy'])->middleware('permission:crm.delete');

        // Lead Follow-ups
        Route::get('follow-ups/pending', [LeadFollowUpApiController::class, 'pending'])->middleware('permission:crm.read');
        Route::get('leads/{lead}/follow-ups', [LeadFollowUpApiController::class, 'index'])->middleware('permission:crm.read');
        Route::post('leads/{lead}/follow-ups', [LeadFollowUpApiController::class, 'store'])->middleware('permission:crm.edit');
        Route::put('leads/follow-ups/{followUp}', [LeadFollowUpApiController::class, 'update'])->middleware('permission:crm.edit');
        Route::delete('leads/follow-ups/{followUp}', [LeadFollowUpApiController::class, 'destroy'])->middleware('permission:crm.delete');

        // ── Lead Settings (Statuses / Sources / Priorities / Qualification Rules) ─
        Route::get('lead-settings', [LeadSettingsApiController::class, 'index'])->middleware('permission:crm.read');
        Route::post('lead-settings/seed-defaults', [LeadSettingsApiController::class, 'seedDefaults'])->middleware('permission:crm.edit');

        // Lead Statuses
        Route::get('lead-settings/statuses', [LeadSettingsApiController::class, 'indexStatuses'])->middleware('permission:crm.read');
        Route::post('lead-settings/statuses', [LeadSettingsApiController::class, 'storeStatus'])->middleware('permission:crm.edit');
        Route::get('lead-settings/statuses/{id}', [LeadSettingsApiController::class, 'showStatus'])->middleware('permission:crm.read');
        Route::put('lead-settings/statuses/{id}', [LeadSettingsApiController::class, 'updateStatus'])->middleware('permission:crm.edit');
        Route::delete('lead-settings/statuses/{id}', [LeadSettingsApiController::class, 'destroyStatus'])->middleware('permission:crm.delete');

        // Lead Sources
        Route::get('lead-settings/sources', [LeadSettingsApiController::class, 'indexSources'])->middleware('permission:crm.read');
        Route::post('lead-settings/sources', [LeadSettingsApiController::class, 'storeSource'])->middleware('permission:crm.edit');
        Route::get('lead-settings/sources/{id}', [LeadSettingsApiController::class, 'showSource'])->middleware('permission:crm.read');
        Route::put('lead-settings/sources/{id}', [LeadSettingsApiController::class, 'updateSource'])->middleware('permission:crm.edit');
        Route::delete('lead-settings/sources/{id}', [LeadSettingsApiController::class, 'destroySource'])->middleware('permission:crm.delete');

        // Lead Priorities
        Route::get('lead-settings/priorities', [LeadSettingsApiController::class, 'indexPriorities'])->middleware('permission:crm.read');
        Route::post('lead-settings/priorities', [LeadSettingsApiController::class, 'storePriority'])->middleware('permission:crm.edit');
        Route::get('lead-settings/priorities/{id}', [LeadSettingsApiController::class, 'showPriority'])->middleware('permission:crm.read');
        Route::put('lead-settings/priorities/{id}', [LeadSettingsApiController::class, 'updatePriority'])->middleware('permission:crm.edit');
        Route::delete('lead-settings/priorities/{id}', [LeadSettingsApiController::class, 'destroyPriority'])->middleware('permission:crm.delete');

        // Lead Qualification Rules
        Route::get('lead-settings/qualification-rules', [LeadSettingsApiController::class, 'indexQualificationRules'])->middleware('permission:crm.read');
        Route::post('lead-settings/qualification-rules', [LeadSettingsApiController::class, 'storeQualificationRule'])->middleware('permission:crm.edit');
        Route::get('lead-settings/qualification-rules/{id}', [LeadSettingsApiController::class, 'showQualificationRule'])->middleware('permission:crm.read');
        Route::put('lead-settings/qualification-rules/{id}', [LeadSettingsApiController::class, 'updateQualificationRule'])->middleware('permission:crm.edit');
        Route::patch('lead-settings/qualification-rules/{id}/toggle', [LeadSettingsApiController::class, 'toggleQualificationRule'])->middleware('permission:crm.edit');
        Route::delete('lead-settings/qualification-rules/{id}', [LeadSettingsApiController::class, 'destroyQualificationRule'])->middleware('permission:crm.delete');

        // ── Customer Management ──────────────────────────────────────────────
        Route::get('customers/form-options', [CustomerApiController::class, 'formOptions'])->middleware('permission:crm.read');
        Route::get('customers/stats', [CustomerApiController::class, 'stats'])->middleware('permission:crm.read');
        Route::post('customers/{customer}/update-status', [CustomerApiController::class, 'updateStatus'])->middleware('permission:crm.edit');

        // Export Customers (Excel, CSV, PDF)
        Route::get('customers/export', [CustomerApiController::class, 'export'])->middleware('permission:crm.read');
        Route::get('customers/export/excel', [CustomerApiController::class, 'exportExcel'])->middleware('permission:crm.read');
        Route::get('customers/export/pdf', [CustomerApiController::class, 'exportPdf'])->middleware('permission:crm.read');

        // Customer Resource Routes
        Route::get('customers', [CustomerApiController::class, 'index'])->middleware('permission:crm.read');
        Route::post('customers', [CustomerApiController::class, 'store'])->middleware('permission:crm.edit');
        Route::get('customers/{customer}', [CustomerApiController::class, 'show'])->middleware('permission:crm.read');
        Route::put('customers/{customer}', [CustomerApiController::class, 'update'])->middleware('permission:crm.edit');
        Route::delete('customers/{customer}', [CustomerApiController::class, 'destroy'])->middleware('permission:crm.delete');

        // ── Customer Settings (Categories / Industries / Statuses / Types) ────
        Route::get('customer-settings', [CustomerSettingsApiController::class, 'index'])->middleware('permission:crm.read');
        Route::post('customer-settings/seed-defaults', [CustomerSettingsApiController::class, 'seedDefaults'])->middleware('permission:crm.edit');

        // Customer Categories
        Route::get('customer-settings/categories', [CustomerSettingsApiController::class, 'indexCategories'])->middleware('permission:crm.read');
        Route::post('customer-settings/categories', [CustomerSettingsApiController::class, 'storeCategory'])->middleware('permission:crm.edit');
        Route::get('customer-settings/categories/{id}', [CustomerSettingsApiController::class, 'showCategory'])->middleware('permission:crm.read');
        Route::put('customer-settings/categories/{id}', [CustomerSettingsApiController::class, 'updateCategory'])->middleware('permission:crm.edit');
        Route::delete('customer-settings/categories/{id}', [CustomerSettingsApiController::class, 'destroyCategory'])->middleware('permission:crm.delete');

        // Customer Industries
        Route::get('customer-settings/industries', [CustomerSettingsApiController::class, 'indexIndustries'])->middleware('permission:crm.read');
        Route::post('customer-settings/industries', [CustomerSettingsApiController::class, 'storeIndustry'])->middleware('permission:crm.edit');
        Route::get('customer-settings/industries/{id}', [CustomerSettingsApiController::class, 'showIndustry'])->middleware('permission:crm.read');
        Route::put('customer-settings/industries/{id}', [CustomerSettingsApiController::class, 'updateIndustry'])->middleware('permission:crm.edit');
        Route::delete('customer-settings/industries/{id}', [CustomerSettingsApiController::class, 'destroyIndustry'])->middleware('permission:crm.delete');

        // Customer Statuses
        Route::get('customer-settings/statuses', [CustomerSettingsApiController::class, 'indexStatuses'])->middleware('permission:crm.read');
        Route::post('customer-settings/statuses', [CustomerSettingsApiController::class, 'storeStatus'])->middleware('permission:crm.edit');
        Route::get('customer-settings/statuses/{id}', [CustomerSettingsApiController::class, 'showStatus'])->middleware('permission:crm.read');
        Route::put('customer-settings/statuses/{id}', [CustomerSettingsApiController::class, 'updateStatus'])->middleware('permission:crm.edit');
        Route::delete('customer-settings/statuses/{id}', [CustomerSettingsApiController::class, 'destroyStatus'])->middleware('permission:crm.delete');

        // Customer Types
        Route::get('customer-settings/types', [CustomerSettingsApiController::class, 'indexTypes'])->middleware('permission:crm.read');
        Route::post('customer-settings/types', [CustomerSettingsApiController::class, 'storeType'])->middleware('permission:crm.edit');
        Route::get('customer-settings/types/{id}', [CustomerSettingsApiController::class, 'showType'])->middleware('permission:crm.read');
        Route::put('customer-settings/types/{id}', [CustomerSettingsApiController::class, 'updateType'])->middleware('permission:crm.edit');
        Route::delete('customer-settings/types/{id}', [CustomerSettingsApiController::class, 'destroyType'])->middleware('permission:crm.delete');

        // Activities
        Route::get('activities/form-options', [ActivityController::class, 'formOptions'])->middleware('permission:crm.read');
        Route::get('activities/employees', [ActivityController::class, 'getEmployees'])->middleware('permission:crm.read');
        Route::get('activities/export', [ActivityController::class, 'export'])->middleware('permission:crm.read');
        Route::apiResource('activities', ActivityController::class)->except(['create', 'edit']);

        // ── Activity Settings (Types / Reminders / Priorities / Duration) ─────
        Route::get('activity-settings', [ActivitySettingsApiController::class, 'index'])->middleware('permission:crm.read');
        Route::post('activity-settings/seed-defaults', [ActivitySettingsApiController::class, 'seedDefaults'])->middleware('permission:crm.edit');

        // Activity Types
        Route::get('activity-settings/types', [ActivitySettingsApiController::class, 'indexTypes'])->middleware('permission:crm.read');
        Route::post('activity-settings/types', [ActivitySettingsApiController::class, 'storeType'])->middleware('permission:crm.edit');
        Route::get('activity-settings/types/{id}', [ActivitySettingsApiController::class, 'showType'])->middleware('permission:crm.read');
        Route::put('activity-settings/types/{id}', [ActivitySettingsApiController::class, 'updateType'])->middleware('permission:crm.edit');
        Route::delete('activity-settings/types/{id}', [ActivitySettingsApiController::class, 'destroyType'])->middleware('permission:crm.delete');

        // Activity Reminder Options
        Route::get('activity-settings/reminders', [ActivitySettingsApiController::class, 'indexReminders'])->middleware('permission:crm.read');
        Route::post('activity-settings/reminders', [ActivitySettingsApiController::class, 'storeReminder'])->middleware('permission:crm.edit');
        Route::get('activity-settings/reminders/{id}', [ActivitySettingsApiController::class, 'showReminder'])->middleware('permission:crm.read');
        Route::put('activity-settings/reminders/{id}', [ActivitySettingsApiController::class, 'updateReminder'])->middleware('permission:crm.edit');
        Route::delete('activity-settings/reminders/{id}', [ActivitySettingsApiController::class, 'destroyReminder'])->middleware('permission:crm.delete');

        // Activity Priorities
        Route::get('activity-settings/priorities', [ActivitySettingsApiController::class, 'indexPriorities'])->middleware('permission:crm.read');
        Route::post('activity-settings/priorities', [ActivitySettingsApiController::class, 'storePriority'])->middleware('permission:crm.edit');
        Route::get('activity-settings/priorities/{id}', [ActivitySettingsApiController::class, 'showPriority'])->middleware('permission:crm.read');
        Route::put('activity-settings/priorities/{id}', [ActivitySettingsApiController::class, 'updatePriority'])->middleware('permission:crm.edit');
        Route::delete('activity-settings/priorities/{id}', [ActivitySettingsApiController::class, 'destroyPriority'])->middleware('permission:crm.delete');

        // Default Activity Duration
        Route::get('activity-settings/duration', [ActivitySettingsApiController::class, 'getDuration'])->middleware('permission:crm.read');
        Route::put('activity-settings/duration', [ActivitySettingsApiController::class, 'updateDuration'])->middleware('permission:crm.edit');

        // Quotations
        Route::get('quotations/form-options', [QuotationController::class, 'formOptions'])->middleware('permission:crm.read');
        Route::get('quotations/export', [QuotationController::class, 'export'])->middleware('permission:crm.read');
        Route::get('quotations/{quotation}/email-preview', [QuotationController::class, 'emailPreview'])->middleware('permission:crm.read');
        Route::get('quotations/{quotation}/pdf', [QuotationController::class, 'downloadPdf'])->middleware('permission:crm.read');
        Route::get('quotations/{quotation}/download-pdf', [QuotationController::class, 'downloadPdf'])->middleware('permission:crm.read');
        Route::post('quotations/{quotation}/send-email', [QuotationController::class, 'sendEmail'])->middleware('permission:crm.edit');
        Route::post('quotations/{quotation}/send', [QuotationController::class, 'sendEmail'])->middleware('permission:crm.edit');
        Route::post('quotations/{quotation}/update-status', [QuotationController::class, 'updateStatus'])->middleware('permission:crm.edit');
        Route::apiResource('quotations', QuotationController::class)->except(['create', 'edit']);

        // ── Opportunity Management ───────────────────────────────────────────
        Route::get('opportunities/form-options', [OpportunityApiController::class, 'formOptions'])->middleware('permission:crm.read');
        Route::get('opportunities/stats', [OpportunityApiController::class, 'stats'])->middleware('permission:crm.read');
        Route::get('opportunities/pipeline', [OpportunityApiController::class, 'pipeline'])->middleware('permission:crm.read');
        Route::get('opportunities/kanban', [OpportunityApiController::class, 'pipeline'])->middleware('permission:crm.read');

        // Export Opportunities (Excel, CSV, PDF)
        Route::get('opportunities/export', [OpportunityApiController::class, 'export'])->middleware('permission:crm.read');
        Route::get('opportunities/export/excel', [OpportunityApiController::class, 'exportExcel'])->middleware('permission:crm.read');
        Route::get('opportunities/export/csv', [OpportunityApiController::class, 'exportCsv'])->middleware('permission:crm.read');
        Route::get('opportunities/export/pdf', [OpportunityApiController::class, 'exportPdf'])->middleware('permission:crm.read');

        // Stage & Quick Actions
        Route::patch('opportunities/{opportunity}/stage', [OpportunityApiController::class, 'updateStage'])->middleware('permission:crm.edit');
        Route::post('opportunities/{opportunity}/update-stage', [OpportunityApiController::class, 'updateStage'])->middleware('permission:crm.edit');
        Route::post('opportunities/{opportunity}/create-quotation', [OpportunityApiController::class, 'createQuotation'])->middleware('permission:crm.edit');
        Route::post('opportunities/{opportunity}/schedule-activity', [OpportunityApiController::class, 'scheduleActivity'])->middleware('permission:crm.edit');

        // Attachments
        Route::post('opportunities/{opportunity}/attachments', [OpportunityApiController::class, 'uploadAttachments'])->middleware('permission:crm.edit');
        Route::delete('opportunities/{opportunity}/attachments/{attachment}', [OpportunityApiController::class, 'deleteAttachment'])->middleware('permission:crm.delete');
        Route::get('opportunities/{opportunity}/attachments/{attachment}/download', [OpportunityApiController::class, 'downloadAttachment'])->middleware('permission:crm.read');

        // Opportunity Resource Routes
        Route::get('opportunities', [OpportunityApiController::class, 'index'])->middleware('permission:crm.read');
        Route::post('opportunities', [OpportunityApiController::class, 'store'])->middleware('permission:crm.edit');
        Route::get('opportunities/{opportunity}', [OpportunityApiController::class, 'show'])->middleware('permission:crm.read');
        Route::put('opportunities/{opportunity}', [OpportunityApiController::class, 'update'])->middleware('permission:crm.edit');
        Route::delete('opportunities/{opportunity}', [OpportunityApiController::class, 'destroy'])->middleware('permission:crm.delete');

        // ── Opportunity Settings (Stages / Lost Reasons / Win Reasons / Types) ─
        Route::get('opportunity-settings', [OpportunitySettingsApiController::class, 'index'])->middleware('permission:crm.read');
        Route::post('opportunity-settings/seed-defaults', [OpportunitySettingsApiController::class, 'seedDefaults'])->middleware('permission:crm.edit');

        // Opportunity Stages
        Route::get('opportunity-settings/stages', [OpportunitySettingsApiController::class, 'indexStages'])->middleware('permission:crm.read');
        Route::post('opportunity-settings/stages', [OpportunitySettingsApiController::class, 'storeStage'])->middleware('permission:crm.edit');
        Route::get('opportunity-settings/stages/{id}', [OpportunitySettingsApiController::class, 'showStage'])->middleware('permission:crm.read');
        Route::put('opportunity-settings/stages/{id}', [OpportunitySettingsApiController::class, 'updateStage'])->middleware('permission:crm.edit');
        Route::delete('opportunity-settings/stages/{id}', [OpportunitySettingsApiController::class, 'destroyStage'])->middleware('permission:crm.delete');

        // Lost Reasons
        Route::get('opportunity-settings/lost-reasons', [OpportunitySettingsApiController::class, 'indexLostReasons'])->middleware('permission:crm.read');
        Route::post('opportunity-settings/lost-reasons', [OpportunitySettingsApiController::class, 'storeLostReason'])->middleware('permission:crm.edit');
        Route::get('opportunity-settings/lost-reasons/{id}', [OpportunitySettingsApiController::class, 'showLostReason'])->middleware('permission:crm.read');
        Route::put('opportunity-settings/lost-reasons/{id}', [OpportunitySettingsApiController::class, 'updateLostReason'])->middleware('permission:crm.edit');
        Route::delete('opportunity-settings/lost-reasons/{id}', [OpportunitySettingsApiController::class, 'destroyLostReason'])->middleware('permission:crm.delete');

        // Win Reasons
        Route::get('opportunity-settings/win-reasons', [OpportunitySettingsApiController::class, 'indexWinReasons'])->middleware('permission:crm.read');
        Route::post('opportunity-settings/win-reasons', [OpportunitySettingsApiController::class, 'storeWinReason'])->middleware('permission:crm.edit');
        Route::get('opportunity-settings/win-reasons/{id}', [OpportunitySettingsApiController::class, 'showWinReason'])->middleware('permission:crm.read');
        Route::put('opportunity-settings/win-reasons/{id}', [OpportunitySettingsApiController::class, 'updateWinReason'])->middleware('permission:crm.edit');
        Route::delete('opportunity-settings/win-reasons/{id}', [OpportunitySettingsApiController::class, 'destroyWinReason'])->middleware('permission:crm.delete');

        // Opportunity Types
        Route::get('opportunity-settings/types', [OpportunitySettingsApiController::class, 'indexTypes'])->middleware('permission:crm.read');
        Route::post('opportunity-settings/types', [OpportunitySettingsApiController::class, 'storeType'])->middleware('permission:crm.edit');
        Route::get('opportunity-settings/types/{id}', [OpportunitySettingsApiController::class, 'showType'])->middleware('permission:crm.read');
        Route::put('opportunity-settings/types/{id}', [OpportunitySettingsApiController::class, 'updateType'])->middleware('permission:crm.edit');
        Route::delete('opportunity-settings/types/{id}', [OpportunitySettingsApiController::class, 'destroyType'])->middleware('permission:crm.delete');

        // ── Proposal Management ──────────────────────────────────────────────
        Route::get('proposals/form-options', [ProposalApiController::class, 'formOptions'])->middleware('permission:crm.read');
        Route::post('proposals/{proposal}/update-status', [ProposalApiController::class, 'updateStatus'])->middleware('permission:crm.edit');

        // Export Proposals (Excel, CSV, PDF)
        Route::get('proposals/export', [ProposalApiController::class, 'export'])->middleware('permission:crm.read');
        Route::get('proposals/export/excel', [ProposalApiController::class, 'exportExcel'])->middleware('permission:crm.read');
        Route::get('proposals/export/csv', [ProposalApiController::class, 'exportCsv'])->middleware('permission:crm.read');
        Route::get('proposals/export/pdf', [ProposalApiController::class, 'exportPdf'])->middleware('permission:crm.read');

        Route::get('proposals', [ProposalApiController::class, 'index'])->middleware('permission:crm.read');
        Route::post('proposals', [ProposalApiController::class, 'store'])->middleware('permission:crm.edit');
        Route::get('proposals/{proposal}', [ProposalApiController::class, 'show'])->middleware('permission:crm.read');
        Route::put('proposals/{proposal}', [ProposalApiController::class, 'update'])->middleware('permission:crm.edit');
        Route::delete('proposals/{proposal}', [ProposalApiController::class, 'destroy'])->middleware('permission:crm.delete');

        // ── Products & Services Catalog ──────────────────────────────────────
        Route::get('products/form-options', [ProductApiController::class, 'formOptions'])->middleware('permission:crm.read');
        Route::get('products/export', [ProductApiController::class, 'export'])->middleware('permission:crm.read');
        Route::get('products/export/excel', [ProductApiController::class, 'exportExcel'])->middleware('permission:crm.read');
        Route::get('products/export/csv', [ProductApiController::class, 'exportCsv'])->middleware('permission:crm.read');
        Route::get('products/export/pdf', [ProductApiController::class, 'exportPdf'])->middleware('permission:crm.read');

        // Categories management inside products (for "+" button in UI modal & list)
        Route::get('products/categories', [ProductApiController::class, 'listCategories'])->middleware('permission:crm.read');
        Route::post('products/categories', [ProductApiController::class, 'storeCategory'])->middleware('permission:crm.edit');
        Route::put('products/categories/{id}', [ProductApiController::class, 'updateCategory'])->middleware('permission:crm.edit');
        Route::delete('products/categories/{id}', [ProductApiController::class, 'destroyCategory'])->middleware('permission:crm.delete');

        Route::post('products/{product}/update-status', [ProductApiController::class, 'updateStatus'])->middleware('permission:crm.edit');
        Route::patch('products/{product}/status', [ProductApiController::class, 'updateStatus'])->middleware('permission:crm.edit');
        Route::get('products', [ProductApiController::class, 'index'])->middleware('permission:crm.read');
        Route::post('products', [ProductApiController::class, 'store'])->middleware('permission:crm.edit');
        Route::get('products/{product}', [ProductApiController::class, 'show'])->middleware('permission:crm.read');
        Route::put('products/{product}', [ProductApiController::class, 'update'])->middleware('permission:crm.edit');
        Route::patch('products/{product}', [ProductApiController::class, 'update'])->middleware('permission:crm.edit');
        Route::delete('products/{product}', [ProductApiController::class, 'destroy'])->middleware('permission:crm.delete');

        // ── Product Settings (Categories / Units / Currencies / Taxes) ─────────
        Route::get('product-settings', [ProductSettingsApiController::class, 'index'])->middleware('permission:crm.read');
        Route::post('product-settings/seed-defaults', [ProductSettingsApiController::class, 'seedDefaults'])->middleware('permission:crm.edit');

        // Product Categories
        Route::get('product-settings/categories', [ProductSettingsApiController::class, 'indexCategories'])->middleware('permission:crm.read');
        Route::post('product-settings/categories', [ProductSettingsApiController::class, 'storeCategory'])->middleware('permission:crm.edit');
        Route::get('product-settings/categories/{id}', [ProductSettingsApiController::class, 'showCategory'])->middleware('permission:crm.read');
        Route::put('product-settings/categories/{id}', [ProductSettingsApiController::class, 'updateCategory'])->middleware('permission:crm.edit');
        Route::delete('product-settings/categories/{id}', [ProductSettingsApiController::class, 'destroyCategory'])->middleware('permission:crm.delete');

        // Units
        Route::get('product-settings/units', [ProductSettingsApiController::class, 'indexUnits'])->middleware('permission:crm.read');
        Route::post('product-settings/units', [ProductSettingsApiController::class, 'storeUnit'])->middleware('permission:crm.edit');
        Route::get('product-settings/units/{id}', [ProductSettingsApiController::class, 'showUnit'])->middleware('permission:crm.read');
        Route::put('product-settings/units/{id}', [ProductSettingsApiController::class, 'updateUnit'])->middleware('permission:crm.edit');
        Route::delete('product-settings/units/{id}', [ProductSettingsApiController::class, 'destroyUnit'])->middleware('permission:crm.delete');

        // Currencies
        Route::get('product-settings/currencies', [ProductSettingsApiController::class, 'indexCurrencies'])->middleware('permission:crm.read');
        Route::post('product-settings/currencies', [ProductSettingsApiController::class, 'storeCurrency'])->middleware('permission:crm.edit');
        Route::get('product-settings/currencies/{id}', [ProductSettingsApiController::class, 'showCurrency'])->middleware('permission:crm.read');
        Route::put('product-settings/currencies/{id}', [ProductSettingsApiController::class, 'updateCurrency'])->middleware('permission:crm.edit');
        Route::patch('product-settings/currencies/{id}/set-default', [ProductSettingsApiController::class, 'setDefaultCurrency'])->middleware('permission:crm.edit');
        Route::delete('product-settings/currencies/{id}', [ProductSettingsApiController::class, 'destroyCurrency'])->middleware('permission:crm.delete');

        // Taxes
        Route::get('product-settings/taxes', [ProductSettingsApiController::class, 'indexTaxes'])->middleware('permission:crm.read');
        Route::post('product-settings/taxes', [ProductSettingsApiController::class, 'storeTax'])->middleware('permission:crm.edit');
        Route::get('product-settings/taxes/{id}', [ProductSettingsApiController::class, 'showTax'])->middleware('permission:crm.read');
        Route::put('product-settings/taxes/{id}', [ProductSettingsApiController::class, 'updateTax'])->middleware('permission:crm.edit');
        Route::patch('product-settings/taxes/{id}/set-default', [ProductSettingsApiController::class, 'setDefaultTax'])->middleware('permission:crm.edit');
        Route::delete('product-settings/taxes/{id}', [ProductSettingsApiController::class, 'destroyTax'])->middleware('permission:crm.delete');

        // ── CRM Reports & Analytics Management ────────────────────────────────
        Route::get('reports/filter-options', [CrmReportApiController::class, 'filterOptions'])->middleware('permission:crm.read');

        // 1. Sales Report
        Route::get('reports/sales', [CrmReportApiController::class, 'salesReport'])->middleware('permission:crm.read');
        Route::get('reports/sales/export', [CrmReportApiController::class, 'exportSalesReport'])->middleware('permission:crm.read');

        // 2. Opportunity Report
        Route::get('reports/opportunity', [CrmReportApiController::class, 'opportunityReport'])->middleware('permission:crm.read');
        Route::get('reports/opportunity/export', [CrmReportApiController::class, 'exportOpportunityReport'])->middleware('permission:crm.read');

        // 3. Sales Performance Report
        Route::get('reports/sales-performance', [CrmReportApiController::class, 'salesPerformanceReport'])->middleware('permission:crm.read');
        Route::get('reports/sales-performance/export', [CrmReportApiController::class, 'exportSalesPerformanceReport'])->middleware('permission:crm.read');

        // 4. Activity Report
        Route::get('reports/activity', [CrmReportApiController::class, 'activityReport'])->middleware('permission:crm.read');
        Route::get('reports/activity/export', [CrmReportApiController::class, 'exportActivityReport'])->middleware('permission:crm.read');

        // 5. Quotation Report
        Route::get('reports/quotation', [CrmReportApiController::class, 'quotationReport'])->middleware('permission:crm.read');
        Route::get('reports/quotation/export', [CrmReportApiController::class, 'exportQuotationReport'])->middleware('permission:crm.read');

        // 6. Customer Report
        Route::get('reports/customer', [CrmReportApiController::class, 'customerReport'])->middleware('permission:crm.read');
        Route::get('reports/customer/export', [CrmReportApiController::class, 'exportCustomerReport'])->middleware('permission:crm.read');

        // 7. Lead Report
        Route::get('reports/lead', [CrmReportApiController::class, 'leadReport'])->middleware('permission:crm.read');
        Route::get('reports/lead/export', [CrmReportApiController::class, 'exportLeadReport'])->middleware('permission:crm.read');

        // ── CRM Permissions Settings ─────────────────────────────────────────
        Route::get('crm-permissions', [CrmPermissionSettingsApiController::class, 'index'])->middleware('permission:crm.read');
        Route::put('crm-permissions', [CrmPermissionSettingsApiController::class, 'updateBulk'])->middleware('permission:crm.edit');
        Route::post('crm-permissions/seed-defaults', [CrmPermissionSettingsApiController::class, 'seedDefaults'])->middleware('permission:crm.edit');
        Route::get('crm-permissions/roles/{roleId}', [CrmPermissionSettingsApiController::class, 'showByRole'])->middleware('permission:crm.read');
        Route::put('crm-permissions/roles/{roleId}', [CrmPermissionSettingsApiController::class, 'updateByRole'])->middleware('permission:crm.edit');

        // ── Quotation Settings (Currencies / Payment Terms / Taxes) ───────────
        Route::get('quotation-settings', [QuotationSettingsApiController::class, 'index'])->middleware('permission:crm.read');
        Route::post('quotation-settings/seed-defaults', [QuotationSettingsApiController::class, 'seedDefaults'])->middleware('permission:crm.edit');

        // Currencies
        Route::get('quotation-settings/currencies', [QuotationSettingsApiController::class, 'indexCurrencies'])->middleware('permission:crm.read');
        Route::post('quotation-settings/currencies', [QuotationSettingsApiController::class, 'storeCurrency'])->middleware('permission:crm.edit');
        Route::get('quotation-settings/currencies/{id}', [QuotationSettingsApiController::class, 'showCurrency'])->middleware('permission:crm.read');
        Route::put('quotation-settings/currencies/{id}', [QuotationSettingsApiController::class, 'updateCurrency'])->middleware('permission:crm.edit');
        Route::delete('quotation-settings/currencies/{id}', [QuotationSettingsApiController::class, 'destroyCurrency'])->middleware('permission:crm.delete');

        // Payment Terms
        Route::get('quotation-settings/payment-terms', [QuotationSettingsApiController::class, 'indexPaymentTerms'])->middleware('permission:crm.read');
        Route::post('quotation-settings/payment-terms', [QuotationSettingsApiController::class, 'storePaymentTerm'])->middleware('permission:crm.edit');
        Route::get('quotation-settings/payment-terms/{id}', [QuotationSettingsApiController::class, 'showPaymentTerm'])->middleware('permission:crm.read');
        Route::put('quotation-settings/payment-terms/{id}', [QuotationSettingsApiController::class, 'updatePaymentTerm'])->middleware('permission:crm.edit');
        Route::delete('quotation-settings/payment-terms/{id}', [QuotationSettingsApiController::class, 'destroyPaymentTerm'])->middleware('permission:crm.delete');

        // Taxes
        Route::get('quotation-settings/taxes', [QuotationSettingsApiController::class, 'indexTaxes'])->middleware('permission:crm.read');
        Route::post('quotation-settings/taxes', [QuotationSettingsApiController::class, 'storeTax'])->middleware('permission:crm.edit');
        Route::get('quotation-settings/taxes/{id}', [QuotationSettingsApiController::class, 'showTax'])->middleware('permission:crm.read');
        Route::put('quotation-settings/taxes/{id}', [QuotationSettingsApiController::class, 'updateTax'])->middleware('permission:crm.edit');
        Route::patch('quotation-settings/taxes/{id}/set-default', [QuotationSettingsApiController::class, 'setDefaultTax'])->middleware('permission:crm.edit');
        Route::delete('quotation-settings/taxes/{id}', [QuotationSettingsApiController::class, 'destroyTax'])->middleware('permission:crm.delete');
    });

    // =========================================================================
    // ── Accounts Module (Separate Module: Revenue -> Customers) ───────────────
    // =========================================================================
    Route::prefix('accounts')->group(function () use ($registerAccountsReportsHubRoutes) {
        // Revenue -> Customers (Primary endpoint requested: /api/admin/accounts/revenue/customers)
        Route::get('revenue/customers/form-options', [AccountsCustomerApiController::class, 'formOptions']);
        Route::apiResource('revenue/customers', AccountsCustomerApiController::class);
        Route::apiResource('revenue/customers.contact-persons', ContactPersonApiController::class);

        // Sales alias for frontend compatibility (/api/admin/accounts/sales/customers)
        Route::get('sales/customers/form-options', [AccountsCustomerApiController::class, 'formOptions']);
        Route::apiResource('sales/customers', AccountsCustomerApiController::class);
        Route::apiResource('sales/customers.contact-persons', ContactPersonApiController::class);

        // Root alias (/api/admin/accounts/customers)
        Route::get('customers/export', [AccountsCustomerApiController::class, 'export']);
        Route::get('customers/export/excel', [AccountsCustomerApiController::class, 'exportExcel']);
        Route::get('customers/export/pdf', [AccountsCustomerApiController::class, 'exportPdf']);
        Route::post('customers/import', [AccountsCustomerApiController::class, 'import']);
        Route::get('customers/form-options', [AccountsCustomerApiController::class, 'formOptions']);
        Route::apiResource('customers', AccountsCustomerApiController::class);
        Route::apiResource('customers.contact-persons', ContactPersonApiController::class);

        // Vendors (/api/admin/accounts/vendors & /api/admin/accounts/purchases/vendors)
        foreach (['vendors', 'purchases/vendors'] as $vendorPrefix) {
            Route::get("{$vendorPrefix}/export", [VendorApiController::class, 'export']);
            Route::get("{$vendorPrefix}/export/excel", [VendorApiController::class, 'exportExcel']);
            Route::get("{$vendorPrefix}/export/pdf", [VendorApiController::class, 'exportPdf']);
            Route::get("{$vendorPrefix}/import/template", [VendorApiController::class, 'downloadTemplate']);
            Route::post("{$vendorPrefix}/import", [VendorApiController::class, 'import']);
            Route::get("{$vendorPrefix}/form-options", [VendorApiController::class, 'formOptions']);
            Route::apiResource($vendorPrefix, VendorApiController::class);
        }

        // Items
        Route::get('items/export', [ItemApiController::class, 'export']);
        Route::get('items/export/excel', [ItemApiController::class, 'exportExcel']);
        Route::get('items/export/pdf', [ItemApiController::class, 'exportPdf']);
        Route::post('items/import', [ItemApiController::class, 'import']);
        Route::get('items/form-options', [ItemApiController::class, 'formOptions']);
        Route::apiResource('items', ItemApiController::class);

        // Projects (Time & Billable)
        Route::get('projects/export', [AccountsProjectApiController::class, 'export']);
        Route::get('projects/export/excel', [AccountsProjectApiController::class, 'exportExcel']);
        Route::get('projects/export/pdf', [AccountsProjectApiController::class, 'exportPdf']);
        Route::get('projects/form-options', [AccountsProjectApiController::class, 'formOptions']);
        Route::get('projects/preferences', [AccountsProjectApiController::class, 'getPreferences']);
        Route::put('projects/preferences', [AccountsProjectApiController::class, 'updatePreferences']);
        Route::get('projects/timer/active', [AccountsProjectApiController::class, 'activeTimer']);
        Route::post('projects/timer/start', [AccountsProjectApiController::class, 'startTimer']);
        Route::post('projects/timer/stop', [AccountsProjectApiController::class, 'stopTimer']);
        Route::delete('projects/timer/discard', [AccountsProjectApiController::class, 'discardTimer']);
        Route::delete('projects/time-logs/{timeLog}', [AccountsProjectApiController::class, 'destroyTimeLog']);
        Route::post('projects/{project}/time-logs', [AccountsProjectApiController::class, 'storeTimeLog']);
        Route::apiResource('projects', AccountsProjectApiController::class);

        // Timesheets (Time & Billable)
        Route::get('timesheets/export', [TimesheetApiController::class, 'export']);
        Route::get('timesheets/export/excel', [TimesheetApiController::class, 'exportExcel']);
        Route::get('timesheets/export/pdf', [TimesheetApiController::class, 'exportPdf']);
        Route::get('timesheets/form-options', [TimesheetApiController::class, 'formOptions']);
        Route::post('timesheets/{timesheet}/comments', [TimesheetApiController::class, 'addComment']);
        Route::delete('timesheets/{timesheet}/comments/{comment}', [TimesheetApiController::class, 'deleteComment']);
        Route::apiResource('timesheets', TimesheetApiController::class);

        // Base Currency Adjustments
        Route::get('currency-adjustments/form-options', [CurrencyAdjustmentApiController::class, 'formOptions']);
        Route::apiResource('currency-adjustments', CurrencyAdjustmentApiController::class)->only(['index', 'store', 'destroy']);

        // Chart of Accounts
        Route::get('chart-of-accounts/form-options', [ChartOfAccountApiController::class, 'formOptions']);
        Route::patch('chart-of-accounts/{chartOfAccount}/status', [ChartOfAccountApiController::class, 'updateStatus']);
        Route::apiResource('chart-of-accounts', ChartOfAccountApiController::class);

        // Manual Journals
        Route::get('manual-journals/form-options', [ManualJournalApiController::class, 'formOptions']);
        Route::get('manual-journals/number-settings', [ManualJournalApiController::class, 'getNumberSettings']);
        Route::put('manual-journals/number-settings', [ManualJournalApiController::class, 'updateNumberSettings']);
        Route::post('manual-journals/{manualJournal}/publish', [ManualJournalApiController::class, 'publish']);
        Route::post('manual-journals/{manualJournal}/unpublish', [ManualJournalApiController::class, 'unpublish']);
        Route::post('manual-journals/{manualJournal}/duplicate', [ManualJournalApiController::class, 'duplicate']);
        Route::post('manual-journals/{manualJournal}/reverse', [ManualJournalApiController::class, 'reverse']);
        Route::get('manual-journals/{manualJournal}/activity-logs', [ManualJournalApiController::class, 'activityLogs']);
        Route::post('manual-journals/{manualJournal}/attachments', [ManualJournalApiController::class, 'uploadAttachments']);
        Route::get('manual-journals/{manualJournal}/attachments/{attachment}/download', [ManualJournalApiController::class, 'downloadAttachment']);
        Route::delete('manual-journals/{manualJournal}/attachments/{attachment}', [ManualJournalApiController::class, 'deleteAttachment']);
        Route::apiResource('manual-journals', ManualJournalApiController::class);

        // Budgets
        Route::get('budgets/form-options', [BudgetApiController::class, 'formOptions']);
        Route::post('budgets/{budget}/autofill', [BudgetApiController::class, 'autofill']);
        Route::post('budgets/{budget}/clone', [BudgetApiController::class, 'clone']);
        Route::get('budgets/{budget}/export', [BudgetApiController::class, 'export']);
        Route::apiResource('budgets', BudgetApiController::class);

         // Bulk Update
        Route::get('bulk-update/form-options', [BulkUpdateApiController::class, 'formOptions']);
        Route::post('bulk-update/filter', [BulkUpdateApiController::class, 'filter']);
        Route::post('bulk-update/execute', [BulkUpdateApiController::class, 'execute']);
        Route::get('bulk-update/history', [BulkUpdateApiController::class, 'history']);
        Route::get('bulk-update/history/{bulkUpdateLog}', [BulkUpdateApiController::class, 'showHistory']);

        // Transaction Locking
        Route::get('transaction-locking', [TransactionLockingApiController::class, 'index']);
        Route::post('transaction-locking/lock', [TransactionLockingApiController::class, 'lock']);
        Route::put('transaction-locking/edit', [TransactionLockingApiController::class, 'edit']);
        Route::post('transaction-locking/unlock', [TransactionLockingApiController::class, 'unlock']);
        Route::post('transaction-locking/partial-unlock', [TransactionLockingApiController::class, 'partialUnlock']);
        Route::post('transaction-locking/cancel-partial-unlock', [TransactionLockingApiController::class, 'cancelPartialUnlock']);
        Route::put('transaction-locking/settings', [TransactionLockingApiController::class, 'updateSettings']);
        Route::post('transaction-locking/check', [TransactionLockingApiController::class, 'check']);
        Route::get('transaction-locking/history', [TransactionLockingApiController::class, 'history']);

        // Reports -> Payments Received
        Route::get('reports/payments-received/form-options', [PaymentReceivedReportApiController::class, 'formOptions']);
        foreach ([
            'reports/payments-received'   => ['index', 'export', 'exportPdf', 'exportExcel'],
            'reports/time-to-get-paid'    => ['timeToGetPaid', 'exportTimeToGetPaid', 'exportTimeToGetPaidPdf', 'exportTimeToGetPaidExcel'],
            'reports/credit-note-details' => ['creditNoteDetails', 'exportCreditNoteDetails', 'exportCreditNoteDetailsPdf', 'exportCreditNoteDetailsExcel'],
            'reports/refund-history'      => ['refundHistory', 'exportRefundHistory', 'exportRefundHistoryPdf', 'exportRefundHistoryExcel'],
        ] as $prPrefix => [$run, $exp, $pdf, $excel]) {
            Route::get("{$prPrefix}/export", [PaymentReceivedReportApiController::class, $exp]);
            Route::get("{$prPrefix}/export/pdf", [PaymentReceivedReportApiController::class, $pdf]);
            Route::get("{$prPrefix}/export/excel", [PaymentReceivedReportApiController::class, $excel]);
            Route::match(['get', 'post'], $prPrefix, [PaymentReceivedReportApiController::class, $run]);
        }

        // Reports -> Sales (/api/admin/accounts/reports/sales-*)
        Route::get('reports/sales/form-options', [SalesReportApiController::class, 'formOptions']);
        foreach ([
            'reports/sales-by-customer'                        => ['salesByCustomer', 'exportSalesByCustomer', 'exportSalesByCustomerPdf', 'exportSalesByCustomerExcel'],
            'reports/sales-by-item'                            => ['salesByItem', 'exportSalesByItem', 'exportSalesByItemPdf', 'exportSalesByItemExcel'],
            'reports/sales-by-salesperson'                     => ['salesBySalesperson', 'exportSalesBySalesperson', 'exportSalesBySalespersonPdf', 'exportSalesBySalespersonExcel'],
            'reports/sales-summary'                            => ['salesSummary', 'exportSalesSummary', 'exportSalesSummaryPdf', 'exportSalesSummaryExcel'],
            'reports/sales-channel-integrations-sync-summary'  => ['salesChannelSyncSummary', 'exportSalesChannelSyncSummary', 'exportSalesChannelSyncSummaryPdf', 'exportSalesChannelSyncSummaryExcel'],
        ] as $salesPrefix => [$run, $exp, $pdf, $excel]) {
            Route::get("{$salesPrefix}/export", [SalesReportApiController::class, $exp]);
            Route::get("{$salesPrefix}/export/pdf", [SalesReportApiController::class, $pdf]);
            Route::get("{$salesPrefix}/export/excel", [SalesReportApiController::class, $excel]);
            Route::match(['get', 'post'], $salesPrefix, [SalesReportApiController::class, $run]);
        }

        // Reports -> Recurring Invoices (/api/admin/accounts/reports/recurring-*)
        Route::get('reports/recurring-invoices/form-options', [RecurringInvoiceReportApiController::class, 'formOptions']);
        Route::get('reports/recurring-invoice-details/export', [RecurringInvoiceReportApiController::class, 'exportRecurringInvoiceDetails']);
        Route::get('reports/recurring-invoice-details/export/pdf', [RecurringInvoiceReportApiController::class, 'exportRecurringInvoiceDetailsPdf']);
        Route::get('reports/recurring-invoice-details/export/excel', [RecurringInvoiceReportApiController::class, 'exportRecurringInvoiceDetailsExcel']);
        Route::match(['get', 'post'], 'reports/recurring-invoice-details', [RecurringInvoiceReportApiController::class, 'recurringInvoiceDetails']);

        // Reports -> Payables (/api/admin/accounts/reports/*)
        Route::get('reports/payables/form-options', [PayablesReportApiController::class, 'formOptions']);
        foreach ([
            'reports/vendor-balance-summary' => ['vendorBalanceSummary', 'exportVendorBalanceSummary', 'exportVendorBalanceSummaryPdf', 'exportVendorBalanceSummaryExcel'],
            'reports/ap-aging-summary'       => ['apAgingSummary', 'exportApAgingSummary', 'exportApAgingSummaryPdf', 'exportApAgingSummaryExcel'],
            'reports/ap-aging-details'       => ['apAgingDetails', 'exportApAgingDetails', 'exportApAgingDetailsPdf', 'exportApAgingDetailsExcel'],
            'reports/bill-details'           => ['billDetails', 'exportBillDetails', 'exportBillDetailsPdf', 'exportBillDetailsExcel'],
            'reports/vendor-credit-details'  => ['vendorCreditDetails', 'exportVendorCreditDetails', 'exportVendorCreditDetailsPdf', 'exportVendorCreditDetailsExcel'],
            'reports/payments-made'          => ['paymentsMade', 'exportPaymentsMade', 'exportPaymentsMadePdf', 'exportPaymentsMadeExcel'],
        ] as $payPrefix => [$run, $exp, $pdf, $excel]) {
            Route::get("{$payPrefix}/export", [PayablesReportApiController::class, $exp]);
            Route::get("{$payPrefix}/export/pdf", [PayablesReportApiController::class, $pdf]);
            Route::get("{$payPrefix}/export/excel", [PayablesReportApiController::class, $excel]);
            Route::match(['get', 'post'], $payPrefix, [PayablesReportApiController::class, $run]);
        }

        // Reports -> Purchases and Expenses (/api/admin/accounts/reports/*)
        Route::get('reports/purchases-and-expenses/form-options', [PurchasesExpensesReportApiController::class, 'formOptions']);
        foreach ([
            'reports/purchases-by-vendor'  => ['purchasesByVendor', 'exportPurchasesByVendor', 'exportPurchasesByVendorPdf', 'exportPurchasesByVendorExcel'],
            'reports/purchases-by-item'    => ['purchasesByItem', 'exportPurchasesByItem', 'exportPurchasesByItemPdf', 'exportPurchasesByItemExcel'],
            'reports/expense-details'      => ['expenseDetails', 'exportExpenseDetails', 'exportExpenseDetailsPdf', 'exportExpenseDetailsExcel'],
            'reports/expenses-by-category' => ['expensesByCategory', 'exportExpensesByCategory', 'exportExpensesByCategoryPdf', 'exportExpensesByCategoryExcel'],
        ] as $pePrefix => [$run, $exp, $pdf, $excel]) {
            Route::get("{$pePrefix}/export", [PurchasesExpensesReportApiController::class, $exp]);
            Route::get("{$pePrefix}/export/pdf", [PurchasesExpensesReportApiController::class, $pdf]);
            Route::get("{$pePrefix}/export/excel", [PurchasesExpensesReportApiController::class, $excel]);
            Route::match(['get', 'post'], $pePrefix, [PurchasesExpensesReportApiController::class, $run]);
        }

        // Reports -> Taxes (/api/admin/accounts/reports/*)
        Route::get('reports/taxes/form-options', [TaxReportApiController::class, 'formOptions']);
        foreach ([
            'reports/tds-summary'             => ['tdsSummary', 'exportTdsSummary', 'exportTdsSummaryPdf', 'exportTdsSummaryExcel'],
            'reports/tds-receivable-summary'  => ['tdsReceivableSummary', 'exportTdsReceivableSummary', 'exportTdsReceivableSummaryPdf', 'exportTdsReceivableSummaryExcel'],
            'reports/tcs-payable-summary'     => ['tcsPayableSummary', 'exportTcsPayableSummary', 'exportTcsPayableSummaryPdf', 'exportTcsPayableSummaryExcel'],
        ] as $taxPrefix => [$run, $exp, $pdf, $excel]) {
            Route::get("{$taxPrefix}/export", [TaxReportApiController::class, $exp]);
            Route::get("{$taxPrefix}/export/pdf", [TaxReportApiController::class, $pdf]);
            Route::get("{$taxPrefix}/export/excel", [TaxReportApiController::class, $excel]);
            Route::match(['get', 'post'], $taxPrefix, [TaxReportApiController::class, $run]);
        }

        // Reports -> Banking (/api/admin/accounts/reports/*)
        Route::get('reports/banking/form-options', [BankingReportApiController::class, 'formOptions']);
        Route::get('reports/reconciliation-status/export', [BankingReportApiController::class, 'exportReconciliationStatus']);
        Route::get('reports/reconciliation-status/export/pdf', [BankingReportApiController::class, 'exportReconciliationStatusPdf']);
        Route::get('reports/reconciliation-status/export/excel', [BankingReportApiController::class, 'exportReconciliationStatusExcel']);
        Route::match(['get', 'post'], 'reports/reconciliation-status', [BankingReportApiController::class, 'reconciliationStatus']);

        // Reports -> Projects and Timesheet (/api/admin/accounts/reports/*)
        Route::get('reports/projects-timesheet/form-options', [ProjectsTimesheetReportApiController::class, 'formOptions']);
        foreach ([
            'reports/timesheet-details'              => ['timesheetDetails', 'exportTimesheetDetails', 'exportTimesheetDetailsPdf', 'exportTimesheetDetailsExcel'],
            'reports/timesheet-profitability-summary'=> ['timesheetProfitabilitySummary', 'exportTimesheetProfitabilitySummary', 'exportTimesheetProfitabilitySummaryPdf', 'exportTimesheetProfitabilitySummaryExcel'],
            'reports/project-summary'                => ['projectSummary', 'exportProjectSummary', 'exportProjectSummaryPdf', 'exportProjectSummaryExcel'],
        ] as $ptPrefix => [$run, $exp, $pdf, $excel]) {
            Route::get("{$ptPrefix}/export", [ProjectsTimesheetReportApiController::class, $exp]);
            Route::get("{$ptPrefix}/export/pdf", [ProjectsTimesheetReportApiController::class, $pdf]);
            Route::get("{$ptPrefix}/export/excel", [ProjectsTimesheetReportApiController::class, $excel]);
            Route::match(['get', 'post'], $ptPrefix, [ProjectsTimesheetReportApiController::class, $run]);
        }

        // Reports -> Receivables & Order Details (/api/admin/accounts/reports/*)
        Route::get('reports/receivables/form-options', [ReceivablesReportApiController::class, 'formOptions']);
        foreach ([
            'reports/ar-aging-summary'         => ['arAgingSummary', 'exportArAgingSummary', 'exportArAgingSummaryPdf', 'exportArAgingSummaryExcel'],
            'reports/ar-aging-details'         => ['arAgingDetails', 'exportArAgingDetails', 'exportArAgingDetailsPdf', 'exportArAgingDetailsExcel'],
            'reports/invoice-details'          => ['invoiceDetails', 'exportInvoiceDetails', 'exportInvoiceDetailsPdf', 'exportInvoiceDetailsExcel'],
            'reports/sales-order-details'      => ['salesOrderDetails', 'exportSalesOrderDetails', 'exportSalesOrderDetailsPdf', 'exportSalesOrderDetailsExcel'],
            'reports/delivery-challan-details' => ['deliveryChallanDetails', 'exportDeliveryChallanDetails', 'exportDeliveryChallanDetailsPdf', 'exportDeliveryChallanDetailsExcel'],
        ] as $recPrefix => [$run, $exp, $pdf, $excel]) {
            Route::get("{$recPrefix}/export", [ReceivablesReportApiController::class, $exp]);
            Route::get("{$recPrefix}/export/pdf", [ReceivablesReportApiController::class, $pdf]);
            Route::get("{$recPrefix}/export/excel", [ReceivablesReportApiController::class, $excel]);
            Route::match(['get', 'post'], $recPrefix, [ReceivablesReportApiController::class, $run]);
        }

        // Reports -> Retention (/api/admin/accounts/reports/*)
        Route::get('reports/retention/form-options', [RetentionReportApiController::class, 'formOptions']);
        Route::get('reports/renewal-failures/export', [RetentionReportApiController::class, 'exportRenewalFailures']);
        Route::get('reports/renewal-failures/export/pdf', [RetentionReportApiController::class, 'exportRenewalFailuresPdf']);
        Route::get('reports/renewal-failures/export/excel', [RetentionReportApiController::class, 'exportRenewalFailuresExcel']);
        Route::match(['get', 'post'], 'reports/renewal-failures', [RetentionReportApiController::class, 'renewalFailures']);
        Route::patch('reports/renewal-failures/{id}/resolve', [RetentionReportApiController::class, 'resolveFailure']);

        // Reports -> Receivables (Extended)
        Route::get('reports/receivables-extended/form-options', [ReceivableReportApiController::class, 'formOptions']);
        Route::get('reports/quote-details/export', [ReceivableReportApiController::class, 'exportQuoteDetails']);
        Route::get('reports/quote-details', [ReceivableReportApiController::class, 'quoteDetails']);
        Route::get('reports/quote-item-details/export', [ReceivableReportApiController::class, 'exportQuoteItemDetails']);
        Route::get('reports/quote-item-details', [ReceivableReportApiController::class, 'quoteItemDetails']);
        Route::get('reports/customer-balance-summary/export', [ReceivableReportApiController::class, 'exportCustomerBalanceSummary']);
        Route::get('reports/customer-balance-summary', [ReceivableReportApiController::class, 'customerBalanceSummary']);
        Route::get('reports/receivable-summary/export', [ReceivableReportApiController::class, 'exportReceivableSummary']);
        Route::get('reports/receivable-summary', [ReceivableReportApiController::class, 'receivableSummary']);
        Route::get('reports/receivable-details/export', [ReceivableReportApiController::class, 'exportReceivableDetails']);
        Route::get('reports/receivable-details', [ReceivableReportApiController::class, 'receivableDetails']);

        // Reports -> Payables (Extended)
        Route::get('reports/payables-extended/form-options', [PayableReportApiController::class, 'formOptions']);
        Route::get('reports/payables/refund-history/export', [PayableReportApiController::class, 'exportRefundHistory']);
        Route::get('reports/payables/refund-history', [PayableReportApiController::class, 'refundHistory']);
        Route::get('reports/purchase-order-details/export', [PayableReportApiController::class, 'exportPurchaseOrderDetails']);
        Route::get('reports/purchase-order-details', [PayableReportApiController::class, 'purchaseOrderDetails']);
        Route::get('reports/purchase-orders-by-vendor/export', [PayableReportApiController::class, 'exportPurchaseOrdersByVendor']);
        Route::get('reports/purchase-orders-by-vendor', [PayableReportApiController::class, 'purchaseOrdersByVendor']);
        Route::get('reports/purchase-order-by-item/export', [PayableReportApiController::class, 'exportPurchaseOrderByItem']);
        Route::get('reports/purchase-order-by-item', [PayableReportApiController::class, 'purchaseOrderByItem']);
        Route::get('reports/payable-summary/export', [PayableReportApiController::class, 'exportPayableSummary']);
        Route::get('reports/payable-summary', [PayableReportApiController::class, 'payableSummary']);
        Route::get('reports/payable-details/export', [PayableReportApiController::class, 'exportPayableDetails']);
        Route::get('reports/payable-details', [PayableReportApiController::class, 'payableDetails']);

        // Reports -> Purchases and Expenses
        Route::get('reports/purchases-expenses/form-options', [PurchaseExpenseReportApiController::class, 'formOptions']);
        Route::get('reports/expenses-by-customer/export', [PurchaseExpenseReportApiController::class, 'exportExpensesByCustomer']);
        Route::get('reports/expenses-by-customer', [PurchaseExpenseReportApiController::class, 'expensesByCustomer']);
        Route::get('reports/expenses-by-project/export', [PurchaseExpenseReportApiController::class, 'exportExpensesByProject']);
        Route::get('reports/expenses-by-project', [PurchaseExpenseReportApiController::class, 'expensesByProject']);
        Route::get('reports/expenses-by-employee/export', [PurchaseExpenseReportApiController::class, 'exportExpensesByEmployee']);
        Route::get('reports/expenses-by-employee', [PurchaseExpenseReportApiController::class, 'expensesByEmployee']);
        Route::get('reports/billable-expense-details/export', [PurchaseExpenseReportApiController::class, 'exportBillableExpenseDetails']);
        Route::get('reports/billable-expense-details', [PurchaseExpenseReportApiController::class, 'billableExpenseDetails']);

        // Reports -> Projects and Timesheet (Extended)
        Route::get('reports/projects-timesheet-extended/form-options', [ProjectTimesheetReportApiController::class, 'formOptions']);
        Route::get('reports/project-details/export', [ProjectTimesheetReportApiController::class, 'exportProjectDetails']);
        Route::get('reports/project-details', [ProjectTimesheetReportApiController::class, 'projectDetails']);
        Route::get('reports/projects-cost-summary/export', [ProjectTimesheetReportApiController::class, 'exportProjectsCostSummary']);
        Route::get('reports/projects-cost-summary', [ProjectTimesheetReportApiController::class, 'projectsCostSummary']);
        Route::get('reports/projects-revenue-summary/export', [ProjectTimesheetReportApiController::class, 'exportProjectsRevenueSummary']);
        Route::get('reports/projects-revenue-summary', [ProjectTimesheetReportApiController::class, 'projectsRevenueSummary']);
        Route::get('reports/projects-performance-summary/export', [ProjectTimesheetReportApiController::class, 'exportProjectsPerformanceSummary']);
        Route::get('reports/projects-performance-summary', [ProjectTimesheetReportApiController::class, 'projectsPerformanceSummary']);

        // Reports -> Budgets
        Route::get('reports/budgets/form-options', [BudgetReportApiController::class, 'formOptions']);
        Route::get('reports/budget-vs-actuals/export', [BudgetReportApiController::class, 'exportBudgetVsActuals']);
        Route::get('reports/budget-vs-actuals', [BudgetReportApiController::class, 'budgetVsActuals']);

         // Reports -> Currency
        Route::get('reports/currency/form-options', [CurrencyReportApiController::class, 'formOptions']);
        Route::get('reports/realized-gain-or-loss/export', [CurrencyReportApiController::class, 'exportRealizedGainOrLoss']);
        Route::get('reports/realized-gain-or-loss', [CurrencyReportApiController::class, 'realizedGainOrLoss']);
        Route::get('reports/unrealized-gain-or-loss/export', [CurrencyReportApiController::class, 'exportUnrealizedGainOrLoss']);
        Route::get('reports/unrealized-gain-or-loss', [CurrencyReportApiController::class, 'unrealizedGainOrLoss']);

         // Reports -> Activity
        Route::get('reports/activity/form-options', [ActivityReportApiController::class, 'formOptions']);
        Route::get('reports/system-mails/export', [ActivityReportApiController::class, 'exportSystemMails']);
        Route::get('reports/system-mails', [ActivityReportApiController::class, 'systemMails']);
        Route::get('reports/activity-logs/export', [ActivityReportApiController::class, 'exportActivityLogs']);
        Route::get('reports/activity-logs', [ActivityReportApiController::class, 'activityLogs']);
        Route::get('reports/exception-report/export', [ActivityReportApiController::class, 'exportExceptionReport']);
        Route::get('reports/exception-report', [ActivityReportApiController::class, 'exceptionReport']);
        Route::get('reports/portal-activities/export', [ActivityReportApiController::class, 'exportPortalActivities']);
        Route::get('reports/portal-activities', [ActivityReportApiController::class, 'portalActivities']);
        Route::get('reports/customer-reviews/export', [ActivityReportApiController::class, 'exportCustomerReviews']);
        Route::get('reports/customer-reviews', [ActivityReportApiController::class, 'customerReviews']);
        Route::get('reports/api-usage/export', [ActivityReportApiController::class, 'exportApiUsage']);
        Route::get('reports/api-usage', [ActivityReportApiController::class, 'apiUsage']);

        // Reports -> Automation
        Route::get('reports/automation/form-options', [AutomationReportApiController::class, 'formOptions']);
        Route::get('reports/scheduled-date-workflow-rules/export', [AutomationReportApiController::class, 'exportScheduledDateWorkflowRules']);
        Route::get('reports/scheduled-date-workflow-rules', [AutomationReportApiController::class, 'scheduledDateWorkflowRules']);
        Route::get('reports/scheduled-time-workflow-actions/export', [AutomationReportApiController::class, 'exportScheduledTimeWorkflowActions']);
        Route::get('reports/scheduled-time-workflow-actions', [AutomationReportApiController::class, 'scheduledTimeWorkflowActions']);
        Route::get('reports/workflow-execution-logs/export', [AutomationReportApiController::class, 'exportWorkflowExecutionLogs']);
        Route::get('reports/workflow-execution-logs', [AutomationReportApiController::class, 'workflowExecutionLogs']);

        // Delivery Challans
        Route::get('delivery-challans/customers', [DeliveryChallanApiController::class, 'customers']);
        Route::get('delivery-challans/export', [DeliveryChallanApiController::class, 'export']);
        Route::get('delivery-challans/export/excel', [DeliveryChallanApiController::class, 'exportExcel']);
        Route::get('delivery-challans/export/pdf', [DeliveryChallanApiController::class, 'exportPdf']);
        Route::post('delivery-challans/import', [DeliveryChallanApiController::class, 'import']);
        Route::get('delivery-challans/form-options', [DeliveryChallanApiController::class, 'formOptions']);
        Route::apiResource('delivery-challans', DeliveryChallanApiController::class);

        // Payments Received
        Route::get('payments-received/customers', [PaymentReceiptApiController::class, 'customers']);
        Route::get('payments-received/export', [PaymentReceiptApiController::class, 'export']);
        Route::get('payments-received/export/excel', [PaymentReceiptApiController::class, 'exportExcel']);
        Route::get('payments-received/export/pdf', [PaymentReceiptApiController::class, 'exportPdf']);
        Route::post('payments-received/import', [PaymentReceiptApiController::class, 'import']);
        Route::get('payments-received/form-options', [PaymentReceiptApiController::class, 'formOptions']);
        Route::apiResource('payments-received', PaymentReceiptApiController::class);
        Route::apiResource('payment-receipts', PaymentReceiptApiController::class);
        // Sales -> Invoices (/api/admin/accounts/sales/invoices)
        Route::get('sales/invoices/export', [InvoiceApiController::class, 'export']);
        Route::get('sales/invoices/export/excel', [InvoiceApiController::class, 'exportExcel']);
        Route::get('sales/invoices/export/pdf', [InvoiceApiController::class, 'exportPdf']);
        Route::post('sales/invoices/import', [InvoiceApiController::class, 'import']);
        Route::get('sales/invoices/form-options', [InvoiceApiController::class, 'formOptions']);
        Route::get('sales/invoices/number-settings', [InvoiceApiController::class, 'getNumberSettings']);
        Route::put('sales/invoices/number-settings', [InvoiceApiController::class, 'updateNumberSettings']);
        Route::patch('sales/invoices/{invoice}/status', [InvoiceApiController::class, 'updateStatus']);
        Route::get('sales/invoices/{invoice}/pdf', [InvoiceApiController::class, 'downloadPdf']);
        Route::post('sales/invoices/{invoice}/send-email', [InvoiceApiController::class, 'sendEmail']);
        Route::get('sales/invoices/{invoice}/payments', [InvoiceApiController::class, 'payments']);
        Route::post('sales/invoices/{invoice}/record-payment', [InvoiceApiController::class, 'recordPayment']);
        Route::delete('sales/invoices/{invoice}/attachments/{attachment}', [InvoiceApiController::class, 'deleteAttachment']);
        Route::apiResource('sales/invoices', InvoiceApiController::class);

        // Sales -> Recurring Invoices (/api/admin/accounts/sales/recurring)
        Route::get('sales/recurring/export', [RecurringInvoiceApiController::class, 'export']);
        Route::get('sales/recurring/export/excel', [RecurringInvoiceApiController::class, 'exportExcel']);
        Route::get('sales/recurring/export/pdf', [RecurringInvoiceApiController::class, 'exportPdf']);
        Route::post('sales/recurring/import', [RecurringInvoiceApiController::class, 'import']);
        Route::get('sales/recurring/form-options', [RecurringInvoiceApiController::class, 'formOptions']);
        Route::patch('sales/recurring/{recurring}/status', [RecurringInvoiceApiController::class, 'updateStatus']);
        Route::post('sales/recurring/{recurring}/generate-invoice', [RecurringInvoiceApiController::class, 'generateInvoice']);
        Route::apiResource('sales/recurring', RecurringInvoiceApiController::class);

        // Purchases -> Purchase Orders (/api/admin/accounts/purchases/purchase-orders & /api/admin/accounts/purchase-orders)
        foreach (['purchases/purchase-orders', 'purchase-orders'] as $poPrefix) {
            Route::get("{$poPrefix}/export", [PurchaseOrderApiController::class, 'export']);
            Route::get("{$poPrefix}/export/excel", [PurchaseOrderApiController::class, 'exportExcel']);
            Route::get("{$poPrefix}/export/pdf", [PurchaseOrderApiController::class, 'exportPdf']);
            Route::get("{$poPrefix}/import/template", [PurchaseOrderApiController::class, 'downloadTemplate']);
            Route::post("{$poPrefix}/import", [PurchaseOrderApiController::class, 'import']);
            Route::get("{$poPrefix}/form-options", [PurchaseOrderApiController::class, 'formOptions']);
            Route::get("{$poPrefix}/number-settings", [PurchaseOrderApiController::class, 'getNumberSettings']);
            Route::put("{$poPrefix}/number-settings", [PurchaseOrderApiController::class, 'updateNumberSettings']);
            Route::patch("{$poPrefix}/{purchase_order}/status", [PurchaseOrderApiController::class, 'updateStatus']);
            Route::post("{$poPrefix}/{purchase_order}/convert-to-bill", [PurchaseOrderApiController::class, 'convertToBill']);
            Route::get("{$poPrefix}/{purchase_order}/pdf", [PurchaseOrderApiController::class, 'downloadPdf']);
            Route::get("{$poPrefix}/{purchase_order}/email-preview", [PurchaseOrderApiController::class, 'emailPreview']);
            Route::post("{$poPrefix}/{purchase_order}/send-email", [PurchaseOrderApiController::class, 'sendEmail']);
            Route::post("{$poPrefix}/{purchase_order}/send", [PurchaseOrderApiController::class, 'sendEmail']);
            Route::get("{$poPrefix}/{purchase_order}/share", [PurchaseOrderApiController::class, 'shareLink']);
            Route::post("{$poPrefix}/{purchase_order}/share", [PurchaseOrderApiController::class, 'shareLink']);
            Route::post("{$poPrefix}/{purchase_order}/share-link", [PurchaseOrderApiController::class, 'shareLink']);
            Route::delete("{$poPrefix}/{purchase_order}/share", [PurchaseOrderApiController::class, 'revokeShareLink']);
            Route::post("{$poPrefix}/{purchase_order}/attachments", [PurchaseOrderApiController::class, 'uploadAttachments']);
            Route::delete("{$poPrefix}/{purchase_order}/attachments/{attachment}", [PurchaseOrderApiController::class, 'deleteAttachment']);
            Route::apiResource($poPrefix, PurchaseOrderApiController::class);
        }

        // Purchases -> Bills (/api/admin/accounts/purchases/bills & /api/admin/accounts/bills)
        foreach (['purchases/bills', 'bills'] as $billPrefix) {
            Route::get("{$billPrefix}/export", [BillApiController::class, 'export']);
            Route::get("{$billPrefix}/export/excel", [BillApiController::class, 'exportExcel']);
            Route::get("{$billPrefix}/export/pdf", [BillApiController::class, 'exportPdf']);
            Route::get("{$billPrefix}/import/template", [BillApiController::class, 'downloadTemplate']);
            Route::post("{$billPrefix}/import", [BillApiController::class, 'import']);
            Route::get("{$billPrefix}/form-options", [BillApiController::class, 'formOptions']);
            Route::get("{$billPrefix}/number-settings", [BillApiController::class, 'getNumberSettings']);
            Route::put("{$billPrefix}/number-settings", [BillApiController::class, 'updateNumberSettings']);
            Route::patch("{$billPrefix}/{bill}/status", [BillApiController::class, 'updateStatus']);
            Route::get("{$billPrefix}/{bill}/pdf", [BillApiController::class, 'downloadPdf']);
            Route::get("{$billPrefix}/{bill}/payments", [BillApiController::class, 'payments']);
            Route::post("{$billPrefix}/{bill}/record-payment", [BillApiController::class, 'recordPayment']);
            Route::delete("{$billPrefix}/{bill}/attachments/{attachment}", [BillApiController::class, 'deleteAttachment']);
            Route::apiResource($billPrefix, BillApiController::class);
        }

        // Purchases -> Recurring Bills (/api/admin/accounts/purchases/recurring-bills & /api/admin/accounts/recurring-bills)
        foreach (['purchases/recurring-bills', 'recurring-bills'] as $rbPrefix) {
            Route::get("{$rbPrefix}/export", [RecurringBillApiController::class, 'export']);
            Route::get("{$rbPrefix}/export/excel", [RecurringBillApiController::class, 'exportExcel']);
            Route::get("{$rbPrefix}/export/pdf", [RecurringBillApiController::class, 'exportPdf']);
            Route::post("{$rbPrefix}/import", [RecurringBillApiController::class, 'import']);
            Route::get("{$rbPrefix}/form-options", [RecurringBillApiController::class, 'formOptions']);
            Route::patch("{$rbPrefix}/{recurring_bill}/status", [RecurringBillApiController::class, 'updateStatus']);
            Route::post("{$rbPrefix}/{recurring_bill}/generate-bill", [RecurringBillApiController::class, 'generateBill']);
            Route::apiResource($rbPrefix, RecurringBillApiController::class);
        }

        // Purchases / Spend -> Payments Made (/api/admin/accounts/purchases/payments-made, /payments-made, /spend/payments)
        foreach (['purchases/payments-made', 'payments-made', 'spend/payments'] as $pmPrefix) {
            Route::get("{$pmPrefix}/export", [PaymentMadeApiController::class, 'export']);
            Route::get("{$pmPrefix}/export/excel", [PaymentMadeApiController::class, 'exportExcel']);
            Route::get("{$pmPrefix}/export/pdf", [PaymentMadeApiController::class, 'exportPdf']);
            Route::get("{$pmPrefix}/import/template", [PaymentMadeApiController::class, 'downloadTemplate']);
            Route::post("{$pmPrefix}/import", [PaymentMadeApiController::class, 'import']);
            Route::get("{$pmPrefix}/form-options", [PaymentMadeApiController::class, 'formOptions']);
            Route::get("{$pmPrefix}/vendors/{vendor}/unpaid-bills", [PaymentMadeApiController::class, 'vendorUnpaidBills']);
            Route::get("{$pmPrefix}/number-settings", [PaymentMadeApiController::class, 'getNumberSettings']);
            Route::put("{$pmPrefix}/number-settings", [PaymentMadeApiController::class, 'updateNumberSettings']);
            Route::post("{$pmPrefix}/{payment}/mark-as-paid", [PaymentMadeApiController::class, 'markAsPaid']);
            Route::patch("{$pmPrefix}/{payment}/status", [PaymentMadeApiController::class, 'updateStatus']);
            Route::get("{$pmPrefix}/{payment}/pdf", [PaymentMadeApiController::class, 'downloadPdf']);
            Route::delete("{$pmPrefix}/{payment}/attachments/{attachment}", [PaymentMadeApiController::class, 'deleteAttachment']);
            Route::apiResource($pmPrefix, PaymentMadeApiController::class);
        }

        // Purchases -> Vendor Credits (/api/admin/accounts/purchases/vendor-credits & /api/admin/accounts/vendor-credits)
        foreach (['purchases/vendor-credits', 'vendor-credits'] as $vcPrefix) {
            Route::get("{$vcPrefix}/export", [VendorCreditApiController::class, 'export']);
            Route::get("{$vcPrefix}/export/excel", [VendorCreditApiController::class, 'exportExcel']);
            Route::get("{$vcPrefix}/export/pdf", [VendorCreditApiController::class, 'exportPdf']);
            Route::get("{$vcPrefix}/import/template", [VendorCreditApiController::class, 'downloadTemplate']);
            Route::post("{$vcPrefix}/import", [VendorCreditApiController::class, 'import']);
            Route::get("{$vcPrefix}/form-options", [VendorCreditApiController::class, 'formOptions']);
            Route::get("{$vcPrefix}/vendors/{vendor}/unpaid-bills", [VendorCreditApiController::class, 'vendorUnpaidBills']);
            Route::get("{$vcPrefix}/number-settings", [VendorCreditApiController::class, 'getNumberSettings']);
            Route::put("{$vcPrefix}/number-settings", [VendorCreditApiController::class, 'updateNumberSettings']);
            Route::patch("{$vcPrefix}/{vendorCredit}/status", [VendorCreditApiController::class, 'updateStatus']);
            Route::get("{$vcPrefix}/{vendorCredit}/pdf", [VendorCreditApiController::class, 'downloadPdf']);
            Route::get("{$vcPrefix}/{vendorCredit}/applied-bills", [VendorCreditApiController::class, 'appliedBills']);
            Route::post("{$vcPrefix}/{vendorCredit}/apply-to-bills", [VendorCreditApiController::class, 'applyToBills']);
            Route::delete("{$vcPrefix}/{vendorCredit}/applied-bills/{appliedBill}", [VendorCreditApiController::class, 'unapplyBill']);
            Route::delete("{$vcPrefix}/{vendorCredit}/attachments/{attachment}", [VendorCreditApiController::class, 'deleteAttachment']);
            Route::apiResource($vcPrefix, VendorCreditApiController::class);
        }
        // Purchases -> Expenses (/api/admin/accounts/purchases/expenses & /api/admin/accounts/expenses)
        foreach (['purchases/expenses', 'expenses'] as $expPrefix) {
            Route::get("{$expPrefix}/export", [ExpenseApiController::class, 'export']);
            Route::get("{$expPrefix}/export/excel", [ExpenseApiController::class, 'exportExcel']);
            Route::get("{$expPrefix}/export/pdf", [ExpenseApiController::class, 'exportPdf']);
            Route::get("{$expPrefix}/import/template", [ExpenseApiController::class, 'downloadTemplate']);
            Route::post("{$expPrefix}/import", [ExpenseApiController::class, 'import']);
            Route::get("{$expPrefix}/form-options", [ExpenseApiController::class, 'formOptions']);
            Route::post("{$expPrefix}/bulk", [ExpenseApiController::class, 'bulkStore']);
            Route::get("{$expPrefix}/{expense}/pdf", [ExpenseApiController::class, 'downloadPdf']);
            Route::post("{$expPrefix}/{expense}/make-recurring", [ExpenseApiController::class, 'makeRecurring']);
            Route::post("{$expPrefix}/{expense}/attachments", [ExpenseApiController::class, 'uploadAttachments']);
            Route::delete("{$expPrefix}/{expense}/attachments/{attachment}", [ExpenseApiController::class, 'deleteAttachment']);
            Route::apiResource($expPrefix, ExpenseApiController::class);
        }

        // Purchases -> Recurring Expenses (/api/admin/accounts/purchases/recurring-expenses & /api/admin/accounts/recurring-expenses)
        foreach (['purchases/recurring-expenses', 'recurring-expenses'] as $rePrefix) {
            Route::get("{$rePrefix}/export", [RecurringExpenseApiController::class, 'export']);
            Route::get("{$rePrefix}/export/excel", [RecurringExpenseApiController::class, 'exportExcel']);
            Route::get("{$rePrefix}/export/pdf", [RecurringExpenseApiController::class, 'exportPdf']);
            Route::get("{$rePrefix}/import/template", [RecurringExpenseApiController::class, 'downloadTemplate']);
            Route::post("{$rePrefix}/import", [RecurringExpenseApiController::class, 'import']);
            Route::get("{$rePrefix}/form-options", [RecurringExpenseApiController::class, 'formOptions']);
            Route::patch("{$rePrefix}/{recurring_expense}/status", [RecurringExpenseApiController::class, 'updateStatus']);
            Route::post("{$rePrefix}/{recurring_expense}/generate-expense", [RecurringExpenseApiController::class, 'generateExpense']);
            Route::apiResource($rePrefix, RecurringExpenseApiController::class);
        }
        // Revenue -> Quotes (Primary: /api/admin/accounts/revenue/quotes + alias /api/admin/accounts/quotes)
        foreach (['revenue/quotes', 'quotes'] as $quotePrefix) {
            Route::get("{$quotePrefix}/export", [QuoteApiController::class, 'export']);
            Route::get("{$quotePrefix}/export/excel", [QuoteApiController::class, 'exportExcel']);
            Route::get("{$quotePrefix}/export/pdf", [QuoteApiController::class, 'exportPdf']);
            Route::post("{$quotePrefix}/import", [QuoteApiController::class, 'import']);
            Route::get("{$quotePrefix}/form-options", [QuoteApiController::class, 'formOptions']);
            Route::get("{$quotePrefix}/customer-details/{customerId}", [QuoteApiController::class, 'customerDetails']);
            Route::get("{$quotePrefix}/number-preferences", [QuoteApiController::class, 'numberPreferences']);
            Route::put("{$quotePrefix}/number-preferences", [QuoteApiController::class, 'updateNumberPreferences']);
            Route::patch("{$quotePrefix}/{id}/status", [QuoteApiController::class, 'updateStatus']);
            Route::get("{$quotePrefix}/{id}/pdf", [QuoteApiController::class, 'downloadPdf']);
            Route::post("{$quotePrefix}/{id}/convert-to-sales-order", [QuoteApiController::class, 'convertToSalesOrder']);
            Route::post("{$quotePrefix}/{id}/convert-to-invoice", [QuoteApiController::class, 'convertToInvoice']);
            Route::get("{$quotePrefix}/{id}/email-preview", [QuoteApiController::class, 'emailPreview']);
            Route::post("{$quotePrefix}/{id}/send-email", [QuoteApiController::class, 'sendEmail']);
            Route::apiResource($quotePrefix, QuoteApiController::class);
        }

        // Revenue -> Sales Orders (Primary: /api/admin/accounts/revenue/sales-orders + alias /api/admin/accounts/sales-orders)
        foreach (['revenue/sales-orders', 'sales-orders'] as $soPrefix) {
            Route::get("{$soPrefix}/export", [SalesOrderApiController::class, 'export']);
            Route::get("{$soPrefix}/export/excel", [SalesOrderApiController::class, 'exportExcel']);
            Route::get("{$soPrefix}/export/pdf", [SalesOrderApiController::class, 'exportPdf']);
            Route::post("{$soPrefix}/import", [SalesOrderApiController::class, 'import']);
            Route::get("{$soPrefix}/form-options", [SalesOrderApiController::class, 'formOptions']);
            Route::get("{$soPrefix}/customer-details/{customerId}", [SalesOrderApiController::class, 'customerDetails']);
            Route::get("{$soPrefix}/number-preferences", [SalesOrderApiController::class, 'numberPreferences']);
            Route::put("{$soPrefix}/number-preferences", [SalesOrderApiController::class, 'updateNumberPreferences']);
            Route::patch("{$soPrefix}/{id}/status", [SalesOrderApiController::class, 'updateStatus']);
            Route::post("{$soPrefix}/{id}/attachments", [SalesOrderApiController::class, 'uploadAttachments']);
            Route::delete("{$soPrefix}/{id}/attachments/{attachmentId}", [SalesOrderApiController::class, 'deleteAttachment']);
            Route::get("{$soPrefix}/{id}/attachments/{attachmentId}/download", [SalesOrderApiController::class, 'downloadAttachment']);
            Route::get("{$soPrefix}/{id}/pdf", [SalesOrderApiController::class, 'downloadPdf']);
            Route::apiResource($soPrefix, SalesOrderApiController::class);
        }

        // Revenue -> Credit Notes (Primary: /api/admin/accounts/revenue/credit-notes + alias /api/admin/accounts/credit-notes)
        foreach (['revenue/credit-notes', 'credit-notes'] as $cnPrefix) {
            Route::get("{$cnPrefix}/export", [CreditNoteApiController::class, 'export']);
            Route::get("{$cnPrefix}/export/excel", [CreditNoteApiController::class, 'exportExcel']);
            Route::get("{$cnPrefix}/export/pdf", [CreditNoteApiController::class, 'exportPdf']);
            Route::post("{$cnPrefix}/import", [CreditNoteApiController::class, 'import']);
            Route::get("{$cnPrefix}/form-options", [CreditNoteApiController::class, 'formOptions']);
            Route::get("{$cnPrefix}/customer-details/{customerId}", [CreditNoteApiController::class, 'customerDetails']);
            Route::get("{$cnPrefix}/number-preferences", [CreditNoteApiController::class, 'numberPreferences']);
            Route::put("{$cnPrefix}/number-preferences", [CreditNoteApiController::class, 'updateNumberPreferences']);
            Route::patch("{$cnPrefix}/{id}/status", [CreditNoteApiController::class, 'updateStatus']);
            Route::get("{$cnPrefix}/{id}/pdf", [CreditNoteApiController::class, 'downloadPdf']);
            Route::get("{$cnPrefix}/{id}/email-preview", [CreditNoteApiController::class, 'emailPreview']);
            Route::post("{$cnPrefix}/{id}/send-email", [CreditNoteApiController::class, 'sendEmail']);
            Route::apiResource($cnPrefix, CreditNoteApiController::class);
        }

        // Banking -> Bank & Credit Card Accounts (/api/admin/accounts/banking/accounts & /api/admin/accounts/bank-accounts)
        foreach (['banking/accounts', 'bank-accounts'] as $baPrefix) {
            Route::patch("{$baPrefix}/{account}/status", [BankAccountApiController::class, 'updateStatus']);
            Route::patch("{$baPrefix}/{account}/primary", [BankAccountApiController::class, 'setPrimary']);
            Route::apiResource($baPrefix, BankAccountApiController::class);
        }

        // Documents Module (/api/admin/accounts/documents/...)
        Route::get('documents/folders', [AccountsDocumentFolderApiController::class, 'index']);
        Route::post('documents/folders', [AccountsDocumentFolderApiController::class, 'store']);
        Route::match(['put', 'patch'], 'documents/folders/{id}', [AccountsDocumentFolderApiController::class, 'update']);
        Route::delete('documents/folders/{id}', [AccountsDocumentFolderApiController::class, 'destroy']);

        Route::get('documents/summary', [AccountsDocumentApiController::class, 'summary']);
        Route::post('documents/upload', [AccountsDocumentApiController::class, 'upload']);
        Route::post('documents/bulk-move', [AccountsDocumentApiController::class, 'bulkMove']);
        Route::post('documents/bulk-delete', [AccountsDocumentApiController::class, 'bulkDelete']);
        Route::get('documents', [AccountsDocumentApiController::class, 'index']);
        Route::get('documents/{id}', [AccountsDocumentApiController::class, 'show']);
        Route::get('documents/{id}/download', [AccountsDocumentApiController::class, 'download']);
        Route::match(['put', 'patch'], 'documents/{id}', [AccountsDocumentApiController::class, 'update']);
        Route::delete('documents/{id}', [AccountsDocumentApiController::class, 'destroy']);
        Route::post('documents/{id}/associate', [AccountsDocumentApiController::class, 'associate']);
        Route::delete('documents/{id}/associate', [AccountsDocumentApiController::class, 'unassociate']);
        Route::post('documents/{id}/convert', [AccountsDocumentApiController::class, 'convert']);
        Route::post('documents/{id}/add-to-bank', [AccountsDocumentApiController::class, 'addToBank']);

        // Accounts Dashboard (/api/admin/accounts/dashboard)
        Route::get('dashboard', [AccountsDashboardApiController::class, 'index']);
        Route::get('dashboard/export', [AccountsDashboardApiController::class, 'export']);

        // Business Overview -> Reports (/api/admin/accounts/reports/profit-and-loss)
        foreach (['reports/profit-and-loss', 'business-overview/profit-and-loss'] as $plPrefix) {
            Route::get("{$plPrefix}/form-options", [BusinessOverviewReportApiController::class, 'profitAndLossOptions']);
            Route::get("{$plPrefix}/export", [BusinessOverviewReportApiController::class, 'exportProfitAndLoss']);
            Route::get("{$plPrefix}/export/pdf", [BusinessOverviewReportApiController::class, 'exportProfitAndLossPdf']);
            Route::get("{$plPrefix}/export/excel", [BusinessOverviewReportApiController::class, 'exportProfitAndLossExcel']);
            Route::match(['get', 'post'], $plPrefix, [BusinessOverviewReportApiController::class, 'profitAndLoss']);
        }

        // Business Overview -> Additional Financial Reports (/api/admin/accounts/reports/*)
        foreach ([
            'profit-and-loss-schedule-iii' => 'ProfitAndLossScheduleIii',
            'horizontal-profit-and-loss'   => 'HorizontalProfitAndLoss',
            'cash-flow-statement'          => 'CashFlowStatement',
            'balance-sheet'                => 'BalanceSheet',
            'horizontal-balance-sheet'     => 'HorizontalBalanceSheet',
            'balance-sheet-schedule-iii'   => 'BalanceSheetScheduleIii',
            'business-performance-ratios'  => 'BusinessPerformanceRatios',
            'cash-flow-forecasting'        => 'CashFlowForecasting',
            'movement-of-equity'           => 'MovementOfEquity',
        ] as $slug => $actionBase) {
            $optionsMethod = lcfirst($actionBase) . 'Options';
            $runMethod     = lcfirst($actionBase);
            $exportMethod  = "export{$actionBase}";
            $pdfMethod     = "export{$actionBase}Pdf";
            $excelMethod   = "export{$actionBase}Excel";

            foreach (["reports/{$slug}", "business-overview/{$slug}"] as $repPrefix) {
                Route::get("{$repPrefix}/form-options", [BusinessOverviewReportApiController::class, $optionsMethod]);
                Route::get("{$repPrefix}/export", [BusinessOverviewReportApiController::class, $exportMethod]);
                Route::get("{$repPrefix}/export/pdf", [BusinessOverviewReportApiController::class, $pdfMethod]);
                Route::get("{$repPrefix}/export/excel", [BusinessOverviewReportApiController::class, $excelMethod]);
                Route::match(['get', 'post'], $repPrefix, [BusinessOverviewReportApiController::class, $runMethod]);
            }
        }

        // Accountant Reports (/api/admin/accounts/reports/*)
        Route::get('reports/accountant/form-options', [AccountantReportApiController::class, 'formOptions']);
        foreach ([
            'reports/account-type-summary'    => ['accountTypeSummary', 'exportAccountTypeSummary', 'exportAccountTypeSummaryPdf', 'exportAccountTypeSummaryExcel'],
            'reports/general-ledger'          => ['generalLedger', 'exportGeneralLedger', 'exportGeneralLedgerPdf', 'exportGeneralLedgerExcel'],
            'reports/detailed-general-ledger' => ['detailedGeneralLedger', 'exportDetailedGeneralLedger', 'exportDetailedGeneralLedgerPdf', 'exportDetailedGeneralLedgerExcel'],
            'reports/detailed-ledger'         => ['detailedGeneralLedger', 'exportDetailedGeneralLedger', 'exportDetailedGeneralLedgerPdf', 'exportDetailedGeneralLedgerExcel'],
            'reports/trial-balance'           => ['trialBalance', 'exportTrialBalance', 'exportTrialBalancePdf', 'exportTrialBalanceExcel'],
        ] as $repPrefix => [$run, $exp, $pdf, $excel]) {
            Route::get("{$repPrefix}/export", [AccountantReportApiController::class, $exp]);
            Route::get("{$repPrefix}/export/pdf", [AccountantReportApiController::class, $pdf]);
            Route::get("{$repPrefix}/export/excel", [AccountantReportApiController::class, $excel]);
            Route::match(['get', 'post'], $repPrefix, [AccountantReportApiController::class, $run]);
        }
         Route::get('reports/account-transactions/export', [AccountantReportApiController::class, 'exportAccountTransactions']);
        Route::get('reports/account-transactions/export/pdf', [AccountantReportApiController::class, 'exportAccountTransactionsPdf']);
        Route::get('reports/account-transactions/export/excel', [AccountantReportApiController::class, 'exportAccountTransactionsExcel']);
        Route::match(['get', 'post'], 'reports/account-transactions', [AccountantReportApiController::class, 'accountTransactions']);

        Route::get('reports/account-type-transactions/export', [AccountantReportApiController::class, 'exportAccountTypeTransactions']);
        Route::get('reports/account-type-transactions/export/pdf', [AccountantReportApiController::class, 'exportAccountTypeTransactionsPdf']);
        Route::get('reports/account-type-transactions/export/excel', [AccountantReportApiController::class, 'exportAccountTypeTransactionsExcel']);
        Route::match(['get', 'post'], 'reports/account-type-transactions', [AccountantReportApiController::class, 'accountTypeTransactions']);

        Route::get('reports/day-book/export', [AccountantReportApiController::class, 'exportDayBook']);
        Route::get('reports/day-book/export/pdf', [AccountantReportApiController::class, 'exportDayBookPdf']);
        Route::get('reports/day-book/export/excel', [AccountantReportApiController::class, 'exportDayBookExcel']);
        Route::match(['get', 'post'], 'reports/day-book', [AccountantReportApiController::class, 'dayBook']);

        Route::get('reports/journal-report/export', [AccountantReportApiController::class, 'exportJournalReport']);
        Route::get('reports/journal-report/export/pdf', [AccountantReportApiController::class, 'exportJournalReportPdf']);
        Route::get('reports/journal-report/export/excel', [AccountantReportApiController::class, 'exportJournalReportExcel']);
        Route::match(['get', 'post'], 'reports/journal-report', [AccountantReportApiController::class, 'journalReport']);

        $registerAccountsReportsHubRoutes();
    });
});

// Accounts Module also accessible at /api/accounts/... (direct prefix)
Route::group(['middleware' => 'auth:api', 'prefix' => 'accounts'], function () use ($registerAccountsReportsHubRoutes) {
    // Revenue Customers
    Route::get('revenue/customers/export', [AccountsCustomerApiController::class, 'export']);
    Route::get('revenue/customers/export/excel', [AccountsCustomerApiController::class, 'exportExcel']);
    Route::get('revenue/customers/export/pdf', [AccountsCustomerApiController::class, 'exportPdf']);
    Route::post('revenue/customers/import', [AccountsCustomerApiController::class, 'import']);
    Route::get('revenue/customers/form-options', [AccountsCustomerApiController::class, 'formOptions']);
    Route::apiResource('revenue/customers', AccountsCustomerApiController::class);
    Route::apiResource('revenue/customers.contact-persons', ContactPersonApiController::class);

    // Sales Customers alias
    Route::get('sales/customers/export', [AccountsCustomerApiController::class, 'export']);
    Route::get('sales/customers/export/excel', [AccountsCustomerApiController::class, 'exportExcel']);
    Route::get('sales/customers/export/pdf', [AccountsCustomerApiController::class, 'exportPdf']);
    Route::post('sales/customers/import', [AccountsCustomerApiController::class, 'import']);
    Route::get('sales/customers/form-options', [AccountsCustomerApiController::class, 'formOptions']);
    Route::apiResource('sales/customers', AccountsCustomerApiController::class);
    Route::apiResource('sales/customers.contact-persons', ContactPersonApiController::class);

    // Direct /customers alias
    Route::get('customers/export', [AccountsCustomerApiController::class, 'export']);
    Route::get('customers/export/excel', [AccountsCustomerApiController::class, 'exportExcel']);
    Route::get('customers/export/pdf', [AccountsCustomerApiController::class, 'exportPdf']);
    Route::post('customers/import', [AccountsCustomerApiController::class, 'import']);
    Route::get('customers/form-options', [AccountsCustomerApiController::class, 'formOptions']);
    Route::apiResource('customers', AccountsCustomerApiController::class);
    Route::apiResource('customers.contact-persons', ContactPersonApiController::class);

    // Vendors (/api/accounts/vendors & /api/accounts/purchases/vendors)
    foreach (['vendors', 'purchases/vendors'] as $vendorPrefix) {
        Route::get("{$vendorPrefix}/export", [VendorApiController::class, 'export']);
        Route::get("{$vendorPrefix}/export/excel", [VendorApiController::class, 'exportExcel']);
        Route::get("{$vendorPrefix}/export/pdf", [VendorApiController::class, 'exportPdf']);
        Route::get("{$vendorPrefix}/import/template", [VendorApiController::class, 'downloadTemplate']);
        Route::post("{$vendorPrefix}/import", [VendorApiController::class, 'import']);
        Route::get("{$vendorPrefix}/form-options", [VendorApiController::class, 'formOptions']);
        Route::apiResource($vendorPrefix, VendorApiController::class);
    }

    // Items (/api/accounts/items)
    Route::get('items/export', [ItemApiController::class, 'export']);
    Route::get('items/export/excel', [ItemApiController::class, 'exportExcel']);
    Route::get('items/export/pdf', [ItemApiController::class, 'exportPdf']);
    Route::post('items/import', [ItemApiController::class, 'import']);
    Route::get('items/form-options', [ItemApiController::class, 'formOptions']);
    Route::apiResource('items', ItemApiController::class);

    // Projects (/api/accounts/projects)
    Route::get('projects/export', [AccountsProjectApiController::class, 'export']);
    Route::get('projects/export/excel', [AccountsProjectApiController::class, 'exportExcel']);
    Route::get('projects/export/pdf', [AccountsProjectApiController::class, 'exportPdf']);
    Route::get('projects/form-options', [AccountsProjectApiController::class, 'formOptions']);
    Route::get('projects/preferences', [AccountsProjectApiController::class, 'getPreferences']);
    Route::put('projects/preferences', [AccountsProjectApiController::class, 'updatePreferences']);
    Route::get('projects/timer/active', [AccountsProjectApiController::class, 'activeTimer']);
    Route::post('projects/timer/start', [AccountsProjectApiController::class, 'startTimer']);
    Route::post('projects/timer/stop', [AccountsProjectApiController::class, 'stopTimer']);
    Route::delete('projects/timer/discard', [AccountsProjectApiController::class, 'discardTimer']);
    Route::delete('projects/time-logs/{timeLog}', [AccountsProjectApiController::class, 'destroyTimeLog']);
    Route::post('projects/{project}/time-logs', [AccountsProjectApiController::class, 'storeTimeLog']);
    Route::apiResource('projects', AccountsProjectApiController::class);

    // Timesheets (/api/accounts/timesheets)
    Route::get('timesheets/export', [TimesheetApiController::class, 'export']);
    Route::get('timesheets/export/excel', [TimesheetApiController::class, 'exportExcel']);
    Route::get('timesheets/export/pdf', [TimesheetApiController::class, 'exportPdf']);
    Route::get('timesheets/form-options', [TimesheetApiController::class, 'formOptions']);
    Route::post('timesheets/{timesheet}/comments', [TimesheetApiController::class, 'addComment']);
    Route::delete('timesheets/{timesheet}/comments/{comment}', [TimesheetApiController::class, 'deleteComment']);
    Route::apiResource('timesheets', TimesheetApiController::class);

    // Base Currency Adjustments
    Route::get('currency-adjustments/form-options', [CurrencyAdjustmentApiController::class, 'formOptions']);
    Route::apiResource('currency-adjustments', CurrencyAdjustmentApiController::class)->only(['index', 'store', 'destroy']);

    // Chart of Accounts (/api/accounts/chart-of-accounts)
    Route::get('chart-of-accounts/form-options', [ChartOfAccountApiController::class, 'formOptions']);
    Route::patch('chart-of-accounts/{chartOfAccount}/status', [ChartOfAccountApiController::class, 'updateStatus']);
    Route::apiResource('chart-of-accounts', ChartOfAccountApiController::class);

    // Manual Journals (/api/accounts/manual-journals)
    Route::get('manual-journals/form-options', [ManualJournalApiController::class, 'formOptions']);
    Route::get('manual-journals/number-settings', [ManualJournalApiController::class, 'getNumberSettings']);
    Route::put('manual-journals/number-settings', [ManualJournalApiController::class, 'updateNumberSettings']);
    Route::post('manual-journals/{manualJournal}/publish', [ManualJournalApiController::class, 'publish']);
    Route::post('manual-journals/{manualJournal}/unpublish', [ManualJournalApiController::class, 'unpublish']);
    Route::post('manual-journals/{manualJournal}/duplicate', [ManualJournalApiController::class, 'duplicate']);
    Route::post('manual-journals/{manualJournal}/reverse', [ManualJournalApiController::class, 'reverse']);
    Route::get('manual-journals/{manualJournal}/activity-logs', [ManualJournalApiController::class, 'activityLogs']);
    Route::post('manual-journals/{manualJournal}/attachments', [ManualJournalApiController::class, 'uploadAttachments']);
    Route::get('manual-journals/{manualJournal}/attachments/{attachment}/download', [ManualJournalApiController::class, 'downloadAttachment']);
    Route::delete('manual-journals/{manualJournal}/attachments/{attachment}', [ManualJournalApiController::class, 'deleteAttachment']);
    Route::apiResource('manual-journals', ManualJournalApiController::class);

    // Budgets (/api/accounts/budgets) - deleted now
    Route::get('budgets/form-options', [BudgetApiController::class, 'formOptions']);
    Route::post('budgets/{budget}/autofill', [BudgetApiController::class, 'autofill']);
    Route::post('budgets/{budget}/clone', [BudgetApiController::class, 'clone']);
    Route::get('budgets/{budget}/export', [BudgetApiController::class, 'export']);
    Route::apiResource('budgets', BudgetApiController::class);

    // Bulk Update (/api/accounts/bulk-update)
    Route::get('bulk-update/form-options', [BulkUpdateApiController::class, 'formOptions']);
    Route::post('bulk-update/filter', [BulkUpdateApiController::class, 'filter']);
    Route::post('bulk-update/execute', [BulkUpdateApiController::class, 'execute']);
    Route::get('bulk-update/history', [BulkUpdateApiController::class, 'history']);
    Route::get('bulk-update/history/{bulkUpdateLog}', [BulkUpdateApiController::class, 'showHistory']);

    // Transaction Locking (/api/accounts/transaction-locking)
    Route::get('transaction-locking', [TransactionLockingApiController::class, 'index']);
    Route::post('transaction-locking/lock', [TransactionLockingApiController::class, 'lock']);
    Route::put('transaction-locking/edit', [TransactionLockingApiController::class, 'edit']);
    Route::post('transaction-locking/unlock', [TransactionLockingApiController::class, 'unlock']);
    Route::post('transaction-locking/partial-unlock', [TransactionLockingApiController::class, 'partialUnlock']);
    Route::post('transaction-locking/cancel-partial-unlock', [TransactionLockingApiController::class, 'cancelPartialUnlock']);
    Route::put('transaction-locking/settings', [TransactionLockingApiController::class, 'updateSettings']);
    Route::post('transaction-locking/check', [TransactionLockingApiController::class, 'check']);
    Route::get('transaction-locking/history', [TransactionLockingApiController::class, 'history']);

    // Reports -> Payments Received (/api/accounts/reports/payments-received)
    Route::get('reports/payments-received/form-options', [PaymentReceivedReportApiController::class, 'formOptions']);
    foreach ([
        'reports/payments-received'   => ['index', 'export', 'exportPdf', 'exportExcel'],
        'reports/time-to-get-paid'    => ['timeToGetPaid', 'exportTimeToGetPaid', 'exportTimeToGetPaidPdf', 'exportTimeToGetPaidExcel'],
        'reports/credit-note-details' => ['creditNoteDetails', 'exportCreditNoteDetails', 'exportCreditNoteDetailsPdf', 'exportCreditNoteDetailsExcel'],
        'reports/refund-history'      => ['refundHistory', 'exportRefundHistory', 'exportRefundHistoryPdf', 'exportRefundHistoryExcel'],
    ] as $prPrefix => [$run, $exp, $pdf, $excel]) {
        Route::get("{$prPrefix}/export", [PaymentReceivedReportApiController::class, $exp]);
        Route::get("{$prPrefix}/export/pdf", [PaymentReceivedReportApiController::class, $pdf]);
        Route::get("{$prPrefix}/export/excel", [PaymentReceivedReportApiController::class, $excel]);
        Route::match(['get', 'post'], $prPrefix, [PaymentReceivedReportApiController::class, $run]);
    }

    // Reports -> Sales (/api/accounts/reports/sales-*)
    Route::get('reports/sales/form-options', [SalesReportApiController::class, 'formOptions']);
    foreach ([
        'reports/sales-by-customer'                        => ['salesByCustomer', 'exportSalesByCustomer', 'exportSalesByCustomerPdf', 'exportSalesByCustomerExcel'],
        'reports/sales-by-item'                            => ['salesByItem', 'exportSalesByItem', 'exportSalesByItemPdf', 'exportSalesByItemExcel'],
        'reports/sales-by-salesperson'                     => ['salesBySalesperson', 'exportSalesBySalesperson', 'exportSalesBySalespersonPdf', 'exportSalesBySalespersonExcel'],
        'reports/sales-summary'                            => ['salesSummary', 'exportSalesSummary', 'exportSalesSummaryPdf', 'exportSalesSummaryExcel'],
        'reports/sales-channel-integrations-sync-summary'  => ['salesChannelSyncSummary', 'exportSalesChannelSyncSummary', 'exportSalesChannelSyncSummaryPdf', 'exportSalesChannelSyncSummaryExcel'],
    ] as $salesPrefix => [$run, $exp, $pdf, $excel]) {
        Route::get("{$salesPrefix}/export", [SalesReportApiController::class, $exp]);
        Route::get("{$salesPrefix}/export/pdf", [SalesReportApiController::class, $pdf]);
        Route::get("{$salesPrefix}/export/excel", [SalesReportApiController::class, $excel]);
        Route::match(['get', 'post'], $salesPrefix, [SalesReportApiController::class, $run]);
    }

    // Reports -> Recurring Invoices (/api/accounts/reports/recurring-*)
    Route::get('reports/recurring-invoices/form-options', [RecurringInvoiceReportApiController::class, 'formOptions']);
    Route::get('reports/recurring-invoice-details/export', [RecurringInvoiceReportApiController::class, 'exportRecurringInvoiceDetails']);
    Route::get('reports/recurring-invoice-details/export/pdf', [RecurringInvoiceReportApiController::class, 'exportRecurringInvoiceDetailsPdf']);
    Route::get('reports/recurring-invoice-details/export/excel', [RecurringInvoiceReportApiController::class, 'exportRecurringInvoiceDetailsExcel']);
    Route::match(['get', 'post'], 'reports/recurring-invoice-details', [RecurringInvoiceReportApiController::class, 'recurringInvoiceDetails']);

    // Reports -> Payables (/api/accounts/reports/*)
    Route::get('reports/payables/form-options', [PayablesReportApiController::class, 'formOptions']);
    foreach ([
        'reports/vendor-balance-summary' => ['vendorBalanceSummary', 'exportVendorBalanceSummary', 'exportVendorBalanceSummaryPdf', 'exportVendorBalanceSummaryExcel'],
        'reports/ap-aging-summary'       => ['apAgingSummary', 'exportApAgingSummary', 'exportApAgingSummaryPdf', 'exportApAgingSummaryExcel'],
        'reports/ap-aging-details'       => ['apAgingDetails', 'exportApAgingDetails', 'exportApAgingDetailsPdf', 'exportApAgingDetailsExcel'],
        'reports/bill-details'           => ['billDetails', 'exportBillDetails', 'exportBillDetailsPdf', 'exportBillDetailsExcel'],
        'reports/vendor-credit-details'  => ['vendorCreditDetails', 'exportVendorCreditDetails', 'exportVendorCreditDetailsPdf', 'exportVendorCreditDetailsExcel'],
        'reports/payments-made'          => ['paymentsMade', 'exportPaymentsMade', 'exportPaymentsMadePdf', 'exportPaymentsMadeExcel'],
    ] as $payPrefix => [$run, $exp, $pdf, $excel]) {
        Route::get("{$payPrefix}/export", [PayablesReportApiController::class, $exp]);
        Route::get("{$payPrefix}/export/pdf", [PayablesReportApiController::class, $pdf]);
        Route::get("{$payPrefix}/export/excel", [PayablesReportApiController::class, $excel]);
        Route::match(['get', 'post'], $payPrefix, [PayablesReportApiController::class, $run]);
    }

    // Reports -> Purchases and Expenses (/api/accounts/reports/*)
    Route::get('reports/purchases-and-expenses/form-options', [PurchasesExpensesReportApiController::class, 'formOptions']);
    foreach ([
        'reports/purchases-by-vendor'  => ['purchasesByVendor', 'exportPurchasesByVendor', 'exportPurchasesByVendorPdf', 'exportPurchasesByVendorExcel'],
        'reports/purchases-by-item'    => ['purchasesByItem', 'exportPurchasesByItem', 'exportPurchasesByItemPdf', 'exportPurchasesByItemExcel'],
        'reports/expense-details'      => ['expenseDetails', 'exportExpenseDetails', 'exportExpenseDetailsPdf', 'exportExpenseDetailsExcel'],
        'reports/expenses-by-category' => ['expensesByCategory', 'exportExpensesByCategory', 'exportExpensesByCategoryPdf', 'exportExpensesByCategoryExcel'],
    ] as $pePrefix => [$run, $exp, $pdf, $excel]) {
        Route::get("{$pePrefix}/export", [PurchasesExpensesReportApiController::class, $exp]);
        Route::get("{$pePrefix}/export/pdf", [PurchasesExpensesReportApiController::class, $pdf]);
        Route::get("{$pePrefix}/export/excel", [PurchasesExpensesReportApiController::class, $excel]);
        Route::match(['get', 'post'], $pePrefix, [PurchasesExpensesReportApiController::class, $run]);
    }

    // Reports -> Taxes (/api/accounts/reports/*)
    Route::get('reports/taxes/form-options', [TaxReportApiController::class, 'formOptions']);
    foreach ([
        'reports/tds-summary'             => ['tdsSummary', 'exportTdsSummary', 'exportTdsSummaryPdf', 'exportTdsSummaryExcel'],
        'reports/tds-receivable-summary'  => ['tdsReceivableSummary', 'exportTdsReceivableSummary', 'exportTdsReceivableSummaryPdf', 'exportTdsReceivableSummaryExcel'],
        'reports/tcs-payable-summary'     => ['tcsPayableSummary', 'exportTcsPayableSummary', 'exportTcsPayableSummaryPdf', 'exportTcsPayableSummaryExcel'],
    ] as $taxPrefix => [$run, $exp, $pdf, $excel]) {
        Route::get("{$taxPrefix}/export", [TaxReportApiController::class, $exp]);
        Route::get("{$taxPrefix}/export/pdf", [TaxReportApiController::class, $pdf]);
        Route::get("{$taxPrefix}/export/excel", [TaxReportApiController::class, $excel]);
        Route::match(['get', 'post'], $taxPrefix, [TaxReportApiController::class, $run]);
    }

    // Reports -> Banking (/api/accounts/reports/*)
    Route::get('reports/banking/form-options', [BankingReportApiController::class, 'formOptions']);
    Route::get('reports/reconciliation-status/export', [BankingReportApiController::class, 'exportReconciliationStatus']);
    Route::get('reports/reconciliation-status/export/pdf', [BankingReportApiController::class, 'exportReconciliationStatusPdf']);
    Route::get('reports/reconciliation-status/export/excel', [BankingReportApiController::class, 'exportReconciliationStatusExcel']);
    Route::match(['get', 'post'], 'reports/reconciliation-status', [BankingReportApiController::class, 'reconciliationStatus']);

    // Reports -> Projects and Timesheet (/api/accounts/reports/*)
    Route::get('reports/projects-timesheet/form-options', [ProjectsTimesheetReportApiController::class, 'formOptions']);
    foreach ([
        'reports/timesheet-details'              => ['timesheetDetails', 'exportTimesheetDetails', 'exportTimesheetDetailsPdf', 'exportTimesheetDetailsExcel'],
        'reports/timesheet-profitability-summary'=> ['timesheetProfitabilitySummary', 'exportTimesheetProfitabilitySummary', 'exportTimesheetProfitabilitySummaryPdf', 'exportTimesheetProfitabilitySummaryExcel'],
        'reports/project-summary'                => ['projectSummary', 'exportProjectSummary', 'exportProjectSummaryPdf', 'exportProjectSummaryExcel'],
    ] as $ptPrefix => [$run, $exp, $pdf, $excel]) {
        Route::get("{$ptPrefix}/export", [ProjectsTimesheetReportApiController::class, $exp]);
        Route::get("{$ptPrefix}/export/pdf", [ProjectsTimesheetReportApiController::class, $pdf]);
        Route::get("{$ptPrefix}/export/excel", [ProjectsTimesheetReportApiController::class, $excel]);
        Route::match(['get', 'post'], $ptPrefix, [ProjectsTimesheetReportApiController::class, $run]);
    }

    // Reports -> Receivables & Order Details (/api/accounts/reports/*)
    Route::get('reports/receivables/form-options', [ReceivablesReportApiController::class, 'formOptions']);
    foreach ([
        'reports/ar-aging-summary'         => ['arAgingSummary', 'exportArAgingSummary', 'exportArAgingSummaryPdf', 'exportArAgingSummaryExcel'],
        'reports/ar-aging-details'         => ['arAgingDetails', 'exportArAgingDetails', 'exportArAgingDetailsPdf', 'exportArAgingDetailsExcel'],
        'reports/invoice-details'          => ['invoiceDetails', 'exportInvoiceDetails', 'exportInvoiceDetailsPdf', 'exportInvoiceDetailsExcel'],
        'reports/sales-order-details'      => ['salesOrderDetails', 'exportSalesOrderDetails', 'exportSalesOrderDetailsPdf', 'exportSalesOrderDetailsExcel'],
        'reports/delivery-challan-details' => ['deliveryChallanDetails', 'exportDeliveryChallanDetails', 'exportDeliveryChallanDetailsPdf', 'exportDeliveryChallanDetailsExcel'],
    ] as $recPrefix => [$run, $exp, $pdf, $excel]) {
        Route::get("{$recPrefix}/export", [ReceivablesReportApiController::class, $exp]);
        Route::get("{$recPrefix}/export/pdf", [ReceivablesReportApiController::class, $pdf]);
        Route::get("{$recPrefix}/export/excel", [ReceivablesReportApiController::class, $excel]);
        Route::match(['get', 'post'], $recPrefix, [ReceivablesReportApiController::class, $run]);
    }

    // Reports -> Retention (/api/accounts/reports/*)
    Route::get('reports/retention/form-options', [RetentionReportApiController::class, 'formOptions']);
    Route::get('reports/renewal-failures/export', [RetentionReportApiController::class, 'exportRenewalFailures']);
    Route::get('reports/renewal-failures/export/pdf', [RetentionReportApiController::class, 'exportRenewalFailuresPdf']);
    Route::get('reports/renewal-failures/export/excel', [RetentionReportApiController::class, 'exportRenewalFailuresExcel']);
    Route::match(['get', 'post'], 'reports/renewal-failures', [RetentionReportApiController::class, 'renewalFailures']);
    Route::patch('reports/renewal-failures/{id}/resolve', [RetentionReportApiController::class, 'resolveFailure']);

        // Reports -> Receivables (Extended) (/api/accounts/reports/receivables-extended)
    Route::get('reports/receivables-extended/form-options', [ReceivableReportApiController::class, 'formOptions']);
    Route::get('reports/quote-details/export', [ReceivableReportApiController::class, 'exportQuoteDetails']);
    Route::get('reports/quote-details', [ReceivableReportApiController::class, 'quoteDetails']);
    Route::get('reports/quote-item-details/export', [ReceivableReportApiController::class, 'exportQuoteItemDetails']);
    Route::get('reports/quote-item-details', [ReceivableReportApiController::class, 'quoteItemDetails']);
    Route::get('reports/customer-balance-summary/export', [ReceivableReportApiController::class, 'exportCustomerBalanceSummary']);
    Route::get('reports/customer-balance-summary', [ReceivableReportApiController::class, 'customerBalanceSummary']);
    Route::get('reports/receivable-summary/export', [ReceivableReportApiController::class, 'exportReceivableSummary']);
    Route::get('reports/receivable-summary', [ReceivableReportApiController::class, 'receivableSummary']);
    Route::get('reports/receivable-details/export', [ReceivableReportApiController::class, 'exportReceivableDetails']);
    Route::get('reports/receivable-details', [ReceivableReportApiController::class, 'receivableDetails']);

    // Reports -> Payables (Extended) (/api/accounts/reports/payables-extended)
    Route::get('reports/payables-extended/form-options', [PayableReportApiController::class, 'formOptions']);
    Route::get('reports/payables/refund-history/export', [PayableReportApiController::class, 'exportRefundHistory']);
    Route::get('reports/payables/refund-history', [PayableReportApiController::class, 'refundHistory']);
    Route::get('reports/purchase-order-details/export', [PayableReportApiController::class, 'exportPurchaseOrderDetails']);
    Route::get('reports/purchase-order-details', [PayableReportApiController::class, 'purchaseOrderDetails']);
    Route::get('reports/purchase-orders-by-vendor/export', [PayableReportApiController::class, 'exportPurchaseOrdersByVendor']);
    Route::get('reports/purchase-orders-by-vendor', [PayableReportApiController::class, 'purchaseOrdersByVendor']);
    Route::get('reports/purchase-order-by-item/export', [PayableReportApiController::class, 'exportPurchaseOrderByItem']);
    Route::get('reports/purchase-order-by-item', [PayableReportApiController::class, 'purchaseOrderByItem']);
    Route::get('reports/payable-summary/export', [PayableReportApiController::class, 'exportPayableSummary']);
    Route::get('reports/payable-summary', [PayableReportApiController::class, 'payableSummary']);
    Route::get('reports/payable-details/export', [PayableReportApiController::class, 'exportPayableDetails']);
    Route::get('reports/payable-details', [PayableReportApiController::class, 'payableDetails']);

     // Reports -> Purchases and Expenses (/api/accounts/reports/purchases-expenses)
    Route::get('reports/purchases-expenses/form-options', [PurchaseExpenseReportApiController::class, 'formOptions']);
    Route::get('reports/expenses-by-customer/export', [PurchaseExpenseReportApiController::class, 'exportExpensesByCustomer']);
    Route::get('reports/expenses-by-customer', [PurchaseExpenseReportApiController::class, 'expensesByCustomer']);
    Route::get('reports/expenses-by-project/export', [PurchaseExpenseReportApiController::class, 'exportExpensesByProject']);
    Route::get('reports/expenses-by-project', [PurchaseExpenseReportApiController::class, 'expensesByProject']);
    Route::get('reports/expenses-by-employee/export', [PurchaseExpenseReportApiController::class, 'exportExpensesByEmployee']);
    Route::get('reports/expenses-by-employee', [PurchaseExpenseReportApiController::class, 'expensesByEmployee']);
    Route::get('reports/billable-expense-details/export', [PurchaseExpenseReportApiController::class, 'exportBillableExpenseDetails']);
    Route::get('reports/billable-expense-details', [PurchaseExpenseReportApiController::class, 'billableExpenseDetails']);

    // Reports -> Projects and Timesheet (Extended) (/api/accounts/reports/projects-timesheet-extended)
    Route::get('reports/projects-timesheet-extended/form-options', [ProjectTimesheetReportApiController::class, 'formOptions']);
    Route::get('reports/project-details/export', [ProjectTimesheetReportApiController::class, 'exportProjectDetails']);
    Route::get('reports/project-details', [ProjectTimesheetReportApiController::class, 'projectDetails']);
    Route::get('reports/projects-cost-summary/export', [ProjectTimesheetReportApiController::class, 'exportProjectsCostSummary']);
    Route::get('reports/projects-cost-summary', [ProjectTimesheetReportApiController::class, 'projectsCostSummary']);
    Route::get('reports/projects-revenue-summary/export', [ProjectTimesheetReportApiController::class, 'exportProjectsRevenueSummary']);
    Route::get('reports/projects-revenue-summary', [ProjectTimesheetReportApiController::class, 'projectsRevenueSummary']);
    Route::get('reports/projects-performance-summary/export', [ProjectTimesheetReportApiController::class, 'exportProjectsPerformanceSummary']);
    Route::get('reports/projects-performance-summary', [ProjectTimesheetReportApiController::class, 'projectsPerformanceSummary']);

    // Reports -> Budgets (/api/accounts/reports/budgets)
    Route::get('reports/budgets/form-options', [BudgetReportApiController::class, 'formOptions']);
    Route::get('reports/budget-vs-actuals/export', [BudgetReportApiController::class, 'exportBudgetVsActuals']);
    Route::get('reports/budget-vs-actuals', [BudgetReportApiController::class, 'budgetVsActuals']);

    // Reports -> Currency (/api/accounts/reports/currency)
    Route::get('reports/currency/form-options', [CurrencyReportApiController::class, 'formOptions']);
    Route::get('reports/realized-gain-or-loss/export', [CurrencyReportApiController::class, 'exportRealizedGainOrLoss']);
    Route::get('reports/realized-gain-or-loss', [CurrencyReportApiController::class, 'realizedGainOrLoss']);
    Route::get('reports/unrealized-gain-or-loss/export', [CurrencyReportApiController::class, 'exportUnrealizedGainOrLoss']);
    Route::get('reports/unrealized-gain-or-loss', [CurrencyReportApiController::class, 'unrealizedGainOrLoss']);

    // Reports -> Activity (/api/accounts/reports/activity)
    Route::get('reports/activity/form-options', [ActivityReportApiController::class, 'formOptions']);
    Route::get('reports/system-mails/export', [ActivityReportApiController::class, 'exportSystemMails']);
    Route::get('reports/system-mails', [ActivityReportApiController::class, 'systemMails']);
    Route::get('reports/activity-logs/export', [ActivityReportApiController::class, 'exportActivityLogs']);
    Route::get('reports/activity-logs', [ActivityReportApiController::class, 'activityLogs']);
    Route::get('reports/exception-report/export', [ActivityReportApiController::class, 'exportExceptionReport']);
    Route::get('reports/exception-report', [ActivityReportApiController::class, 'exceptionReport']);
    Route::get('reports/portal-activities/export', [ActivityReportApiController::class, 'exportPortalActivities']);
    Route::get('reports/portal-activities', [ActivityReportApiController::class, 'portalActivities']);
    Route::get('reports/customer-reviews/export', [ActivityReportApiController::class, 'exportCustomerReviews']);
    Route::get('reports/customer-reviews', [ActivityReportApiController::class, 'customerReviews']);
    Route::get('reports/api-usage/export', [ActivityReportApiController::class, 'exportApiUsage']);
    Route::get('reports/api-usage', [ActivityReportApiController::class, 'apiUsage']);

    // Reports -> Automation (/api/accounts/reports/automation)
    Route::get('reports/automation/form-options', [AutomationReportApiController::class, 'formOptions']);
    Route::get('reports/scheduled-date-workflow-rules/export', [AutomationReportApiController::class, 'exportScheduledDateWorkflowRules']);
    Route::get('reports/scheduled-date-workflow-rules', [AutomationReportApiController::class, 'scheduledDateWorkflowRules']);
    Route::get('reports/scheduled-time-workflow-actions/export', [AutomationReportApiController::class, 'exportScheduledTimeWorkflowActions']);
    Route::get('reports/scheduled-time-workflow-actions', [AutomationReportApiController::class, 'scheduledTimeWorkflowActions']);
    Route::get('reports/workflow-execution-logs/export', [AutomationReportApiController::class, 'exportWorkflowExecutionLogs']);
    Route::get('reports/workflow-execution-logs', [AutomationReportApiController::class, 'workflowExecutionLogs']);

    // Delivery Challans (/api/accounts/delivery-challans)
    Route::get('delivery-challans/customers', [DeliveryChallanApiController::class, 'customers']);
    Route::get('delivery-challans/export', [DeliveryChallanApiController::class, 'export']);
    Route::get('delivery-challans/export/excel', [DeliveryChallanApiController::class, 'exportExcel']);
    Route::get('delivery-challans/export/pdf', [DeliveryChallanApiController::class, 'exportPdf']);
    Route::post('delivery-challans/import', [DeliveryChallanApiController::class, 'import']);
    Route::get('delivery-challans/form-options', [DeliveryChallanApiController::class, 'formOptions']);
    Route::apiResource('delivery-challans', DeliveryChallanApiController::class);

    // Payments Received (/api/accounts/payments-received and /api/accounts/payment-receipts)
    Route::get('payments-received/customers', [PaymentReceiptApiController::class, 'customers']);
    Route::get('payments-received/export', [PaymentReceiptApiController::class, 'export']);
    Route::get('payments-received/export/excel', [PaymentReceiptApiController::class, 'exportExcel']);
    Route::get('payments-received/export/pdf', [PaymentReceiptApiController::class, 'exportPdf']);
    Route::post('payments-received/import', [PaymentReceiptApiController::class, 'import']);
    Route::get('payments-received/form-options', [PaymentReceiptApiController::class, 'formOptions']);
    Route::apiResource('payments-received', PaymentReceiptApiController::class);
    Route::apiResource('payment-receipts', PaymentReceiptApiController::class);
    // Sales -> Invoices (/api/accounts/sales/invoices)
    Route::get('sales/invoices/export', [InvoiceApiController::class, 'export']);
    Route::get('sales/invoices/export/excel', [InvoiceApiController::class, 'exportExcel']);
    Route::get('sales/invoices/export/pdf', [InvoiceApiController::class, 'exportPdf']);
    Route::post('sales/invoices/import', [InvoiceApiController::class, 'import']);
    Route::get('sales/invoices/form-options', [InvoiceApiController::class, 'formOptions']);
    Route::get('sales/invoices/number-settings', [InvoiceApiController::class, 'getNumberSettings']);
    Route::put('sales/invoices/number-settings', [InvoiceApiController::class, 'updateNumberSettings']);
    Route::patch('sales/invoices/{invoice}/status', [InvoiceApiController::class, 'updateStatus']);
    Route::get('sales/invoices/{invoice}/pdf', [InvoiceApiController::class, 'downloadPdf']);
    Route::post('sales/invoices/{invoice}/send-email', [InvoiceApiController::class, 'sendEmail']);
    Route::get('sales/invoices/{invoice}/payments', [InvoiceApiController::class, 'payments']);
    Route::post('sales/invoices/{invoice}/record-payment', [InvoiceApiController::class, 'recordPayment']);
    Route::delete('sales/invoices/{invoice}/attachments/{attachment}', [InvoiceApiController::class, 'deleteAttachment']);
    Route::apiResource('sales/invoices', InvoiceApiController::class);

    // Sales -> Recurring Invoices (/api/accounts/sales/recurring)
    Route::get('sales/recurring/export', [RecurringInvoiceApiController::class, 'export']);
    Route::get('sales/recurring/export/excel', [RecurringInvoiceApiController::class, 'exportExcel']);
    Route::get('sales/recurring/export/pdf', [RecurringInvoiceApiController::class, 'exportPdf']);
    Route::post('sales/recurring/import', [RecurringInvoiceApiController::class, 'import']);
    Route::get('sales/recurring/form-options', [RecurringInvoiceApiController::class, 'formOptions']);
    Route::patch('sales/recurring/{recurring}/status', [RecurringInvoiceApiController::class, 'updateStatus']);
    Route::post('sales/recurring/{recurring}/generate-invoice', [RecurringInvoiceApiController::class, 'generateInvoice']);
    Route::apiResource('sales/recurring', RecurringInvoiceApiController::class);

    // Purchases -> Purchase Orders (/api/accounts/purchases/purchase-orders & /api/accounts/purchase-orders)
    foreach (['purchases/purchase-orders', 'purchase-orders'] as $poPrefix) {
        Route::get("{$poPrefix}/export", [PurchaseOrderApiController::class, 'export']);
        Route::get("{$poPrefix}/export/excel", [PurchaseOrderApiController::class, 'exportExcel']);
        Route::get("{$poPrefix}/export/pdf", [PurchaseOrderApiController::class, 'exportPdf']);
        Route::get("{$poPrefix}/import/template", [PurchaseOrderApiController::class, 'downloadTemplate']);
        Route::post("{$poPrefix}/import", [PurchaseOrderApiController::class, 'import']);
        Route::get("{$poPrefix}/form-options", [PurchaseOrderApiController::class, 'formOptions']);
        Route::get("{$poPrefix}/number-settings", [PurchaseOrderApiController::class, 'getNumberSettings']);
        Route::put("{$poPrefix}/number-settings", [PurchaseOrderApiController::class, 'updateNumberSettings']);
        Route::patch("{$poPrefix}/{purchase_order}/status", [PurchaseOrderApiController::class, 'updateStatus']);
        Route::post("{$poPrefix}/{purchase_order}/convert-to-bill", [PurchaseOrderApiController::class, 'convertToBill']);
        Route::get("{$poPrefix}/{purchase_order}/pdf", [PurchaseOrderApiController::class, 'downloadPdf']);
        Route::get("{$poPrefix}/{purchase_order}/email-preview", [PurchaseOrderApiController::class, 'emailPreview']);
        Route::post("{$poPrefix}/{purchase_order}/send-email", [PurchaseOrderApiController::class, 'sendEmail']);
        Route::post("{$poPrefix}/{purchase_order}/send", [PurchaseOrderApiController::class, 'sendEmail']);
        Route::get("{$poPrefix}/{purchase_order}/share", [PurchaseOrderApiController::class, 'shareLink']);
        Route::post("{$poPrefix}/{purchase_order}/share", [PurchaseOrderApiController::class, 'shareLink']);
        Route::post("{$poPrefix}/{purchase_order}/share-link", [PurchaseOrderApiController::class, 'shareLink']);
        Route::delete("{$poPrefix}/{purchase_order}/share", [PurchaseOrderApiController::class, 'revokeShareLink']);
        Route::post("{$poPrefix}/{purchase_order}/attachments", [PurchaseOrderApiController::class, 'uploadAttachments']);
        Route::delete("{$poPrefix}/{purchase_order}/attachments/{attachment}", [PurchaseOrderApiController::class, 'deleteAttachment']);
        Route::apiResource($poPrefix, PurchaseOrderApiController::class);
    }

    // Purchases -> Bills (/api/accounts/purchases/bills & /api/accounts/bills)
    foreach (['purchases/bills', 'bills'] as $billPrefix) {
        Route::get("{$billPrefix}/export", [BillApiController::class, 'export']);
        Route::get("{$billPrefix}/export/excel", [BillApiController::class, 'exportExcel']);
        Route::get("{$billPrefix}/export/pdf", [BillApiController::class, 'exportPdf']);
        Route::get("{$billPrefix}/import/template", [BillApiController::class, 'downloadTemplate']);
        Route::post("{$billPrefix}/import", [BillApiController::class, 'import']);
        Route::get("{$billPrefix}/form-options", [BillApiController::class, 'formOptions']);
        Route::get("{$billPrefix}/number-settings", [BillApiController::class, 'getNumberSettings']);
        Route::put("{$billPrefix}/number-settings", [BillApiController::class, 'updateNumberSettings']);
        Route::patch("{$billPrefix}/{bill}/status", [BillApiController::class, 'updateStatus']);
        Route::get("{$billPrefix}/{bill}/pdf", [BillApiController::class, 'downloadPdf']);
        Route::get("{$billPrefix}/{bill}/payments", [BillApiController::class, 'payments']);
        Route::post("{$billPrefix}/{bill}/record-payment", [BillApiController::class, 'recordPayment']);
        Route::delete("{$billPrefix}/{bill}/attachments/{attachment}", [BillApiController::class, 'deleteAttachment']);
        Route::apiResource($billPrefix, BillApiController::class);
    }

    // Purchases -> Recurring Bills (/api/accounts/purchases/recurring-bills & /api/accounts/recurring-bills)
    foreach (['purchases/recurring-bills', 'recurring-bills'] as $rbPrefix) {
        Route::get("{$rbPrefix}/export", [RecurringBillApiController::class, 'export']);
        Route::get("{$rbPrefix}/export/excel", [RecurringBillApiController::class, 'exportExcel']);
        Route::get("{$rbPrefix}/export/pdf", [RecurringBillApiController::class, 'exportPdf']);
        Route::post("{$rbPrefix}/import", [RecurringBillApiController::class, 'import']);
        Route::get("{$rbPrefix}/form-options", [RecurringBillApiController::class, 'formOptions']);
        Route::patch("{$rbPrefix}/{recurring_bill}/status", [RecurringBillApiController::class, 'updateStatus']);
        Route::post("{$rbPrefix}/{recurring_bill}/generate-bill", [RecurringBillApiController::class, 'generateBill']);
        Route::apiResource($rbPrefix, RecurringBillApiController::class);
    }

    // Purchases / Spend -> Payments Made (/api/accounts/purchases/payments-made, /payments-made, /spend/payments)
    foreach (['purchases/payments-made', 'payments-made', 'spend/payments'] as $pmPrefix) {
        Route::get("{$pmPrefix}/export", [PaymentMadeApiController::class, 'export']);
        Route::get("{$pmPrefix}/export/excel", [PaymentMadeApiController::class, 'exportExcel']);
        Route::get("{$pmPrefix}/export/pdf", [PaymentMadeApiController::class, 'exportPdf']);
        Route::get("{$pmPrefix}/import/template", [PaymentMadeApiController::class, 'downloadTemplate']);
        Route::post("{$pmPrefix}/import", [PaymentMadeApiController::class, 'import']);
        Route::get("{$pmPrefix}/form-options", [PaymentMadeApiController::class, 'formOptions']);
        Route::get("{$pmPrefix}/vendors/{vendor}/unpaid-bills", [PaymentMadeApiController::class, 'vendorUnpaidBills']);
        Route::get("{$pmPrefix}/number-settings", [PaymentMadeApiController::class, 'getNumberSettings']);
        Route::put("{$pmPrefix}/number-settings", [PaymentMadeApiController::class, 'updateNumberSettings']);
        Route::post("{$pmPrefix}/{payment}/mark-as-paid", [PaymentMadeApiController::class, 'markAsPaid']);
        Route::patch("{$pmPrefix}/{payment}/status", [PaymentMadeApiController::class, 'updateStatus']);
        Route::get("{$pmPrefix}/{payment}/pdf", [PaymentMadeApiController::class, 'downloadPdf']);
        Route::delete("{$pmPrefix}/{payment}/attachments/{attachment}", [PaymentMadeApiController::class, 'deleteAttachment']);
        Route::apiResource($pmPrefix, PaymentMadeApiController::class);
    }

    // Purchases -> Vendor Credits (/api/accounts/purchases/vendor-credits & /api/accounts/vendor-credits)
    foreach (['purchases/vendor-credits', 'vendor-credits'] as $vcPrefix) {
        Route::get("{$vcPrefix}/export", [VendorCreditApiController::class, 'export']);
        Route::get("{$vcPrefix}/export/excel", [VendorCreditApiController::class, 'exportExcel']);
        Route::get("{$vcPrefix}/export/pdf", [VendorCreditApiController::class, 'exportPdf']);
        Route::get("{$vcPrefix}/import/template", [VendorCreditApiController::class, 'downloadTemplate']);
        Route::post("{$vcPrefix}/import", [VendorCreditApiController::class, 'import']);
        Route::get("{$vcPrefix}/form-options", [VendorCreditApiController::class, 'formOptions']);
        Route::get("{$vcPrefix}/vendors/{vendor}/unpaid-bills", [VendorCreditApiController::class, 'vendorUnpaidBills']);
        Route::get("{$vcPrefix}/number-settings", [VendorCreditApiController::class, 'getNumberSettings']);
        Route::put("{$vcPrefix}/number-settings", [VendorCreditApiController::class, 'updateNumberSettings']);
        Route::patch("{$vcPrefix}/{vendorCredit}/status", [VendorCreditApiController::class, 'updateStatus']);
        Route::get("{$vcPrefix}/{vendorCredit}/pdf", [VendorCreditApiController::class, 'downloadPdf']);
        Route::get("{$vcPrefix}/{vendorCredit}/applied-bills", [VendorCreditApiController::class, 'appliedBills']);
        Route::post("{$vcPrefix}/{vendorCredit}/apply-to-bills", [VendorCreditApiController::class, 'applyToBills']);
        Route::delete("{$vcPrefix}/{vendorCredit}/applied-bills/{appliedBill}", [VendorCreditApiController::class, 'unapplyBill']);
        Route::delete("{$vcPrefix}/{vendorCredit}/attachments/{attachment}", [VendorCreditApiController::class, 'deleteAttachment']);
        Route::apiResource($vcPrefix, VendorCreditApiController::class);
    }
    // Purchases -> Expenses (/api/accounts/purchases/expenses & /api/accounts/expenses)
    foreach (['purchases/expenses', 'expenses'] as $expPrefix) {
        Route::get("{$expPrefix}/export", [ExpenseApiController::class, 'export']);
        Route::get("{$expPrefix}/export/excel", [ExpenseApiController::class, 'exportExcel']);
        Route::get("{$expPrefix}/export/pdf", [ExpenseApiController::class, 'exportPdf']);
        Route::get("{$expPrefix}/import/template", [ExpenseApiController::class, 'downloadTemplate']);
        Route::post("{$expPrefix}/import", [ExpenseApiController::class, 'import']);
        Route::get("{$expPrefix}/form-options", [ExpenseApiController::class, 'formOptions']);
        Route::post("{$expPrefix}/bulk", [ExpenseApiController::class, 'bulkStore']);
        Route::get("{$expPrefix}/{expense}/pdf", [ExpenseApiController::class, 'downloadPdf']);
        Route::post("{$expPrefix}/{expense}/make-recurring", [ExpenseApiController::class, 'makeRecurring']);
        Route::post("{$expPrefix}/{expense}/attachments", [ExpenseApiController::class, 'uploadAttachments']);
        Route::delete("{$expPrefix}/{expense}/attachments/{attachment}", [ExpenseApiController::class, 'deleteAttachment']);
        Route::apiResource($expPrefix, ExpenseApiController::class);
    }

    // Purchases -> Recurring Expenses (/api/accounts/purchases/recurring-expenses & /api/accounts/recurring-expenses)
    foreach (['purchases/recurring-expenses', 'recurring-expenses'] as $rePrefix) {
        Route::get("{$rePrefix}/export", [RecurringExpenseApiController::class, 'export']);
        Route::get("{$rePrefix}/export/excel", [RecurringExpenseApiController::class, 'exportExcel']);
        Route::get("{$rePrefix}/export/pdf", [RecurringExpenseApiController::class, 'exportPdf']);
        Route::get("{$rePrefix}/import/template", [RecurringExpenseApiController::class, 'downloadTemplate']);
        Route::post("{$rePrefix}/import", [RecurringExpenseApiController::class, 'import']);
        Route::get("{$rePrefix}/form-options", [RecurringExpenseApiController::class, 'formOptions']);
        Route::patch("{$rePrefix}/{recurring_expense}/status", [RecurringExpenseApiController::class, 'updateStatus']);
        Route::post("{$rePrefix}/{recurring_expense}/generate-expense", [RecurringExpenseApiController::class, 'generateExpense']);
        Route::apiResource($rePrefix, RecurringExpenseApiController::class);
    }
    // Quotes (/api/accounts/revenue/quotes & /api/accounts/quotes)
    foreach (['revenue/quotes', 'quotes'] as $quotePrefix) {
        Route::get("{$quotePrefix}/export", [QuoteApiController::class, 'export']);
        Route::get("{$quotePrefix}/export/excel", [QuoteApiController::class, 'exportExcel']);
        Route::get("{$quotePrefix}/export/pdf", [QuoteApiController::class, 'exportPdf']);
        Route::post("{$quotePrefix}/import", [QuoteApiController::class, 'import']);
        Route::get("{$quotePrefix}/form-options", [QuoteApiController::class, 'formOptions']);
        Route::get("{$quotePrefix}/customer-details/{customerId}", [QuoteApiController::class, 'customerDetails']);
        Route::get("{$quotePrefix}/number-preferences", [QuoteApiController::class, 'numberPreferences']);
        Route::put("{$quotePrefix}/number-preferences", [QuoteApiController::class, 'updateNumberPreferences']);
        Route::patch("{$quotePrefix}/{id}/status", [QuoteApiController::class, 'updateStatus']);
        Route::get("{$quotePrefix}/{id}/pdf", [QuoteApiController::class, 'downloadPdf']);
        Route::post("{$quotePrefix}/{id}/convert-to-sales-order", [QuoteApiController::class, 'convertToSalesOrder']);
        Route::post("{$quotePrefix}/{id}/convert-to-invoice", [QuoteApiController::class, 'convertToInvoice']);
        Route::get("{$quotePrefix}/{id}/email-preview", [QuoteApiController::class, 'emailPreview']);
        Route::post("{$quotePrefix}/{id}/send-email", [QuoteApiController::class, 'sendEmail']);
        Route::apiResource($quotePrefix, QuoteApiController::class);
    }

    // Sales Orders (/api/accounts/revenue/sales-orders & /api/accounts/sales-orders)
    foreach (['revenue/sales-orders', 'sales-orders'] as $soPrefix) {
        Route::get("{$soPrefix}/export", [SalesOrderApiController::class, 'export']);
        Route::get("{$soPrefix}/export/excel", [SalesOrderApiController::class, 'exportExcel']);
        Route::get("{$soPrefix}/export/pdf", [SalesOrderApiController::class, 'exportPdf']);
        Route::post("{$soPrefix}/import", [SalesOrderApiController::class, 'import']);
        Route::get("{$soPrefix}/form-options", [SalesOrderApiController::class, 'formOptions']);
        Route::get("{$soPrefix}/customer-details/{customerId}", [SalesOrderApiController::class, 'customerDetails']);
        Route::get("{$soPrefix}/number-preferences", [SalesOrderApiController::class, 'numberPreferences']);
        Route::put("{$soPrefix}/number-preferences", [SalesOrderApiController::class, 'updateNumberPreferences']);
        Route::patch("{$soPrefix}/{id}/status", [SalesOrderApiController::class, 'updateStatus']);
        Route::post("{$soPrefix}/{id}/attachments", [SalesOrderApiController::class, 'uploadAttachments']);
        Route::delete("{$soPrefix}/{id}/attachments/{attachmentId}", [SalesOrderApiController::class, 'deleteAttachment']);
        Route::get("{$soPrefix}/{id}/attachments/{attachmentId}/download", [SalesOrderApiController::class, 'downloadAttachment']);
        Route::get("{$soPrefix}/{id}/pdf", [SalesOrderApiController::class, 'downloadPdf']);
        Route::apiResource($soPrefix, SalesOrderApiController::class);
    }

    // Credit Notes (/api/accounts/revenue/credit-notes & /api/accounts/credit-notes)
    foreach (['revenue/credit-notes', 'credit-notes'] as $cnPrefix) {
        Route::get("{$cnPrefix}/export", [CreditNoteApiController::class, 'export']);
        Route::get("{$cnPrefix}/export/excel", [CreditNoteApiController::class, 'exportExcel']);
        Route::get("{$cnPrefix}/export/pdf", [CreditNoteApiController::class, 'exportPdf']);
        Route::post("{$cnPrefix}/import", [CreditNoteApiController::class, 'import']);
        Route::get("{$cnPrefix}/form-options", [CreditNoteApiController::class, 'formOptions']);
        Route::get("{$cnPrefix}/customer-details/{customerId}", [CreditNoteApiController::class, 'customerDetails']);
        Route::get("{$cnPrefix}/number-preferences", [CreditNoteApiController::class, 'numberPreferences']);
        Route::put("{$cnPrefix}/number-preferences", [CreditNoteApiController::class, 'updateNumberPreferences']);
        Route::patch("{$cnPrefix}/{id}/status", [CreditNoteApiController::class, 'updateStatus']);
        Route::get("{$cnPrefix}/{id}/pdf", [CreditNoteApiController::class, 'downloadPdf']);
        Route::get("{$cnPrefix}/{id}/email-preview", [CreditNoteApiController::class, 'emailPreview']);
        Route::post("{$cnPrefix}/{id}/send-email", [CreditNoteApiController::class, 'sendEmail']);
        Route::apiResource($cnPrefix, CreditNoteApiController::class);
        }

    // Banking -> Bank & Credit Card Accounts (/api/accounts/banking/accounts & /api/accounts/bank-accounts)
    foreach (['banking/accounts', 'bank-accounts'] as $baPrefix) {
        Route::patch("{$baPrefix}/{account}/status", [BankAccountApiController::class, 'updateStatus']);
        Route::patch("{$baPrefix}/{account}/primary", [BankAccountApiController::class, 'setPrimary']);
        Route::apiResource($baPrefix, BankAccountApiController::class);
    }

    // Documents Module (/api/accounts/documents/...)
    Route::get('documents/folders', [AccountsDocumentFolderApiController::class, 'index']);
    Route::post('documents/folders', [AccountsDocumentFolderApiController::class, 'store']);
    Route::match(['put', 'patch'], 'documents/folders/{id}', [AccountsDocumentFolderApiController::class, 'update']);
    Route::delete('documents/folders/{id}', [AccountsDocumentFolderApiController::class, 'destroy']);

    Route::get('documents/summary', [AccountsDocumentApiController::class, 'summary']);
    Route::post('documents/upload', [AccountsDocumentApiController::class, 'upload']);
    Route::post('documents/bulk-move', [AccountsDocumentApiController::class, 'bulkMove']);
    Route::post('documents/bulk-delete', [AccountsDocumentApiController::class, 'bulkDelete']);
    Route::get('documents', [AccountsDocumentApiController::class, 'index']);
    Route::get('documents/{id}', [AccountsDocumentApiController::class, 'show']);
    Route::get('documents/{id}/download', [AccountsDocumentApiController::class, 'download']);
    Route::match(['put', 'patch'], 'documents/{id}', [AccountsDocumentApiController::class, 'update']);
    Route::delete('documents/{id}', [AccountsDocumentApiController::class, 'destroy']);
    Route::post('documents/{id}/associate', [AccountsDocumentApiController::class, 'associate']);
    Route::delete('documents/{id}/associate', [AccountsDocumentApiController::class, 'unassociate']);
    Route::post('documents/{id}/convert', [AccountsDocumentApiController::class, 'convert']);
    Route::post('documents/{id}/add-to-bank', [AccountsDocumentApiController::class, 'addToBank']);

    // Accounts Dashboard (/api/accounts/dashboard)
    Route::get('dashboard', [AccountsDashboardApiController::class, 'index']);
    Route::get('dashboard/export', [AccountsDashboardApiController::class, 'export']);

    // Business Overview -> Reports (/api/accounts/reports/profit-and-loss)
    foreach (['reports/profit-and-loss', 'business-overview/profit-and-loss'] as $plPrefix) {
        Route::get("{$plPrefix}/form-options", [BusinessOverviewReportApiController::class, 'profitAndLossOptions']);
        Route::get("{$plPrefix}/export", [BusinessOverviewReportApiController::class, 'exportProfitAndLoss']);
        Route::get("{$plPrefix}/export/pdf", [BusinessOverviewReportApiController::class, 'exportProfitAndLossPdf']);
        Route::get("{$plPrefix}/export/excel", [BusinessOverviewReportApiController::class, 'exportProfitAndLossExcel']);
        Route::match(['get', 'post'], $plPrefix, [BusinessOverviewReportApiController::class, 'profitAndLoss']);
    }

    // Business Overview -> Additional Financial Reports (/api/accounts/reports/*)
    foreach ([
        'profit-and-loss-schedule-iii' => 'ProfitAndLossScheduleIii',
        'horizontal-profit-and-loss'   => 'HorizontalProfitAndLoss',
        'cash-flow-statement'          => 'CashFlowStatement',
        'balance-sheet'                => 'BalanceSheet',
        'horizontal-balance-sheet'     => 'HorizontalBalanceSheet',
        'balance-sheet-schedule-iii'   => 'BalanceSheetScheduleIii',
        'business-performance-ratios'  => 'BusinessPerformanceRatios',
        'cash-flow-forecasting'        => 'CashFlowForecasting',
        'movement-of-equity'           => 'MovementOfEquity',
    ] as $slug => $actionBase) {
        $optionsMethod = lcfirst($actionBase) . 'Options';
        $runMethod     = lcfirst($actionBase);
        $exportMethod  = "export{$actionBase}";
        $pdfMethod     = "export{$actionBase}Pdf";
        $excelMethod   = "export{$actionBase}Excel";

        foreach (["reports/{$slug}", "business-overview/{$slug}"] as $repPrefix) {
            Route::get("{$repPrefix}/form-options", [BusinessOverviewReportApiController::class, $optionsMethod]);
            Route::get("{$repPrefix}/export", [BusinessOverviewReportApiController::class, $exportMethod]);
            Route::get("{$repPrefix}/export/pdf", [BusinessOverviewReportApiController::class, $pdfMethod]);
            Route::get("{$repPrefix}/export/excel", [BusinessOverviewReportApiController::class, $excelMethod]);
            Route::match(['get', 'post'], $repPrefix, [BusinessOverviewReportApiController::class, $runMethod]);
        }
    }

    // Accountant Reports (/api/accounts/reports/*)
    Route::get('reports/accountant/form-options', [AccountantReportApiController::class, 'formOptions']);
    foreach ([
        'reports/account-type-summary'    => ['accountTypeSummary', 'exportAccountTypeSummary', 'exportAccountTypeSummaryPdf', 'exportAccountTypeSummaryExcel'],
        'reports/general-ledger'          => ['generalLedger', 'exportGeneralLedger', 'exportGeneralLedgerPdf', 'exportGeneralLedgerExcel'],
        'reports/detailed-general-ledger' => ['detailedGeneralLedger', 'exportDetailedGeneralLedger', 'exportDetailedGeneralLedgerPdf', 'exportDetailedGeneralLedgerExcel'],
        'reports/detailed-ledger'         => ['detailedGeneralLedger', 'exportDetailedGeneralLedger', 'exportDetailedGeneralLedgerPdf', 'exportDetailedGeneralLedgerExcel'],
        'reports/trial-balance'           => ['trialBalance', 'exportTrialBalance', 'exportTrialBalancePdf', 'exportTrialBalanceExcel'],
    ] as $repPrefix => [$run, $exp, $pdf, $excel]) {
        Route::get("{$repPrefix}/export", [AccountantReportApiController::class, $exp]);
        Route::get("{$repPrefix}/export/pdf", [AccountantReportApiController::class, $pdf]);
        Route::get("{$repPrefix}/export/excel", [AccountantReportApiController::class, $excel]);
        Route::match(['get', 'post'], $repPrefix, [AccountantReportApiController::class, $run]);
    }

     Route::get('reports/account-transactions/export', [AccountantReportApiController::class, 'exportAccountTransactions']);
    Route::get('reports/account-transactions/export/pdf', [AccountantReportApiController::class, 'exportAccountTransactionsPdf']);
    Route::get('reports/account-transactions/export/excel', [AccountantReportApiController::class, 'exportAccountTransactionsExcel']);
    Route::match(['get', 'post'], 'reports/account-transactions', [AccountantReportApiController::class, 'accountTransactions']);

    Route::get('reports/account-type-transactions/export', [AccountantReportApiController::class, 'exportAccountTypeTransactions']);
    Route::get('reports/account-type-transactions/export/pdf', [AccountantReportApiController::class, 'exportAccountTypeTransactionsPdf']);
    Route::get('reports/account-type-transactions/export/excel', [AccountantReportApiController::class, 'exportAccountTypeTransactionsExcel']);
    Route::match(['get', 'post'], 'reports/account-type-transactions', [AccountantReportApiController::class, 'accountTypeTransactions']);

    Route::get('reports/day-book/export', [AccountantReportApiController::class, 'exportDayBook']);
    Route::get('reports/day-book/export/pdf', [AccountantReportApiController::class, 'exportDayBookPdf']);
    Route::get('reports/day-book/export/excel', [AccountantReportApiController::class, 'exportDayBookExcel']);
    Route::match(['get', 'post'], 'reports/day-book', [AccountantReportApiController::class, 'dayBook']);

    Route::get('reports/journal-report/export', [AccountantReportApiController::class, 'exportJournalReport']);
    Route::get('reports/journal-report/export/pdf', [AccountantReportApiController::class, 'exportJournalReportPdf']);
    Route::get('reports/journal-report/export/excel', [AccountantReportApiController::class, 'exportJournalReportExcel']);
    Route::match(['get', 'post'], 'reports/journal-report', [AccountantReportApiController::class, 'journalReport']);

    $registerAccountsReportsHubRoutes();
});



// Employee Protected Routes (Now also using auth:api)
Route::group(['middleware' => 'auth:api', 'prefix' => 'employee'], function () use ($registerAccountsReportsHubRoutes) {
    Route::get('dashboard', [EmployeePortalApiController::class, 'dashboard']);
    Route::get('punch-status', [EmployeePortalApiController::class, 'punchStatus']);
    Route::post('punch-in', [EmployeePortalApiController::class, 'punchIn']);
    Route::post('punch-out', [EmployeePortalApiController::class, 'punchOut']);
    Route::post('break/start', [EmployeePortalApiController::class, 'startBreak']);
    Route::post('break/end', [EmployeePortalApiController::class, 'endBreak']);
    Route::get('breaks', [EmployeePortalApiController::class, 'getBreaks']);
    Route::get('attendance/{attendanceId}/breaks', [EmployeePortalApiController::class, 'getAttendanceBreaks']);
    Route::get('breaks/{attendanceId}', [EmployeePortalApiController::class, 'getAttendanceBreaks']);

    // Leaves
    Route::get('leaves', [EmployeePortalApiController::class, 'leaves']);
    Route::get('leaves/{leave}', [EmployeePortalApiController::class, 'showLeave']);
    Route::get('leave-balance', [EmployeePortalApiController::class, 'leaveTypesAndBalance']);
    Route::post('leaves', [EmployeePortalApiController::class, 'storeLeave']);
    Route::put('leaves/{leave}', [EmployeePortalApiController::class, 'updateLeave']);
    Route::delete('leaves/{leave}', [EmployeePortalApiController::class, 'destroyLeave']);
    Route::get('leave-types', [LeaveTypeApiController::class, 'index']);
    Route::get('get-active-leave-types', [LeaveTypeApiController::class, 'getLeaveTypes']);
    Route::get('leave-allocations/{employee}', [LeaveAllocationApiController::class, 'show']);

    // Task Reports
    Route::get('task-reports', [EmployeePortalApiController::class, 'taskReports']);
    Route::get('task-reports/{taskReport}', [EmployeePortalApiController::class, 'showTaskReport']);
    Route::post('task-reports', [EmployeePortalApiController::class, 'storeTaskReport']);
    Route::put('task-reports/{taskReport}', [EmployeePortalApiController::class, 'updateTaskReport']);
    Route::delete('task-reports/{taskReport}', [EmployeePortalApiController::class, 'destroyTaskReport']);

    // WFH Requests
    Route::get('wfh-requests', [EmployeePortalApiController::class, 'wfhRequests']);
    Route::get('wfh-requests/{wfhRequest}', [EmployeePortalApiController::class, 'showWfhRequest']);
    Route::post('wfh-requests', [EmployeePortalApiController::class, 'storeWfhRequest']);
    Route::put('wfh-requests/{wfhRequest}', [EmployeePortalApiController::class, 'updateWfhRequest']);
    Route::delete('wfh-requests/{wfhRequest}', [EmployeePortalApiController::class, 'destroyWfhRequest']);

    // Attendance Requests
    Route::get('attendance-requests', [EmployeeAttendanceRequestApiController::class, 'index']);
    Route::post('attendance-requests', [EmployeeAttendanceRequestApiController::class, 'store']);
    Route::put('attendance-requests/{attendanceRequest}', [EmployeeAttendanceRequestApiController::class, 'update']);
    Route::delete('attendance-requests/{attendanceRequest}', [EmployeeAttendanceRequestApiController::class, 'destroy']);

    // Tasks (Employee side)
    Route::get('tasks', [EmployeeTaskApiController::class, 'index']);
    Route::get('tasks/{taskId}', [EmployeeTaskApiController::class, 'show']);
    Route::patch('tasks/{taskId}/status', [EmployeeTaskApiController::class, 'updateStatus']);

    //Assets
    Route::get('assets/{id}', [AssetApiController::class, 'employeeAssets']);


    Route::get('meetings/form-options', [MeetingApiController::class, 'formOptions']);
    Route::get('meetings/participants/search', [MeetingApiController::class, 'searchParticipants']);
    Route::patch('meetings/{meeting}/status', [MeetingApiController::class, 'updateStatus']);
    Route::post('meetings/{meeting}/status', [MeetingApiController::class, 'updateStatus']);
    Route::get('meetings', [MeetingApiController::class, 'index']);
    Route::get('my-meetings', [MeetingApiController::class, 'employeeMeetings']);
    Route::post('meetings', [MeetingApiController::class, 'store']);
    Route::get('meetings/{meeting}', [MeetingApiController::class, 'show']);
    Route::put('meetings/{meeting}', [MeetingApiController::class, 'update']);
    Route::patch('meetings/{meeting}', [MeetingApiController::class, 'update']);
    Route::delete('meetings/{meeting}', [MeetingApiController::class, 'destroy']);

    // Accounts -> Sales -> Recurring Invoices (/api/employee/accounts/sales/recurring)
    Route::get('accounts/sales/recurring/export', [RecurringInvoiceApiController::class, 'export']);
    Route::get('accounts/sales/recurring/export/excel', [RecurringInvoiceApiController::class, 'exportExcel']);
    Route::get('accounts/sales/recurring/export/pdf', [RecurringInvoiceApiController::class, 'exportPdf']);
    Route::post('accounts/sales/recurring/import', [RecurringInvoiceApiController::class, 'import']);
    Route::get('accounts/sales/recurring/form-options', [RecurringInvoiceApiController::class, 'formOptions']);
    Route::patch('accounts/sales/recurring/{recurring}/status', [RecurringInvoiceApiController::class, 'updateStatus']);
    Route::post('accounts/sales/recurring/{recurring}/generate-invoice', [RecurringInvoiceApiController::class, 'generateInvoice']);
    Route::apiResource('accounts/sales/recurring', RecurringInvoiceApiController::class);

    // Accounts -> Purchases -> Purchase Orders (/api/employee/accounts/purchases/purchase-orders)
    Route::get('accounts/purchases/purchase-orders/export', [PurchaseOrderApiController::class, 'export']);
    Route::get('accounts/purchases/purchase-orders/export/excel', [PurchaseOrderApiController::class, 'exportExcel']);
    Route::get('accounts/purchases/purchase-orders/export/pdf', [PurchaseOrderApiController::class, 'exportPdf']);
    Route::get('accounts/purchases/purchase-orders/import/template', [PurchaseOrderApiController::class, 'downloadTemplate']);
    Route::post('accounts/purchases/purchase-orders/import', [PurchaseOrderApiController::class, 'import']);
    Route::get('accounts/purchases/purchase-orders/form-options', [PurchaseOrderApiController::class, 'formOptions']);
    Route::get('accounts/purchases/purchase-orders/number-settings', [PurchaseOrderApiController::class, 'getNumberSettings']);
    Route::put('accounts/purchases/purchase-orders/number-settings', [PurchaseOrderApiController::class, 'updateNumberSettings']);
    Route::patch('accounts/purchases/purchase-orders/{purchase_order}/status', [PurchaseOrderApiController::class, 'updateStatus']);
    Route::post('accounts/purchases/purchase-orders/{purchase_order}/convert-to-bill', [PurchaseOrderApiController::class, 'convertToBill']);
    Route::get('accounts/purchases/purchase-orders/{purchase_order}/pdf', [PurchaseOrderApiController::class, 'downloadPdf']);
    Route::get('accounts/purchases/purchase-orders/{purchase_order}/email-preview', [PurchaseOrderApiController::class, 'emailPreview']);
    Route::post('accounts/purchases/purchase-orders/{purchase_order}/send-email', [PurchaseOrderApiController::class, 'sendEmail']);
    Route::post('accounts/purchases/purchase-orders/{purchase_order}/send', [PurchaseOrderApiController::class, 'sendEmail']);
    Route::get('accounts/purchases/purchase-orders/{purchase_order}/share', [PurchaseOrderApiController::class, 'shareLink']);
    Route::post('accounts/purchases/purchase-orders/{purchase_order}/share', [PurchaseOrderApiController::class, 'shareLink']);
    Route::post('accounts/purchases/purchase-orders/{purchase_order}/share-link', [PurchaseOrderApiController::class, 'shareLink']);
    Route::delete('accounts/purchases/purchase-orders/{purchase_order}/share', [PurchaseOrderApiController::class, 'revokeShareLink']);
    Route::post('accounts/purchases/purchase-orders/{purchase_order}/attachments', [PurchaseOrderApiController::class, 'uploadAttachments']);
    Route::delete('accounts/purchases/purchase-orders/{purchase_order}/attachments/{attachment}', [PurchaseOrderApiController::class, 'deleteAttachment']);
    Route::apiResource('accounts/purchases/purchase-orders', PurchaseOrderApiController::class);

    // Accounts -> Purchases -> Bills (/api/employee/accounts/purchases/bills)
    Route::get('accounts/purchases/bills/export', [BillApiController::class, 'export']);
    Route::get('accounts/purchases/bills/export/excel', [BillApiController::class, 'exportExcel']);
    Route::get('accounts/purchases/bills/export/pdf', [BillApiController::class, 'exportPdf']);
    Route::get('accounts/purchases/bills/import/template', [BillApiController::class, 'downloadTemplate']);
    Route::post('accounts/purchases/bills/import', [BillApiController::class, 'import']);
    Route::get('accounts/purchases/bills/form-options', [BillApiController::class, 'formOptions']);
    Route::get('accounts/purchases/bills/number-settings', [BillApiController::class, 'getNumberSettings']);
    Route::put('accounts/purchases/bills/number-settings', [BillApiController::class, 'updateNumberSettings']);
    Route::patch('accounts/purchases/bills/{bill}/status', [BillApiController::class, 'updateStatus']);
    Route::get('accounts/purchases/bills/{bill}/pdf', [BillApiController::class, 'downloadPdf']);
    Route::get('accounts/purchases/bills/{bill}/payments', [BillApiController::class, 'payments']);
    Route::post('accounts/purchases/bills/{bill}/record-payment', [BillApiController::class, 'recordPayment']);
    Route::delete('accounts/purchases/bills/{bill}/attachments/{attachment}', [BillApiController::class, 'deleteAttachment']);
    Route::apiResource('accounts/purchases/bills', BillApiController::class);

    // Accounts -> Purchases -> Recurring Bills (/api/employee/accounts/purchases/recurring-bills)
    Route::get('accounts/purchases/recurring-bills/export', [RecurringBillApiController::class, 'export']);
    Route::get('accounts/purchases/recurring-bills/export/excel', [RecurringBillApiController::class, 'exportExcel']);
    Route::get('accounts/purchases/recurring-bills/export/pdf', [RecurringBillApiController::class, 'exportPdf']);
    Route::post('accounts/purchases/recurring-bills/import', [RecurringBillApiController::class, 'import']);
    Route::get('accounts/purchases/recurring-bills/form-options', [RecurringBillApiController::class, 'formOptions']);
    Route::patch('accounts/purchases/recurring-bills/{recurring_bill}/status', [RecurringBillApiController::class, 'updateStatus']);
    Route::post('accounts/purchases/recurring-bills/{recurring_bill}/generate-bill', [RecurringBillApiController::class, 'generateBill']);
    Route::apiResource('accounts/purchases/recurring-bills', RecurringBillApiController::class);

    // Accounts -> Purchases / Spend -> Payments Made (/api/employee/accounts/purchases/payments-made, /payments-made, /spend/payments)
    foreach (['accounts/purchases/payments-made', 'accounts/payments-made', 'accounts/spend/payments'] as $pmPrefix) {
        Route::get("{$pmPrefix}/export", [PaymentMadeApiController::class, 'export']);
        Route::get("{$pmPrefix}/export/excel", [PaymentMadeApiController::class, 'exportExcel']);
        Route::get("{$pmPrefix}/export/pdf", [PaymentMadeApiController::class, 'exportPdf']);
        Route::get("{$pmPrefix}/import/template", [PaymentMadeApiController::class, 'downloadTemplate']);
        Route::post("{$pmPrefix}/import", [PaymentMadeApiController::class, 'import']);
        Route::get("{$pmPrefix}/form-options", [PaymentMadeApiController::class, 'formOptions']);
        Route::get("{$pmPrefix}/vendors/{vendor}/unpaid-bills", [PaymentMadeApiController::class, 'vendorUnpaidBills']);
        Route::get("{$pmPrefix}/number-settings", [PaymentMadeApiController::class, 'getNumberSettings']);
        Route::put("{$pmPrefix}/number-settings", [PaymentMadeApiController::class, 'updateNumberSettings']);
        Route::post("{$pmPrefix}/{payment}/mark-as-paid", [PaymentMadeApiController::class, 'markAsPaid']);
        Route::patch("{$pmPrefix}/{payment}/status", [PaymentMadeApiController::class, 'updateStatus']);
        Route::get("{$pmPrefix}/{payment}/pdf", [PaymentMadeApiController::class, 'downloadPdf']);
        Route::delete("{$pmPrefix}/{payment}/attachments/{attachment}", [PaymentMadeApiController::class, 'deleteAttachment']);
        Route::apiResource($pmPrefix, PaymentMadeApiController::class);
    }

    // Accounts -> Purchases -> Vendor Credits (/api/employee/accounts/purchases/vendor-credits & /api/employee/accounts/vendor-credits)
    foreach (['accounts/purchases/vendor-credits', 'accounts/vendor-credits'] as $vcPrefix) {
        Route::get("{$vcPrefix}/export", [VendorCreditApiController::class, 'export']);
        Route::get("{$vcPrefix}/export/excel", [VendorCreditApiController::class, 'exportExcel']);
        Route::get("{$vcPrefix}/export/pdf", [VendorCreditApiController::class, 'exportPdf']);
        Route::get("{$vcPrefix}/import/template", [VendorCreditApiController::class, 'downloadTemplate']);
        Route::post("{$vcPrefix}/import", [VendorCreditApiController::class, 'import']);
        Route::get("{$vcPrefix}/form-options", [VendorCreditApiController::class, 'formOptions']);
        Route::get("{$vcPrefix}/vendors/{vendor}/unpaid-bills", [VendorCreditApiController::class, 'vendorUnpaidBills']);
        Route::get("{$vcPrefix}/number-settings", [VendorCreditApiController::class, 'getNumberSettings']);
        Route::put("{$vcPrefix}/number-settings", [VendorCreditApiController::class, 'updateNumberSettings']);
        Route::patch("{$vcPrefix}/{vendorCredit}/status", [VendorCreditApiController::class, 'updateStatus']);
        Route::get("{$vcPrefix}/{vendorCredit}/pdf", [VendorCreditApiController::class, 'downloadPdf']);
        Route::get("{$vcPrefix}/{vendorCredit}/applied-bills", [VendorCreditApiController::class, 'appliedBills']);
        Route::post("{$vcPrefix}/{vendorCredit}/apply-to-bills", [VendorCreditApiController::class, 'applyToBills']);
        Route::delete("{$vcPrefix}/{vendorCredit}/applied-bills/{appliedBill}", [VendorCreditApiController::class, 'unapplyBill']);
        Route::delete("{$vcPrefix}/{vendorCredit}/attachments/{attachment}", [VendorCreditApiController::class, 'deleteAttachment']);
        Route::apiResource($vcPrefix, VendorCreditApiController::class);
    }
    // Accounts -> Purchases -> Expenses (/api/employee/accounts/purchases/expenses)
    Route::get('accounts/purchases/expenses/export', [ExpenseApiController::class, 'export']);
    Route::get('accounts/purchases/expenses/export/excel', [ExpenseApiController::class, 'exportExcel']);
    Route::get('accounts/purchases/expenses/export/pdf', [ExpenseApiController::class, 'exportPdf']);
    Route::get('accounts/purchases/expenses/import/template', [ExpenseApiController::class, 'downloadTemplate']);
    Route::post('accounts/purchases/expenses/import', [ExpenseApiController::class, 'import']);
    Route::get('accounts/purchases/expenses/form-options', [ExpenseApiController::class, 'formOptions']);
    Route::post('accounts/purchases/expenses/bulk', [ExpenseApiController::class, 'bulkStore']);
    Route::get('accounts/purchases/expenses/{expense}/pdf', [ExpenseApiController::class, 'downloadPdf']);
    Route::post('accounts/purchases/expenses/{expense}/make-recurring', [ExpenseApiController::class, 'makeRecurring']);
    Route::post('accounts/purchases/expenses/{expense}/attachments', [ExpenseApiController::class, 'uploadAttachments']);
    Route::delete('accounts/purchases/expenses/{expense}/attachments/{attachment}', [ExpenseApiController::class, 'deleteAttachment']);
    Route::apiResource('accounts/purchases/expenses', ExpenseApiController::class);

    // Accounts -> Purchases -> Recurring Expenses (/api/employee/accounts/purchases/recurring-expenses)
    Route::get('accounts/purchases/recurring-expenses/export', [RecurringExpenseApiController::class, 'export']);
    Route::get('accounts/purchases/recurring-expenses/export/excel', [RecurringExpenseApiController::class, 'exportExcel']);
    Route::get('accounts/purchases/recurring-expenses/export/pdf', [RecurringExpenseApiController::class, 'exportPdf']);
    Route::get('accounts/purchases/recurring-expenses/import/template', [RecurringExpenseApiController::class, 'downloadTemplate']);
    Route::post('accounts/purchases/recurring-expenses/import', [RecurringExpenseApiController::class, 'import']);
    Route::get('accounts/purchases/recurring-expenses/form-options', [RecurringExpenseApiController::class, 'formOptions']);
    Route::patch('accounts/purchases/recurring-expenses/{recurring_expense}/status', [RecurringExpenseApiController::class, 'updateStatus']);
    Route::post('accounts/purchases/recurring-expenses/{recurring_expense}/generate-expense', [RecurringExpenseApiController::class, 'generateExpense']);
    Route::apiResource('accounts/purchases/recurring-expenses', RecurringExpenseApiController::class);

    // Accounts -> Dashboard (/api/employee/accounts/dashboard)
    Route::get('accounts/dashboard', [AccountsDashboardApiController::class, 'index']);
    Route::get('accounts/dashboard/export', [AccountsDashboardApiController::class, 'export']);

    // Accounts -> Business Overview -> Profit and Loss (/api/employee/accounts/reports/profit-and-loss)
    foreach (['accounts/reports/profit-and-loss', 'accounts/business-overview/profit-and-loss'] as $plPrefix) {
        Route::get("{$plPrefix}/form-options", [BusinessOverviewReportApiController::class, 'profitAndLossOptions']);
        Route::get("{$plPrefix}/export", [BusinessOverviewReportApiController::class, 'exportProfitAndLoss']);
        Route::get("{$plPrefix}/export/pdf", [BusinessOverviewReportApiController::class, 'exportProfitAndLossPdf']);
        Route::get("{$plPrefix}/export/excel", [BusinessOverviewReportApiController::class, 'exportProfitAndLossExcel']);
        Route::match(['get', 'post'], $plPrefix, [BusinessOverviewReportApiController::class, 'profitAndLoss']);
    }

    // Accounts -> Business Overview -> Additional Financial Reports (/api/employee/accounts/reports/*)
    foreach ([
        'profit-and-loss-schedule-iii' => 'ProfitAndLossScheduleIii',
        'horizontal-profit-and-loss'   => 'HorizontalProfitAndLoss',
        'cash-flow-statement'          => 'CashFlowStatement',
        'balance-sheet'                => 'BalanceSheet',
        'horizontal-balance-sheet'     => 'HorizontalBalanceSheet',
        'balance-sheet-schedule-iii'   => 'BalanceSheetScheduleIii',
        'business-performance-ratios'  => 'BusinessPerformanceRatios',
        'cash-flow-forecasting'        => 'CashFlowForecasting',
        'movement-of-equity'           => 'MovementOfEquity',
    ] as $slug => $actionBase) {
        $optionsMethod = lcfirst($actionBase) . 'Options';
        $runMethod     = lcfirst($actionBase);
        $exportMethod  = "export{$actionBase}";
        $pdfMethod     = "export{$actionBase}Pdf";
        $excelMethod   = "export{$actionBase}Excel";

        foreach (["accounts/reports/{$slug}", "accounts/business-overview/{$slug}"] as $repPrefix) {
            Route::get("{$repPrefix}/form-options", [BusinessOverviewReportApiController::class, $optionsMethod]);
            Route::get("{$repPrefix}/export", [BusinessOverviewReportApiController::class, $exportMethod]);
            Route::get("{$repPrefix}/export/pdf", [BusinessOverviewReportApiController::class, $pdfMethod]);
            Route::get("{$repPrefix}/export/excel", [BusinessOverviewReportApiController::class, $excelMethod]);
            Route::match(['get', 'post'], $repPrefix, [BusinessOverviewReportApiController::class, $runMethod]);
        }
    }

    // Accounts -> Accountant Reports (/api/employee/accounts/reports/*)
    Route::get('accounts/reports/accountant/form-options', [AccountantReportApiController::class, 'formOptions']);

    $accountantReports = [
        'accounts/reports/account-type-summary' => [
            'run'   => 'accountTypeSummary',
            'exp'   => 'exportAccountTypeSummary',
            'pdf'   => 'exportAccountTypeSummaryPdf',
            'excel' => 'exportAccountTypeSummaryExcel',
        ],
        'accounts/reports/general-ledger' => [
            'run'   => 'generalLedger',
            'exp'   => 'exportGeneralLedger',
            'pdf'   => 'exportGeneralLedgerPdf',
            'excel' => 'exportGeneralLedgerExcel',
        ],
        'accounts/reports/detailed-general-ledger' => [
            'run'   => 'detailedGeneralLedger',
            'exp'   => 'exportDetailedGeneralLedger',
            'pdf'   => 'exportDetailedGeneralLedgerPdf',
            'excel' => 'exportDetailedGeneralLedgerExcel',
        ],
        'accounts/reports/detailed-ledger' => [
            'run'   => 'detailedGeneralLedger',
            'exp'   => 'exportDetailedGeneralLedger',
            'pdf'   => 'exportDetailedGeneralLedgerPdf',
            'excel' => 'exportDetailedGeneralLedgerExcel',
        ],
        'accounts/reports/trial-balance' => [
            'run'   => 'trialBalance',
            'exp'   => 'exportTrialBalance',
            'pdf'   => 'exportTrialBalancePdf',
            'excel' => 'exportTrialBalanceExcel',
        ],
    ];

    foreach ($accountantReports as $repPrefix => $actions) {
        Route::get("{$repPrefix}/export", [AccountantReportApiController::class, $actions['exp']]);
        Route::get("{$repPrefix}/export/pdf", [AccountantReportApiController::class, $actions['pdf']]);
        Route::get("{$repPrefix}/export/excel", [AccountantReportApiController::class, $actions['excel']]);
        Route::match(['get', 'post'], $repPrefix, [AccountantReportApiController::class, $actions['run']]);
    }

Route::get('accounts/reports/account-transactions/export', [AccountantReportApiController::class, 'exportAccountTransactions']);
    Route::get('accounts/reports/account-transactions/export/pdf', [AccountantReportApiController::class, 'exportAccountTransactionsPdf']);
    Route::get('accounts/reports/account-transactions/export/excel', [AccountantReportApiController::class, 'exportAccountTransactionsExcel']);
    Route::match(['get', 'post'], 'accounts/reports/account-transactions', [AccountantReportApiController::class, 'accountTransactions']);

    Route::get('accounts/reports/account-type-transactions/export', [AccountantReportApiController::class, 'exportAccountTypeTransactions']);
    Route::get('accounts/reports/account-type-transactions/export/pdf', [AccountantReportApiController::class, 'exportAccountTypeTransactionsPdf']);
    Route::get('accounts/reports/account-type-transactions/export/excel', [AccountantReportApiController::class, 'exportAccountTypeTransactionsExcel']);
    Route::match(['get', 'post'], 'accounts/reports/account-type-transactions', [AccountantReportApiController::class, 'accountTypeTransactions']);

    Route::get('accounts/reports/day-book/export', [AccountantReportApiController::class, 'exportDayBook']);
    Route::get('accounts/reports/day-book/export/pdf', [AccountantReportApiController::class, 'exportDayBookPdf']);
    Route::get('accounts/reports/day-book/export/excel', [AccountantReportApiController::class, 'exportDayBookExcel']);
    Route::match(['get', 'post'], 'accounts/reports/day-book', [AccountantReportApiController::class, 'dayBook']);

    Route::get('accounts/reports/journal-report/export', [AccountantReportApiController::class, 'exportJournalReport']);
    Route::get('accounts/reports/journal-report/export/pdf', [AccountantReportApiController::class, 'exportJournalReportPdf']);
    Route::get('accounts/reports/journal-report/export/excel', [AccountantReportApiController::class, 'exportJournalReportExcel']);
    Route::match(['get', 'post'], 'accounts/reports/journal-report', [AccountantReportApiController::class, 'journalReport']);
    // Accounts -> Recurring Invoices Reports (/api/employee/accounts/reports/recurring-*)
    Route::get('accounts/reports/recurring-invoices/form-options', [RecurringInvoiceReportApiController::class, 'formOptions']);
    Route::get('accounts/reports/recurring-invoice-details/export', [RecurringInvoiceReportApiController::class, 'exportRecurringInvoiceDetails']);
    Route::get('accounts/reports/recurring-invoice-details/export/pdf', [RecurringInvoiceReportApiController::class, 'exportRecurringInvoiceDetailsPdf']);
    Route::get('accounts/reports/recurring-invoice-details/export/excel', [RecurringInvoiceReportApiController::class, 'exportRecurringInvoiceDetailsExcel']);
    Route::match(['get', 'post'], 'accounts/reports/recurring-invoice-details', [RecurringInvoiceReportApiController::class, 'recurringInvoiceDetails']);

    // Accounts -> Payables Reports (/api/employee/accounts/reports/*)
    Route::get('accounts/reports/payables/form-options', [PayablesReportApiController::class, 'formOptions']);
    foreach ([
        'accounts/reports/vendor-balance-summary' => ['vendorBalanceSummary', 'exportVendorBalanceSummary', 'exportVendorBalanceSummaryPdf', 'exportVendorBalanceSummaryExcel'],
        'accounts/reports/ap-aging-summary'       => ['apAgingSummary', 'exportApAgingSummary', 'exportApAgingSummaryPdf', 'exportApAgingSummaryExcel'],
        'accounts/reports/ap-aging-details'       => ['apAgingDetails', 'exportApAgingDetails', 'exportApAgingDetailsPdf', 'exportApAgingDetailsExcel'],
        'accounts/reports/bill-details'           => ['billDetails', 'exportBillDetails', 'exportBillDetailsPdf', 'exportBillDetailsExcel'],
        'accounts/reports/vendor-credit-details'  => ['vendorCreditDetails', 'exportVendorCreditDetails', 'exportVendorCreditDetailsPdf', 'exportVendorCreditDetailsExcel'],
        'accounts/reports/payments-made'          => ['paymentsMade', 'exportPaymentsMade', 'exportPaymentsMadePdf', 'exportPaymentsMadeExcel'],
    ] as $payPrefix => [$run, $exp, $pdf, $excel]) {
        Route::get("{$payPrefix}/export", [PayablesReportApiController::class, $exp]);
        Route::get("{$payPrefix}/export/pdf", [PayablesReportApiController::class, $pdf]);
        Route::get("{$payPrefix}/export/excel", [PayablesReportApiController::class, $excel]);
        Route::match(['get', 'post'], $payPrefix, [PayablesReportApiController::class, $run]);
    }

    // Accounts -> Purchases and Expenses Reports (/api/employee/accounts/reports/*)
    Route::get('accounts/reports/purchases-and-expenses/form-options', [PurchasesExpensesReportApiController::class, 'formOptions']);
    foreach ([
        'accounts/reports/purchases-by-vendor'  => ['purchasesByVendor', 'exportPurchasesByVendor', 'exportPurchasesByVendorPdf', 'exportPurchasesByVendorExcel'],
        'accounts/reports/purchases-by-item'    => ['purchasesByItem', 'exportPurchasesByItem', 'exportPurchasesByItemPdf', 'exportPurchasesByItemExcel'],
        'accounts/reports/expense-details'      => ['expenseDetails', 'exportExpenseDetails', 'exportExpenseDetailsPdf', 'exportExpenseDetailsExcel'],
        'accounts/reports/expenses-by-category' => ['expensesByCategory', 'exportExpensesByCategory', 'exportExpensesByCategoryPdf', 'exportExpensesByCategoryExcel'],
    ] as $pePrefix => [$run, $exp, $pdf, $excel]) {
        Route::get("{$pePrefix}/export", [PurchasesExpensesReportApiController::class, $exp]);
        Route::get("{$pePrefix}/export/pdf", [PurchasesExpensesReportApiController::class, $pdf]);
        Route::get("{$pePrefix}/export/excel", [PurchasesExpensesReportApiController::class, $excel]);
        Route::match(['get', 'post'], $pePrefix, [PurchasesExpensesReportApiController::class, $run]);
    }

    // Accounts -> Taxes Reports (/api/employee/accounts/reports/*)
    Route::get('accounts/reports/taxes/form-options', [TaxReportApiController::class, 'formOptions']);
    foreach ([
        'accounts/reports/tds-summary'             => ['tdsSummary', 'exportTdsSummary', 'exportTdsSummaryPdf', 'exportTdsSummaryExcel'],
        'accounts/reports/tds-receivable-summary'  => ['tdsReceivableSummary', 'exportTdsReceivableSummary', 'exportTdsReceivableSummaryPdf', 'exportTdsReceivableSummaryExcel'],
        'accounts/reports/tcs-payable-summary'     => ['tcsPayableSummary', 'exportTcsPayableSummary', 'exportTcsPayableSummaryPdf', 'exportTcsPayableSummaryExcel'],
    ] as $taxPrefix => [$run, $exp, $pdf, $excel]) {
        Route::get("{$taxPrefix}/export", [TaxReportApiController::class, $exp]);
        Route::get("{$taxPrefix}/export/pdf", [TaxReportApiController::class, $pdf]);
        Route::get("{$taxPrefix}/export/excel", [TaxReportApiController::class, $excel]);
        Route::match(['get', 'post'], $taxPrefix, [TaxReportApiController::class, $run]);
    }

    // Accounts -> Banking Reports (/api/employee/accounts/reports/*)
    Route::get('accounts/reports/banking/form-options', [BankingReportApiController::class, 'formOptions']);
    Route::get('accounts/reports/reconciliation-status/export', [BankingReportApiController::class, 'exportReconciliationStatus']);
    Route::get('accounts/reports/reconciliation-status/export/pdf', [BankingReportApiController::class, 'exportReconciliationStatusPdf']);
    Route::get('accounts/reports/reconciliation-status/export/excel', [BankingReportApiController::class, 'exportReconciliationStatusExcel']);
    Route::match(['get', 'post'], 'accounts/reports/reconciliation-status', [BankingReportApiController::class, 'reconciliationStatus']);

    // Accounts -> Projects and Timesheet Reports (/api/employee/accounts/reports/*)
    Route::get('accounts/reports/projects-timesheet/form-options', [ProjectsTimesheetReportApiController::class, 'formOptions']);
    foreach ([
        'accounts/reports/timesheet-details'              => ['timesheetDetails', 'exportTimesheetDetails', 'exportTimesheetDetailsPdf', 'exportTimesheetDetailsExcel'],
        'accounts/reports/timesheet-profitability-summary'=> ['timesheetProfitabilitySummary', 'exportTimesheetProfitabilitySummary', 'exportTimesheetProfitabilitySummaryPdf', 'exportTimesheetProfitabilitySummaryExcel'],
        'accounts/reports/project-summary'                => ['projectSummary', 'exportProjectSummary', 'exportProjectSummaryPdf', 'exportProjectSummaryExcel'],
    ] as $ptPrefix => [$run, $exp, $pdf, $excel]) {
        Route::get("{$ptPrefix}/export", [ProjectsTimesheetReportApiController::class, $exp]);
        Route::get("{$ptPrefix}/export/pdf", [ProjectsTimesheetReportApiController::class, $pdf]);
        Route::get("{$ptPrefix}/export/excel", [ProjectsTimesheetReportApiController::class, $excel]);
        Route::match(['get', 'post'], $ptPrefix, [ProjectsTimesheetReportApiController::class, $run]);
    }

    // Accounts -> Retention Reports (/api/employee/accounts/reports/*)
    Route::get('accounts/reports/retention/form-options', [RetentionReportApiController::class, 'formOptions']);
    Route::get('accounts/reports/renewal-failures/export', [RetentionReportApiController::class, 'exportRenewalFailures']);
    Route::get('accounts/reports/renewal-failures/export/pdf', [RetentionReportApiController::class, 'exportRenewalFailuresPdf']);
    Route::get('accounts/reports/renewal-failures/export/excel', [RetentionReportApiController::class, 'exportRenewalFailuresExcel']);
    Route::match(['get', 'post'], 'accounts/reports/renewal-failures', [RetentionReportApiController::class, 'renewalFailures']);
    Route::patch('accounts/reports/renewal-failures/{id}/resolve', [RetentionReportApiController::class, 'resolveFailure']);

    Route::prefix('accounts')->group(function () use ($registerAccountsReportsHubRoutes) {
        $registerAccountsReportsHubRoutes();
    });

    // Profile Settings
    Route::post('change-password', [ProfileApiController::class, 'changePassword']);
    Route::post('update-profile', [ProfileApiController::class, 'updateProfile']);
});


