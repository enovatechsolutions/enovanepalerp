<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AttachmentController;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BankAccountController;
use App\Http\Controllers\Api\V1\BankReconciliationController;
use App\Http\Controllers\Api\V1\BillingController;
use App\Http\Controllers\Api\V1\BillShareController;
use App\Http\Controllers\Api\V1\ClientController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\CompanySettingController;
use App\Http\Controllers\Api\V1\ComplianceController;
use App\Http\Controllers\Api\V1\CurrencyController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\ExpenseClaimController;
use App\Http\Controllers\Api\V1\FinancialReportController;
use App\Http\Controllers\Api\V1\FiscalYearController;
use App\Http\Controllers\Api\V1\FixedAssetController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\ItemController;
use App\Http\Controllers\Api\V1\JournalEntryController;
use App\Http\Controllers\Api\V1\OperatorCompanyController;
use App\Http\Controllers\Api\V1\OperatorPaymentController;
use App\Http\Controllers\Api\V1\OperatorSettingController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PayrollController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PublicInvitationController;
use App\Http\Controllers\Api\V1\PublicSignupController;
use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Controllers\Api\V1\SalesController;
use App\Http\Controllers\Api\V1\TaxRateController;
use App\Http\Controllers\Api\V1\TdsCategoryController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\VatReportController;
use App\Http\Controllers\Api\V1\VendorController;
use App\Services\SignupService;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1,login');

    // Public Client Shared Bill Portal (password / OTP protected, rate limited & signed stream)
    Route::get('/public/bill-shares/{token}', [BillShareController::class, 'publicShow'])->middleware('throttle:bill-share-show');
    Route::post('/public/bill-shares/{token}/request-otp', [BillShareController::class, 'publicRequestOtp'])->middleware('throttle:bill-share-request-otp');
    Route::post('/public/bill-shares/{token}/unlock', [BillShareController::class, 'publicUnlock'])->middleware('throttle:bill-share-unlock');
    Route::get('/public/bill-shares/{token}/stream', [BillShareController::class, 'publicStream'])
        ->middleware(['signed', 'throttle:bill-share-stream'])
        ->name('public.bill-shares.stream');

    // Invitations to join a company, opened from a link
    Route::get('/public/invitations/{token}', [PublicInvitationController::class, 'show'])->middleware('throttle:30,1,invitation-show');
    Route::post('/public/invitations/{token}/accept', [PublicInvitationController::class, 'accept'])->middleware('throttle:10,1,invitation-accept');

    // Signing up: an email is confirmed first, then its owner creates a login and a company
    Route::post('/public/signup', [PublicSignupController::class, 'store'])->middleware('throttle:5,1,signup-request');
    Route::get('/public/signup/confirm', [PublicSignupController::class, 'show'])->middleware('throttle:30,1,signup-show')->name(SignupService::CONFIRM_ROUTE);
    Route::post('/public/signup/confirm', [PublicSignupController::class, 'confirm'])->middleware('throttle:10,1,signup-confirm');

    // Signed in, no company needed
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/change-password', [AuthController::class, 'changePassword'])->middleware('throttle:10,1,change-password');
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::put('/auth/profile', [ProfileController::class, 'update']);
        Route::post('/companies', [CompanyController::class, 'store'])->middleware('throttle:5,1,company-create');
    });

    // The operator of a cloud server. None of these opens the books of a company
    Route::prefix('operator')->middleware(['auth:sanctum', 'operator'])->group(function () {
        Route::get('/companies', [OperatorCompanyController::class, 'index']);
        Route::post('/companies/{company}/approve', [OperatorCompanyController::class, 'approve']);
        Route::post('/companies/{company}/refuse', [OperatorCompanyController::class, 'refuse']);
        Route::put('/companies/{company}/end-date', [OperatorCompanyController::class, 'changeEndDate']);
        Route::get('/payments', [OperatorPaymentController::class, 'index']);
        Route::get('/payments/{planPayment}/slip', [OperatorPaymentController::class, 'slip']);
        Route::post('/payments/{planPayment}/approve', [OperatorPaymentController::class, 'approve']);
        Route::post('/payments/{planPayment}/refuse', [OperatorPaymentController::class, 'refuse']);
        Route::get('/settings', [OperatorSettingController::class, 'show']);
        Route::post('/settings', [OperatorSettingController::class, 'update']);
        Route::get('/settings/qr', [OperatorSettingController::class, 'qr']);
    });

    // For a company in every state of its plan: paying for it, and ending the access of people
    Route::middleware(['auth:sanctum', 'company'])->group(function () {
        Route::get('/billing', [BillingController::class, 'show']);
        Route::get('/billing/qr', [BillingController::class, 'qr']);
        Route::post('/billing/payments', [BillingController::class, 'store'])->middleware('throttle:10,1,plan-payment');
        Route::get('/billing/payments/{payment}/slip', [BillingController::class, 'slip']);

        Route::put('/users/{user}', [UserController::class, 'update'])->middleware(['permission:users.manage', 'throttle:30,1,user-update']);
        Route::delete('/company-invitations/{companyInvitation}', [InvitationController::class, 'destroy'])->middleware('permission:users.manage');
    });

    // Everything below reads or writes the books of one company
    Route::middleware(['auth:sanctum', 'company', 'books'])->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'summary']);

        // Users & Roles
        Route::get('/users', [UserController::class, 'index'])->middleware('permission:users.view');
        Route::get('/roles', [UserController::class, 'roles'])->middleware('permission:users.view');
        Route::post('/users', [UserController::class, 'store'])->middleware(['permission:users.manage', 'throttle:30,1,user-create']);
        Route::get('/company-invitations', [InvitationController::class, 'index'])->middleware('permission:users.view');

        // Company Settings
        Route::get('/company-settings', [CompanySettingController::class, 'show'])->middleware('permission:settings.view');
        Route::put('/company-settings', [CompanySettingController::class, 'update'])->middleware('permission:settings.manage');

        // Fiscal Years & Periods
        Route::get('/fiscal-years', [FiscalYearController::class, 'index'])->middleware('permission:fiscal_years.view');
        Route::post('/fiscal-years', [FiscalYearController::class, 'store'])->middleware('permission:fiscal_years.manage');
        Route::post('/fiscal-years/{fiscalYear}/activate', [FiscalYearController::class, 'activate'])->middleware('permission:fiscal_years.manage');
        Route::patch('/fiscal-periods/{fiscalPeriod}/lock', [FiscalYearController::class, 'togglePeriodLock'])->middleware('permission:fiscal_years.manage');

        // Tax Rates & TDS Categories
        Route::get('/tax-rates', [TaxRateController::class, 'index'])->middleware('permission:taxes.view');
        Route::post('/tax-rates', [TaxRateController::class, 'store'])->middleware('permission:taxes.manage');
        Route::put('/tax-rates/{taxRate}', [TaxRateController::class, 'update'])->middleware('permission:taxes.manage');

        Route::get('/tds-categories', [TdsCategoryController::class, 'index'])->middleware('permission:taxes.view');
        Route::post('/tds-categories', [TdsCategoryController::class, 'store'])->middleware('permission:taxes.manage');
        Route::put('/tds-categories/{tdsCategory}', [TdsCategoryController::class, 'update'])->middleware('permission:taxes.manage');

        // Currencies & Exchange Rates
        Route::get('/currencies', [CurrencyController::class, 'index'])->middleware('permission:settings.view');
        Route::post('/exchange-rates', [CurrencyController::class, 'storeExchangeRate'])->middleware('permission:settings.manage');

        // Clients, Vendors, Items
        Route::get('/clients', [ClientController::class, 'index'])->middleware('permission:clients.view');
        Route::post('/clients', [ClientController::class, 'store'])->middleware('permission:clients.manage');
        Route::get('/clients/{client}', [ClientController::class, 'show'])->middleware('permission:clients.view');
        Route::put('/clients/{client}', [ClientController::class, 'update'])->middleware('permission:clients.manage');

        Route::get('/vendors', [VendorController::class, 'index'])->middleware('permission:vendors.view');
        Route::post('/vendors', [VendorController::class, 'store'])->middleware('permission:vendors.manage');
        Route::get('/vendors/{vendor}', [VendorController::class, 'show'])->middleware('permission:vendors.view');
        Route::put('/vendors/{vendor}', [VendorController::class, 'update'])->middleware('permission:vendors.manage');

        Route::get('/items', [ItemController::class, 'index'])->middleware('permission:items.view');
        Route::post('/items', [ItemController::class, 'store'])->middleware('permission:items.manage');
        Route::put('/items/{item}', [ItemController::class, 'update'])->middleware('permission:items.manage');

        // Chart of Accounts & Bank Accounts
        Route::get('/accounts', [AccountController::class, 'index'])->middleware('permission:accounts.view');
        Route::post('/accounts', [AccountController::class, 'store'])->middleware('permission:accounts.manage');
        Route::put('/accounts/{account}', [AccountController::class, 'update'])->middleware('permission:accounts.manage');

        Route::get('/bank-accounts', [BankAccountController::class, 'index'])->middleware('permission:accounts.view');
        Route::post('/bank-accounts', [BankAccountController::class, 'store'])->middleware('permission:accounts.manage');
        Route::put('/bank-accounts/{bankAccount}', [BankAccountController::class, 'update'])->middleware('permission:accounts.manage');

        // Journal Entries & General Ledger
        Route::get('/journal-entries', [JournalEntryController::class, 'index'])->middleware('permission:journals.view');
        Route::post('/journal-entries', [JournalEntryController::class, 'store'])->middleware('permission:journals.create');
        Route::get('/journal-entries/{journalEntry}', [JournalEntryController::class, 'show'])->middleware('permission:journals.view');
        Route::post('/journal-entries/{journalEntry}/post', [JournalEntryController::class, 'post'])->middleware('permission:journals.post');
        Route::post('/journal-entries/{journalEntry}/reverse', [JournalEntryController::class, 'reverse'])->middleware('permission:journals.reverse');
        Route::get('/general-ledger', [JournalEntryController::class, 'generalLedger'])->middleware('permission:journals.view');

        // Sales Quotations, Invoices & Credit Notes
        Route::get('/quotations', [SalesController::class, 'quotations'])->middleware('permission:sales.view');
        Route::post('/quotations', [SalesController::class, 'storeQuotation'])->middleware('permission:sales.create');
        Route::post('/quotations/{quotation}/convert', [SalesController::class, 'convertQuotation'])->middleware('permission:sales.create');

        Route::get('/sales-invoices', [SalesController::class, 'invoices'])->middleware('permission:sales.view');
        Route::get('/sales-invoices/{salesInvoice}', [SalesController::class, 'showInvoice'])->middleware('permission:sales.view');
        Route::post('/sales-invoices', [SalesController::class, 'storeInvoice'])->middleware('permission:sales.create');
        Route::post('/sales-invoices/{salesInvoice}/post', [SalesController::class, 'postInvoice'])->middleware('permission:sales.post');
        Route::post('/sales-invoices/{salesInvoice}/reverse', [SalesController::class, 'reverseInvoice'])->middleware('permission:sales.reverse');

        Route::get('/credit-notes', [SalesController::class, 'creditNotes'])->middleware('permission:sales.view');
        Route::post('/credit-notes', [SalesController::class, 'storeCreditNote'])->middleware('permission:sales.post');

        // Purchases, Expenses & Debit Notes
        Route::get('/purchase-invoices', [PurchaseController::class, 'index'])->middleware('permission:purchases.view');
        Route::post('/purchase-invoices', [PurchaseController::class, 'store'])->middleware('permission:purchases.create');
        Route::post('/purchase-invoices/{purchaseInvoice}/post', [PurchaseController::class, 'post'])->middleware('permission:purchases.post');
        Route::post('/purchase-invoices/{purchaseInvoice}/reverse', [PurchaseController::class, 'reverse'])->middleware('permission:purchases.reverse');

        Route::get('/debit-notes', [PurchaseController::class, 'debitNotes'])->middleware('permission:purchases.view');
        Route::post('/debit-notes', [PurchaseController::class, 'storeDebitNote'])->middleware('permission:purchases.post');

        // Payments, Receipts, Bank Transfers & TDS
        Route::get('/payments', [PaymentController::class, 'index'])->middleware('permission:payments.view');
        Route::post('/payments/receipts', [PaymentController::class, 'storeReceipt'])->middleware('permission:payments.post');
        Route::post('/payments/disbursements', [PaymentController::class, 'storeDisbursement'])->middleware('permission:payments.post');
        Route::post('/payments/{payment}/clear-cheque', [PaymentController::class, 'clearCheque'])->middleware('permission:payments.post');
        Route::post('/payments/{payment}/bounce-cheque', [PaymentController::class, 'bounceCheque'])->middleware('permission:payments.reverse|payments.post');
        Route::post('/payments/{payment}/reverse', [PaymentController::class, 'reverse'])->middleware('permission:payments.reverse');
        Route::post('/bank-transfers', [PaymentController::class, 'bankTransfer'])->middleware('permission:payments.post');

        Route::get('/tds-entries', [PaymentController::class, 'tdsEntries'])->middleware('permission:tds.view');
        Route::post('/tds-entries/{tdsEntry}/settle', [PaymentController::class, 'settleTdsPayable'])->middleware('permission:tds.manage');
        Route::post('/tds-entries/{tdsEntry}/verify', [PaymentController::class, 'verifyTdsReceivable'])->middleware('permission:tds.manage');
        Route::post('/tds-entries/{tdsEntry}/unverify', [PaymentController::class, 'undoTdsVerification'])->middleware('permission:tds.manage');

        // Nepal VAT Schedules (7, 8, 9, 10) & IRD Portal Filing Pack
        Route::get('/vat-reports/schedule-9', [VatReportController::class, 'schedule9'])->middleware('permission:vat_reports.view');
        Route::get('/vat-reports/schedule-8', [VatReportController::class, 'schedule8'])->middleware('permission:vat_reports.view');
        Route::get('/vat-reports/schedule-7-10', [VatReportController::class, 'schedule7And10'])->middleware('permission:vat_reports.view');
        Route::get('/vat-reports/ird-portal-summary', [VatReportController::class, 'irdPortalSummary'])->middleware('permission:vat_reports.view');
        Route::post('/vat-reports/finalize', [VatReportController::class, 'finalizeSchedule10'])->middleware('permission:vat_reports.finalize');
        Route::post('/vat-reports/settle', [VatReportController::class, 'settleSchedule10'])->middleware('permission:vat_reports.finalize');
        Route::patch('/vat-reports/reference', [VatReportController::class, 'updateReference'])->middleware('permission:vat_reports.finalize');

        // Financial Statements & IRD Annual / Advance Tax Compliance
        Route::get('/reports/trial-balance', [FinancialReportController::class, 'trialBalance'])->middleware('permission:reports.view');
        Route::get('/reports/profit-and-loss', [FinancialReportController::class, 'profitAndLoss'])->middleware('permission:reports.view');
        Route::get('/reports/balance-sheet', [FinancialReportController::class, 'balanceSheet'])->middleware('permission:reports.view');
        Route::get('/reports/cash-flow', [FinancialReportController::class, 'cashFlow'])->middleware('permission:reports.view');
        Route::get('/reports/annex-13', [ComplianceController::class, 'annex13'])->middleware('permission:reports.view');

        Route::get('/advance-tax-installments', [ComplianceController::class, 'advanceTaxIndex'])->middleware('permission:reports.view');
        Route::post('/advance-tax-installments/estimate', [ComplianceController::class, 'updateAdvanceTaxEstimate'])->middleware('permission:vat_reports.finalize');
        Route::post('/advance-tax-installments/{advanceTaxInstallment}/pay', [ComplianceController::class, 'payAdvanceTax'])->middleware('permission:payments.post');

        // Corporate Tax Computation (Form D-03 & Schedules)
        Route::get('/tax-computation', [ComplianceController::class, 'taxComputation'])->middleware('permission:reports.view');
        Route::post('/tax-computation', [ComplianceController::class, 'saveTaxComputation'])->middleware('permission:vat_reports.finalize|journals.post');

        // IRD Filing Email Reminders (BS 15th & 20th before 25th deadline)
        Route::get('/ird-reminders', [ComplianceController::class, 'remindersIndex'])->middleware('permission:vat_reports.view|settings.view');
        Route::post('/ird-reminders/send-now', [ComplianceController::class, 'sendReminderNow'])->middleware('permission:vat_reports.finalize|settings.manage');

        // Bank Statements & Bank Reconciliation (BRS)
        Route::get('/bank-statements', [BankReconciliationController::class, 'index'])->middleware('permission:reconciliation.view');
        Route::post('/bank-statements', [BankReconciliationController::class, 'store'])->middleware('permission:reconciliation.manage');
        Route::get('/bank-statements/unmatched-book-lines', [BankReconciliationController::class, 'unmatchedBookLines'])->middleware('permission:reconciliation.view');
        Route::get('/bank-statements/{bankStatement}', [BankReconciliationController::class, 'show'])->middleware('permission:reconciliation.view');
        Route::post('/bank-statements/{bankStatement}/auto-match', [BankReconciliationController::class, 'autoMatch'])->middleware('permission:reconciliation.manage');
        Route::post('/bank-statements/{bankStatement}/finalize', [BankReconciliationController::class, 'finalize'])->middleware('permission:reconciliation.manage');
        Route::post('/bank-statement-lines/{bankStatementLine}/match', [BankReconciliationController::class, 'matchLine'])->middleware('permission:reconciliation.manage');
        Route::post('/bank-statement-lines/{bankStatementLine}/unmatch', [BankReconciliationController::class, 'unmatchLine'])->middleware('permission:reconciliation.manage');
        Route::post('/bank-statement-lines/{bankStatementLine}/adjust', [BankReconciliationController::class, 'adjustLine'])->middleware('permission:reconciliation.manage');

        // Fixed Assets Register & ITA 2058 Schedule 2 Pool Depreciation
        Route::get('/fixed-assets', [FixedAssetController::class, 'index'])->middleware('permission:assets.view');
        Route::post('/fixed-assets', [FixedAssetController::class, 'store'])->middleware('permission:assets.manage');
        Route::post('/fixed-assets/{fixedAsset}/dispose', [FixedAssetController::class, 'dispose'])->middleware('permission:assets.manage');
        Route::post('/fixed-assets/pool-balance', [FixedAssetController::class, 'updatePoolBalance'])->middleware('permission:assets.manage');
        Route::post('/fixed-assets/depreciate', [FixedAssetController::class, 'postDepreciation'])->middleware('permission:assets.manage');
        Route::get('/fixed-assets/schedule-2', [FixedAssetController::class, 'schedule2'])->middleware('permission:assets.view');

        // Employees, Contracts & Configurable Nepal Payroll Settings
        Route::get('/employees', [EmployeeController::class, 'index'])->middleware('permission:employees.view');
        Route::post('/employees', [EmployeeController::class, 'store'])->middleware('permission:employees.manage');
        Route::get('/employees/{employee}', [EmployeeController::class, 'show'])->middleware('permission:employees.view');
        Route::put('/employees/{employee}', [EmployeeController::class, 'update'])->middleware('permission:employees.manage');
        Route::post('/employees/{employee}/tax-declarations', [EmployeeController::class, 'storeTaxDeclaration'])->middleware('permission:employees.manage');

        Route::get('/employment-contracts', [EmployeeController::class, 'contractsIndex'])->middleware('permission:employees.view');
        Route::post('/employment-contracts', [EmployeeController::class, 'storeContract'])->middleware('permission:employees.manage');
        Route::put('/employment-contracts/{employmentContract}', [EmployeeController::class, 'updateContract'])->middleware('permission:employees.manage');
        Route::delete('/employment-contracts/{employmentContract}', [EmployeeController::class, 'destroyContract'])->middleware('permission:employees.manage');
        Route::get('/employment-contracts/{employmentContract}/document', [EmployeeController::class, 'contractDocument'])->middleware('permission:employees.view');

        Route::get('/payroll-tax-slabs', [EmployeeController::class, 'slabsIndex'])->middleware('permission:employees.view|payroll.view');
        Route::post('/payroll-tax-slabs', [EmployeeController::class, 'storeSlab'])->middleware('permission:employees.manage|payroll.manage');
        Route::put('/payroll-tax-slabs/{payrollTaxSlab}', [EmployeeController::class, 'updateSlab'])->middleware('permission:employees.manage|payroll.manage');
        Route::get('/payroll-statutory-configs', [EmployeeController::class, 'statutoryConfigsIndex'])->middleware('permission:employees.view|payroll.view');
        Route::put('/payroll-statutory-configs/{payrollStatutoryConfig}', [EmployeeController::class, 'updateStatutoryConfig'])->middleware('permission:employees.manage|payroll.manage');

        // Attendance & Timesheets
        Route::get('/attendance', [AttendanceController::class, 'index'])->middleware('permission:attendance.view');
        Route::post('/attendance', [AttendanceController::class, 'store'])->middleware('permission:attendance.manage');
        Route::post('/attendance/approve', [AttendanceController::class, 'approve'])->middleware('permission:attendance.manage');

        // Monthly Payroll, Disbursements, Statutory Deposits, Final Settlements & Reports
        Route::get('/payroll-runs', [PayrollController::class, 'runsIndex'])->middleware('permission:payroll.view');
        Route::post('/payroll-runs', [PayrollController::class, 'storeRun'])->middleware('permission:payroll.manage');
        Route::get('/payroll-runs/{payrollRun}', [PayrollController::class, 'showRun'])->middleware('permission:payroll.view');
        Route::post('/payroll-runs/{payrollRun}/approve', [PayrollController::class, 'approveRun'])->middleware('permission:payroll.approve');
        Route::post('/payroll-runs/{payrollRun}/reverse', [PayrollController::class, 'reverseRun'])->middleware('permission:payroll.approve');
        Route::post('/payroll-items/{payrollItem}/pay', [PayrollController::class, 'payItem'])->middleware('permission:payroll.pay');
        Route::post('/payroll-payments/{payrollPayment}/reverse', [PayrollController::class, 'reversePayment'])->middleware('permission:payroll.pay');

        Route::get('/payroll-deposits', [PayrollController::class, 'depositsIndex'])->middleware('permission:payroll.view');
        Route::post('/payroll-deposits', [PayrollController::class, 'storeDeposit'])->middleware('permission:payroll.pay');

        Route::get('/final-settlements', [PayrollController::class, 'settlementsIndex'])->middleware('permission:payroll.view');
        Route::post('/final-settlements', [PayrollController::class, 'storeSettlement'])->middleware('permission:payroll.approve');

        Route::get('/payroll-reports/{reportType}', [PayrollController::class, 'reports'])->middleware('permission:payroll.view');

        // Expense Reimbursements & Director Personal Payments (IRD Compliant)
        Route::get('/expense-claims', [ExpenseClaimController::class, 'index'])->middleware('permission:reimbursements.view');
        Route::post('/expense-claims', [ExpenseClaimController::class, 'store'])->middleware('permission:reimbursements.create');
        Route::post('/expense-claims/{expenseClaim}/approve', [ExpenseClaimController::class, 'approve'])->middleware('permission:reimbursements.approve');
        Route::post('/expense-claims/{expenseClaim}/reverse', [ExpenseClaimController::class, 'reverse'])->middleware('permission:reimbursements.approve');
        Route::post('/expense-claims/{expenseClaim}/settle', [ExpenseClaimController::class, 'settle'])->middleware('permission:reimbursements.pay');
        Route::post('/expense-claim-settlements/{expenseClaimSettlement}/reverse', [ExpenseClaimController::class, 'reverseSettlement'])->middleware('permission:reimbursements.pay');

        // Bills Archive & Password-Protected Client Bill Sharing
        Route::get('/bills-archive', [BillShareController::class, 'archive'])->middleware('permission:bills.view_archive');
        Route::get('/shared-bills', [BillShareController::class, 'sharedBillsIndex'])->middleware('permission:bills.view_archive|bills.share|sales.view');
        Route::post('/shared-bills', [BillShareController::class, 'storeSharedBill'])->middleware('permission:bills.share');
        Route::delete('/shared-bills/{sharedBill}', [BillShareController::class, 'destroySharedBill'])->middleware('permission:bills.share');
        Route::post('/bill-shares', [BillShareController::class, 'storeShare'])->middleware('permission:bills.share');
        Route::post('/bill-shares/{billShare}/rotate-password', [BillShareController::class, 'rotatePassword'])->middleware('permission:bills.share');
        Route::post('/bill-shares/{billShare}/revoke', [BillShareController::class, 'revoke'])->middleware('permission:bills.share');

        // Document Attachments
        Route::get('/attachments', [AttachmentController::class, 'index'])->middleware('permission:audit_logs.view|employees.view|payroll.view|sales.view|purchases.view|vat_reports.view|reimbursements.view|reconciliation.view|bills.view_archive');
        Route::post('/attachments', [AttachmentController::class, 'store'])->middleware('permission:sales.create|purchases.create|payments.post|journals.create|employees.manage|payroll.pay|vat_reports.finalize|reimbursements.create|reconciliation.manage|bills.share');
        Route::get('/attachments/{attachment}/view', [AttachmentController::class, 'view'])->middleware('permission:sales.view|purchases.view|payments.view|journals.view|employees.view|payroll.view|vat_reports.view|reimbursements.view|reconciliation.view|bills.view_archive');
        Route::get('/attachments/{attachment}/download', [AttachmentController::class, 'download'])->middleware('permission:sales.view|purchases.view|payments.view|journals.view|employees.view|payroll.view|vat_reports.view|reimbursements.view|reconciliation.view|bills.view_archive');
        Route::delete('/attachments/{attachment}', [AttachmentController::class, 'destroy'])->middleware('permission:sales.create|purchases.create|payments.post|journals.create|employees.manage|payroll.pay|vat_reports.finalize|reimbursements.create|reconciliation.manage|bills.share');

        // Audit Logs
        Route::get('/audit-logs', [AuditLogController::class, 'index'])->middleware('permission:audit_logs.view');
    });
});
