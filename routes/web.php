<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\DocMprController; 
use App\Http\Controllers\MprController;
use App\Http\Controllers\DivHrController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\PurItemsController;
use App\Http\Controllers\TrainingController;
use App\Http\Controllers\SystemAdminAccountController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

// MASTER CONTROL ROUTES (PROTECTED - ONLY IT ADMINS)
Route::middleware(['auth', 'area:it', 'approver'])->group(function () {
    Route::get('/master-users', [\App\Http\Controllers\MasterUserController::class, 'index'])->name('master.users.index');
    Route::post('/master-users/reset', [\App\Http\Controllers\MasterUserController::class, 'resetPassword'])->name('master.users.reset');
});

// ====================================================

// ====================================================
// 1. GUEST ROUTES
// ====================================================
Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->name('login.post')->middleware('throttle:5,1');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// A stray GET /logout (typed URL, old bookmark, browser prefetch) used to blow up with a
// 405 page. Logging out stays POST + CSRF; a GET just sends the visitor on their way.
Route::get('/logout', function () {
    return auth()->check() ? redirect('/') : redirect()->route('login');
});


// ====================================================
// 2. PROTECTED ROUTES (LOGGED IN USERS)
// ====================================================
Route::middleware('auth')->group(function () {

    // ====================================================
    // AI Assistant Chat Route (Protected - Logged in users)
    // ====================================================
    Route::post('/api/ai/chat', [\App\Http\Controllers\Ai\AiChatController::class, 'chat'])->name('api.ai.chat');
    Route::post('/api/ai/toggle', [\App\Http\Controllers\Ai\AiChatController::class, 'toggle'])->name('api.ai.toggle');
    Route::get('/api/ai/status', [\App\Http\Controllers\Ai\AiChatController::class, 'status'])->name('api.ai.status');

    Route::get('/godmode/takeover/{id}', [\App\Http\Controllers\GodModeController::class, 'impersonate'])->name('godmode.takeover');
    Route::get('/godmode/return', [\App\Http\Controllers\GodModeController::class, 'leaveImpersonation'])->name('godmode.return');
    Route::get('/godmode', function() { return view('godmode.index'); })->name('godmode.index');

    // RDWIS Dynamic Settings Routes
    Route::get('/admin/settings', function() { return redirect()->route('admin.settings.financial'); })->name('admin.settings.index');
    Route::get('/admin/settings/financial', [\App\Http\Controllers\AdminSettingsController::class, 'financialSettings'])->name('admin.settings.financial');
    Route::post('/admin/settings/financial', [\App\Http\Controllers\AdminSettingsController::class, 'updateFinancialSettings'])->name('admin.settings.financial.update');
    
    Route::get('/admin/settings/workflows', [\App\Http\Controllers\AdminSettingsController::class, 'workflowSettings'])->name('admin.settings.workflows');
    Route::post('/admin/settings/workflows', [\App\Http\Controllers\AdminSettingsController::class, 'updateWorkflowSettings'])->name('admin.settings.workflows.update');
    
    Route::get('/admin/settings/workflows-mpr', [\App\Http\Controllers\AdminSettingsController::class, 'mprWorkflowSettings'])->name('admin.settings.workflows_mpr');
    Route::post('/admin/settings/workflows-mpr', [\App\Http\Controllers\AdminSettingsController::class, 'updateMprWorkflowSettings'])->name('admin.settings.workflows_mpr.update');
    
    Route::get('/admin/settings/workflows-hr', [\App\Http\Controllers\AdminSettingsController::class, 'hrWorkflowSettings'])->name('admin.settings.workflows_hr');
    Route::post('/admin/settings/workflows-hr', [\App\Http\Controllers\AdminSettingsController::class, 'updateHrWorkflowSettings'])->name('admin.settings.workflows_hr.update');

    // User Quick Remarks (Custom shortcuts for Purchase and Contract Cases)
    Route::get('/user-quick-remarks', [\App\Http\Controllers\UserQuickRemarkController::class, 'index'])->name('user.quick-remarks.index');
    Route::post('/user-quick-remarks', [\App\Http\Controllers\UserQuickRemarkController::class, 'store'])->name('user.quick-remarks.store');
    Route::put('/user-quick-remarks/{id}', [\App\Http\Controllers\UserQuickRemarkController::class, 'update'])->name('user.quick-remarks.update');
    Route::delete('/user-quick-remarks/{id}', [\App\Http\Controllers\UserQuickRemarkController::class, 'destroy'])->name('user.quick-remarks.destroy');

    // User Case Draft Remarks (Private per user)
    Route::post('/draft-remarks/save', [\App\Http\Controllers\UserCaseDraftRemarkController::class, 'save'])->name('draft-remarks.save');
    Route::post('/draft-remarks/clear', [\App\Http\Controllers\UserCaseDraftRemarkController::class, 'clear'])->name('draft-remarks.clear');
    Route::get('/draft-remarks/get', [\App\Http\Controllers\UserCaseDraftRemarkController::class, 'get'])->name('draft-remarks.get');

    // Department Scope Switcher (All Departments vs My Department)
    Route::post('/user/toggle-scope', [\App\Http\Controllers\DepartmentScopeController::class, 'toggleScope'])->name('user.toggle_scope');

    Route::get('/debug-user', function () {
        $u = Auth::user();

        $rawArea = (string) ($u?->acc_untarea ?? '');
        $rawAuth = (string) ($u?->acc_auth ?? '');

        return response()->json([
            'acc_id' => $u?->acc_id,
            'acc_username' => $u?->acc_username,
            'acc_status' => $u?->acc_status,
            'acc_unt_id' => $u?->acc_unt_id,
            'acc_level' => $u?->acc_level,
            'acc_untarea_raw' => $rawArea,
            'acc_untarea_norm' => strtolower(trim($rawArea)),
            'acc_auth_raw' => $rawAuth,
            'acc_auth_norm' => strtolower(trim($rawAuth)),
            'isSORD' => method_exists($u, 'isSORD') ? $u->isSORD() : null,
            'isDivision' => method_exists($u, 'isDivision') ? $u->isDivision() : null,
        ]);
    })->name('debug.user');

    Route::get('/password/change', [AuthController::class, 'showChangePasswordForm'])->name('password.change');
    Route::post('/password/change', [AuthController::class, 'changePassword'])->name('password.update');

    // Universal Attachment Management Routes
    Route::post('/universal-attachment/upload', [\App\Http\Controllers\AttachmentController::class, 'upload'])
        ->name('universal.attachment.upload');
    Route::get('/universal-attachment/{module}/{id}/view', [\App\Http\Controllers\AttachmentController::class, 'view'])
        ->name('universal.attachment.view');
    Route::post('/universal-attachment/{module}/{id}/delete', [\App\Http\Controllers\AttachmentController::class, 'delete'])
        ->name('universal.attachment.delete');
    Route::post('/universal-attachment/{module}/{id}/replace', [\App\Http\Controllers\AttachmentController::class, 'replace'])
        ->name('universal.attachment.replace');

    // Contract Case Custom Attachment Upload Route
    Route::post('/contract-cases/{id}/attachments', [\App\Http\Controllers\ContractCaseAttachmentController::class, 'store'])
        ->name('contract-cases.attachments.store');

    Route::middleware('force_password_change')->group(function () {
        Route::get('/contract-cases/{id}/print', [\App\Http\Controllers\ContractCaseController::class, 'printCase'])
            ->whereNumber('id')->name('contract-cases.print');
        Route::get('/contract-cases/{id}/projects/{headId}/panel', [\App\Http\Controllers\ContractCaseController::class, 'projectPanel'])
            ->whereNumber(['id', 'headId'])->name('contract-cases.project-panel');

        //  Module Routes (Step 3: Case File UI & Progress Tracker)
        Route::prefix('')->name('.')->group(function () {
            Route::get('/cases/{caseId}/tab', [\App\Http\Controllers\\CaseFileController::class, 'index'])->name('case-file.index');
            Route::get('/forms/{formId}', [\App\Http\Controllers\\CaseFileController::class, 'showForm'])->name('forms.show');
            Route::put('/forms/{formId}', [\App\Http\Controllers\\CaseFileController::class, 'updateForm'])->name('forms.update');
            Route::post('/forms/{formId}/refresh', [\App\Http\Controllers\\CaseFileController::class, 'refreshLive'])->name('forms.refresh');
            Route::post('/forms/{formId}/submit', [\App\Http\Controllers\\CaseFileController::class, 'submitForm'])->name('forms.submit');
            Route::post('/forms/{formId}/pending-action', [\App\Http\Controllers\\CaseFileController::class, 'pendingAction'])->name('forms.pending-action');
            Route::post('/cases/{caseId}/milestones', [\App\Http\Controllers\\CaseFileController::class, 'updateMilestone'])->name('milestones.update');
            Route::put('/cases/{caseId}/project-extras', [\App\Http\Controllers\\CaseFileController::class, 'updateProjectExtras'])->name('project-extras.update');
            Route::get('/forms/{formId}/pdf', [\App\Http\Controllers\\CaseFileController::class, 'downloadFormPdf'])->name('forms.pdf');
            Route::get('/cases/{caseId}/pdf-dossier', [\App\Http\Controllers\\CaseFileController::class, 'downloadCaseDossier'])->name('cases.pdf-dossier');
            Route::get('/settings', [\App\Http\Controllers\\SettingsController::class, 'index'])->name('settings')->middleware('area:hr,nrdi,rdw');
            Route::post('/settings', [\App\Http\Controllers\\SettingsController::class, 'update'])->name('settings.update')->middleware('area:hr,nrdi,rdw');
        });

        Route::get('/', function () {
            $u = Auth::user();
            if (method_exists($u, 'isSORD') && $u->isSORD()) {
                return redirect()->route('sord.dashboard');
            }

            if (method_exists($u, 'isMyDepartmentMode') && $u->isMyDepartmentMode()) {
                return redirect()->route('dashboard');
            }

            if (method_exists($u, 'isDlog') && $u->isDlog()) {
                return redirect()->route('nrdi.dashboard');
            }

            $area = strtolower(trim((string) ($u?->acc_untarea ?? '')));

            return match ($area) {
                'hr' => redirect()->route('hr.dashboard'), // HR lands on dedicated HR Dashboard
                'fin' => redirect()->route('fin.dashboard'), // High-level Fin lands on Finance Dashboard
                'it' => redirect()->route('admin.dashboard'),
                'nrdi' => redirect()->route('nrdi.dashboard'),
                'rdw' => redirect()->route('nrdi.dashboard'), // MD lands on HQ Dashboard
                'hqs' => redirect()->route('nrdi.dashboard'), // DDG lands on HQ Dashboard
                'log', 'dlog' => redirect()->route('nrdi.dashboard'), // DLOG lands on HQ Dashboard
                'proc', 'prc' => redirect()->route('nrdi.procurement.purchase_cases.index'), // DProc lands on Procurement Scrutiny Hub
                default => redirect()->route('dashboard'),
            };
        });

        Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])
            ->name('dashboard')
            ->middleware('area:prj,rdwprj');
            
        Route::get('/dashboard/data', [\App\Http\Controllers\DashboardController::class, 'divisionData'])
            ->name('dashboard.data.div')
            ->middleware('area:prj,rdwprj');

        // ====================================================
        // SHARED PURCHASE SCRUTINY, REPORTS & IT/RFQ ROUTES
        // (Universally accessible by Procurement, Finance, HQ & Division)
        // ====================================================
        Route::get('/purchase/case/{id}/minute-view', [PurchaseController::class, 'minuteView'])->name('purchase.minute_view');
        Route::get('/purchase/case/{id}/case-detail', [PurchaseController::class, 'caseDetail'])->name('purchase.case_detail');
        Route::get('/purchase/case/{id}/market-research', [PurchaseController::class, 'marketResearch'])->name('purchase.market_research');
        Route::get('/purchase/case/{id}/cs-formal', [PurchaseController::class, 'csFormal'])->name('purchase.cs_formal');
        Route::post('/purchase/case/{id}/cs-formal/save', [PurchaseController::class, 'saveCsFormal'])->name('purchase.cs_formal.save');
        Route::get('/purchase/case/{id}/it-annex', [PurchaseController::class, 'itAnnex'])->name('purchase.it_annex');
        Route::post('/purchase/case/{id}/it-letter/create', [PurchaseController::class, 'createItLetter'])->name('purchase.it_letter.create');
        Route::post('/purchase/case/{id}/it-letter/save', [PurchaseController::class, 'saveItLetter'])->name('purchase.it_letter.save');
        Route::get('/purchase/quote-attachment/{id}/view', [PurchaseController::class, 'viewQuoteAttachment'])->name('purchase.quote_attachment.view');
        Route::get('/purchase/quote-attachment/{id}/download', [PurchaseController::class, 'downloadQuoteAttachment'])->name('purchase.quote_attachment.download');
        Route::get('/purchase/quote-attachment/{id}/diagnose', [PurchaseController::class, 'diagnoseQuoteAttachment'])->name('purchase.quote_attachment.diagnose');
        Route::get('/get-last-minute/{headId}', [PurchaseController::class, 'getLastMinute'])->name('get.last.minute');
        Route::get('/get-next-minute/{headId}', [PurchaseController::class, 'getNextMinuteNumber'])->name('get.next.minute');
        Route::get('/minute-sheet', function () { return view('purchase.new_case.minutesheet'); })->name('minutesheet');
        Route::get('/print-minute', function () { return view('purchase.new_case.print_minute'); })->name('purchase.new_case.print_minute');
        Route::post('/purchase-cases-new/{id}/toggle-mtss', [\App\Http\Controllers\PurchaseCaseController::class, 'toggleMtss'])->name('purchase_cases_new.toggle_mtss_direct');

        // Universal Project Financial View Route (Full Page)
        Route::get('/project/{id}/financial-view', [ProjectController::class, 'financialView'])->name('projects.financial_view');
        Route::get('/project/{id}/financial-view-page', [ProjectController::class, 'financialView'])->name('projects.financial-view');
        Route::get('/project/{id}/print-financial-summary', [ProjectController::class, 'printFinancialSummary'])->name('projects.print_financial_summary');
        Route::get('/project/{id}/print-fundings-milestones', [ProjectController::class, 'printFundingsMilestones'])->name('projects.print_fundings_milestones');
        Route::get('/openprojectdetails/{id}/financial-view', [ProjectController::class, 'financialView']);

        Route::get('/sord/dashboard', [\App\Http\Controllers\DashboardController::class, 'sord'])
            ->name('sord.dashboard')
            ->middleware('area:rdwprj,rdw');

        Route::get('/hr/dashboard', [\App\Http\Controllers\DashboardController::class, 'hrDashboard'])
            ->name('hr.dashboard')
            ->middleware('area:hr,nrdi,hqs,rdw');

        // HR Modules Under Development (Navy Civilians, PN Officers, PN CPO/Sailors)
        Route::get('/hr/navy-civilians', function() {
            return view('hr.under_development', [
                'title' => 'Navy Civilians',
                'category' => 'Civilian Personnel Management',
                'description' => 'Navy Civilians personnel rosters, service records, and civilian establishment listings are currently under active development.'
            ]);
        })->name('hr.navy_civilians');

        Route::get('/hr/pn-officers', function() {
            return view('hr.under_development', [
                'title' => 'PN Officers',
                'category' => 'Naval Officers Roster',
                'description' => 'PN Officers posted strength, ranks, branches, and establishment details module is currently under active development.'
            ]);
        })->name('hr.pn_officers');

        Route::get('/hr/pn-sailors', function() {
            return view('hr.under_development', [
                'title' => 'PN CPO / Sailors',
                'category' => 'Naval Sailors & CPOs',
                'description' => 'PN CPO / Sailors rosters, rates, branches, and postings management module is currently under active development.'
            ]);
        })->name('hr.pn_sailors');

        Route::prefix('nrdi')->middleware('area:nrdi,rdw,hqs,proc,prc,fin,hr,prj,rdwprj,it,log,dlog')->name('nrdi.')->group(function () {
            Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'nrdiDashboard'])->name('dashboard');
            Route::get('/dashboard-data', [\App\Http\Controllers\DashboardController::class, 'nrdiDashboardData'])->name('dashboard.data');
            // Redirect old routes to modern hubs
            Route::get('/contract-cases', function() {
                return redirect()->route('nrdi.contract_cases_new.index');
            })->name('contract_cases.index');
            
            Route::get('/purchase-cases', function() {
                return redirect()->route('nrdi.purchase_cases_new.index');
            })->name('purchase_cases.index');
            Route::get('/purchase-cases/{id}', [\App\Http\Controllers\PurchaseApprovalController::class, 'show'])->name('purchase_cases.show');
            Route::post('/purchase-cases/{id}/action', [\App\Http\Controllers\PurchaseApprovalController::class, 'action'])->name('purchase_cases.action');
            Route::post('/purchase-cases/{id}/cancel', [\App\Http\Controllers\PurchaseApprovalController::class, 'cancel'])->name('purchase_cases.cancel');

            // Director Procurement Specialized Routes
            Route::prefix('procurement')->name('procurement.')->group(function () {
                Route::get('/dashboard', [\App\Http\Controllers\ProcurementDashboardController::class, 'index'])->name('purchase_cases.index');
                Route::get('/case/{id}', [\App\Http\Controllers\ProcurementDashboardController::class, 'show'])->name('purchase_cases.show');
                Route::post('/case/{id}/close', [\App\Http\Controllers\ProcurementDashboardController::class, 'closeCase'])->name('purchase_cases.close');
                
                // Dedicated Procurement Reports (Custom Inventory & Assets, Purchase Cases by Firms, etc.)
                Route::get('/reports', [\App\Http\Controllers\ProcurementReportsController::class, 'index'])->name('reports.index');
                Route::get('/reports/data', [\App\Http\Controllers\ProcurementReportsController::class, 'getReportData'])->name('reports.data');
                Route::get('/reports/export', [\App\Http\Controllers\ProcurementReportsController::class, 'exportExcel'])->name('reports.export');
            });

            // Firms Search, Registration, and Directory Routes
            Route::prefix('firms')->name('firms.')->group(function () {
                Route::get('/', function() {
                    return redirect()->route('nrdi.firms.list');
                })->name('index');
                Route::get('/list', [\App\Http\Controllers\FirmController::class, 'list'])->name('list');
                Route::post('/store', [\App\Http\Controllers\FirmController::class, 'store'])->name('store');
                Route::get('/data', [\App\Http\Controllers\FirmController::class, 'searchData'])->name('data');
                Route::get('/{id}', [\App\Http\Controllers\FirmController::class, 'show'])->name('show');
            });

            // Director Finance Specialized Routes
            Route::prefix('finance')->name('finance.')->group(function () {
                Route::get('/purchase-cases', function() {
                    return redirect()->route('nrdi.purchase_cases_new.finance.index');
                })->name('purchase_cases.index');
                Route::get('/case/{id}', [\App\Http\Controllers\FinanceDashboardController::class, 'show'])->name('purchase_cases.show');
            });

            // --- NEW DUPLICATED ROUTES FOR PURCHASE AND CONTRACT CASES ---
            Route::prefix('purchase-cases-new')->name('purchase_cases_new.')->group(function () {
                Route::get('/', [\App\Http\Controllers\PurchaseCaseController::class, 'index'])->name('index');

                Route::prefix('procurement')->name('procurement.')->group(function () {
                    Route::get('/', [\App\Http\Controllers\PurchaseProcurementController::class, 'index'])->name('index');
                    Route::get('/{id}', [\App\Http\Controllers\PurchaseProcurementController::class, 'show'])->name('show');
                });

                Route::prefix('finance')->name('finance.')->group(function () {
                    Route::get('/', [\App\Http\Controllers\PurchaseFinanceController::class, 'index'])->name('index');
                    Route::get('/{id}', [\App\Http\Controllers\PurchaseFinanceController::class, 'show'])->name('show');
                });

                // RFQ Letter Template Editor (standalone — not per-case)
                Route::get('/it-template', [\App\Http\Controllers\PurchaseController::class, 'itTemplate'])->name('it_template');
                Route::post('/it-template/save', [\App\Http\Controllers\PurchaseController::class, 'saveItTemplate'])->name('it_template.save');

                // Wildcard routes must come last
                Route::get('/{id}/print', [\App\Http\Controllers\PurchaseCaseController::class, 'printCase'])->name('print');
                Route::get('/{id}', [\App\Http\Controllers\PurchaseCaseController::class, 'show'])->name('show');
                Route::post('/{id}/action', [\App\Http\Controllers\PurchaseCaseController::class, 'action'])->name('action');
                Route::post('/{id}/reverse', [\App\Http\Controllers\PurchaseCaseController::class, 'reverse'])->name('reverse');
                Route::post('/{id}/toggle-mtss', [\App\Http\Controllers\PurchaseCaseController::class, 'toggleMtss'])->name('toggle_mtss');
                // Common Scrutiny Reports (Accessible by all modules)
                Route::get('/case/{id}/case-detail', [\App\Http\Controllers\PurchaseController::class, 'caseDetail']);
                Route::get('/case/{id}/market-research', [\App\Http\Controllers\PurchaseController::class, 'marketResearch']);
                Route::get('/case/{id}/cs-formal', [\App\Http\Controllers\PurchaseController::class, 'csFormal']);
                Route::post('/case/{id}/cs-formal/save', [\App\Http\Controllers\PurchaseController::class, 'saveCsFormal']);
                Route::get('/case/{id}/it-annex', [\App\Http\Controllers\PurchaseController::class, 'itAnnex']);
                Route::post('/case/{id}/it-letter/save', [\App\Http\Controllers\PurchaseController::class, 'saveItLetter']);
            });

            Route::get('/contract-cases-new', [\App\Http\Controllers\ContractCaseController::class, 'index'])->name('contract_cases_new.index');

            Route::get('/projects', [ProjectController::class, 'nrdiIndex'])->name('projects.index');
            Route::get('/projects/{id}', [ProjectController::class, 'nrdiShow'])->name('projects.show');
        });

        // --- DIVISION CONTRACT CASE ROUTES ---
        Route::prefix('division')->middleware('area:prj,rdwprj')->group(function () {
            Route::get('/contract-cases', [\App\Http\Controllers\Division\ContractCaseController::class, 'index'])
                ->name('division.contract-cases.index');
            Route::get('/contract-cases/create', [\App\Http\Controllers\Division\ContractCaseController::class, 'create'])
                ->name('division.contract-cases.create');
            Route::get('/contract-cases/employee-contract/{empId}', [\App\Http\Controllers\Division\ContractCaseController::class, 'getEmployeeContractDetails'])
                ->name('division.contract-cases.employee-contract');
            Route::get('/contract-cases/{id}', [\App\Http\Controllers\Division\ContractCaseController::class, 'show'])
                ->name('division.contract-cases.show');
            Route::get('/contract-cases/{id}/edit', [\App\Http\Controllers\Division\ContractCaseController::class, 'edit'])
                ->name('division.contract-cases.edit');
            Route::put('/contract-cases/{id}', [\App\Http\Controllers\Division\ContractCaseController::class, 'update'])
                ->name('division.contract-cases.update');
            Route::post('/contract-cases', [\App\Http\Controllers\Division\ContractCaseController::class, 'store'])
                ->name('division.contract-cases.store');
            Route::post('/contract-cases/{id}/release', [\App\Http\Controllers\Division\ContractCaseController::class, 'release'])
                ->name('division.contract-cases.release');
            Route::post('/contract-cases/{id}/forward', [\App\Http\Controllers\Division\ContractCaseController::class, 'forward'])
                ->name('division.contract-cases.forward');
            Route::post('/contract-cases/{id}/cancel', [\App\Http\Controllers\Division\ContractCaseController::class, 'cancel'])
                ->name('division.contract-cases.cancel');

            // --- DIVISION ATTENDANCE ROUTES ---
            Route::get('/attendance', [AttendanceController::class, 'index'])
                ->name('division.attendance');
            Route::post('/attendance/save', [AttendanceController::class, 'save'])
                ->name('division.attendance.save')
                ->middleware('approver');
            Route::get('/attendance/oneday', [AttendanceController::class, 'oneday'])
                ->name('division.attendance.oneday');
            Route::get('/attendance/summary', [AttendanceController::class, 'summary'])
                ->name('division.attendance.summary');
            Route::get('/attendance/day-details', [AttendanceController::class, 'dayDetails'])
                ->name('division.attendance.day_details');
            Route::post('/attendance/save-remark', [AttendanceController::class, 'saveRemark'])
                ->name('division.attendance.save_remark');
            Route::post('/attendance/bulk-action', [AttendanceController::class, 'bulkAction'])
                ->name('division.attendance.bulk_action')
                ->middleware('approver');
            Route::post('/attendance/generate-sheet', [AttendanceController::class, 'generateSheet'])
                ->name('division.attendance.generate_sheet')
                ->middleware('approver');
        });

        // --- HR ATTENDANCE LOCK HUB (unlock days + official holidays) ---
        // HR only: these screens open locked attendance against a case file and
        // declare the holidays that salary treats as non-working days.
        Route::prefix('hr/attendance')
            ->name('hr.attendance.')
            ->middleware('area:hr,it')
            ->group(function () {
                Route::get('/unlock', [\App\Http\Controllers\HR\AttendanceLockController::class, 'unlockList'])->name('unlock_list');
                Route::post('/unlock/bulk', [\App\Http\Controllers\HR\AttendanceLockController::class, 'bulkUnlock'])->name('bulk_unlock');
                Route::post('/unlock/{unlockId}/relock', [\App\Http\Controllers\HR\AttendanceLockController::class, 'relockUnlock'])
                    ->whereNumber('unlockId')->name('relock');
                Route::get('/unlock/{empId}', [\App\Http\Controllers\HR\AttendanceLockController::class, 'unlockEmployee'])->name('unlock_employee');
                Route::post('/unlock/{empId}', [\App\Http\Controllers\HR\AttendanceLockController::class, 'saveUnlockDay'])->name('save_unlock_day');

                Route::get('/holidays', [\App\Http\Controllers\HR\AttendanceLockController::class, 'holidays'])->name('holidays');
                Route::post('/holidays', [\App\Http\Controllers\HR\AttendanceLockController::class, 'storeHoliday'])->name('holidays.store');
                Route::post('/holidays/{holidayId}/withdraw', [\App\Http\Controllers\HR\AttendanceLockController::class, 'destroyHoliday'])
                    ->whereNumber('holidayId')->name('holidays.withdraw');
            });

        // --- HR CONTRACT CASE ROUTES & REPORTS ---
        Route::prefix('hr')->middleware('area:hr,prj,rdwprj,hqs,rdw,nrdi,it')->group(function () {
            // HR Attendance Route
            Route::get('/attendance', [AttendanceController::class, 'index'])
                ->name('hr.attendance');

            Route::get('/contract-cases', [\App\Http\Controllers\HR\ContractCaseController::class, 'index'])
                ->name('hr.contract-cases.index');
            Route::get('/contract-cases/{id}', [\App\Http\Controllers\HR\ContractCaseController::class, 'show'])
                ->name('hr.contract-cases.show');
            Route::post('/contract-cases/{id}/forward', [\App\Http\Controllers\HR\ContractCaseController::class, 'forward'])
                ->name('hr.contract-cases.forward');
            Route::post('/contract-cases/{id}/approve', [\App\Http\Controllers\HR\ContractCaseController::class, 'approve'])
                ->name('hr.contract-cases.approve');
            Route::post('/contract-cases/{id}/return', [\App\Http\Controllers\HR\ContractCaseController::class, 'return'])
                ->name('hr.contract-cases.return');
            Route::post('/contract-cases/{id}/fulfill', [\App\Http\Controllers\HR\ContractCaseController::class, 'fulfill'])
                ->name('hr.contract-cases.fulfill');
            Route::post('/contract-cases/{id}/add-employee', [\App\Http\Controllers\HR\ContractCaseController::class, 'addEmployee'])
                ->name('hr.contract-cases.add-employee');
            Route::get('/contract-cases/preview-emp-id', [\App\Http\Controllers\HR\ContractCaseController::class, 'previewEmployeeId'])
                ->name('hr.contract-cases.preview-emp-id');
            Route::post('/contract-cases/{id}/reject', [\App\Http\Controllers\HR\ContractCaseController::class, 'reject'])
                ->name('hr.contract-cases.reject');
            Route::post('/contract-cases/{id}/cancel', [\App\Http\Controllers\HR\ContractCaseController::class, 'cancel'])
                ->name('hr.contract-cases.cancel');

            // HR Reports (Single Page like Finance Reports)
            Route::get('/reports', [DivHrController::class, 'hrReportsIndex'])->name('hr.reports.index');
            Route::get('/reports/data', [DivHrController::class, 'hrReportsData'])->name('hr.reports.data');
        });

        // --- FINANCE CONTRACT CASE ROUTES ---
        Route::prefix('finance')->middleware('area:fin')->group(function () {
            Route::get('/contract-cases', [\App\Http\Controllers\Finance\ContractCaseController::class, 'index'])
                ->name('finance.contract-cases.index');
            Route::get('/contract-cases/{id}', [\App\Http\Controllers\Finance\ContractCaseController::class, 'show'])
                ->name('finance.contract-cases.show');
            Route::post('/contract-cases/{id}/forward', [\App\Http\Controllers\Finance\ContractCaseController::class, 'forward'])
                ->name('finance.contract-cases.forward');
            Route::post('/contract-cases/{id}/approve', [\App\Http\Controllers\Finance\ContractCaseController::class, 'approve'])
                ->name('finance.contract-cases.approve');
            Route::post('/contract-cases/{id}/return', [\App\Http\Controllers\Finance\ContractCaseController::class, 'return'])
                ->name('finance.contract-cases.return');
            Route::post('/contract-cases/{id}/reject', [\App\Http\Controllers\Finance\ContractCaseController::class, 'reject'])
                ->name('finance.contract-cases.reject');
            Route::post('/contract-cases/{id}/cancel', [\App\Http\Controllers\Finance\ContractCaseController::class, 'cancel'])
                ->name('finance.contract-cases.cancel');
        });

        // --- MD CONTRACT CASE ROUTES ---
        Route::prefix('md')->middleware('area:rdw')->group(function () {
            // MPR inbox for MD - only reachable when the MD stage is switched on in settings
            Route::get('/mpr-inbox', [\App\Http\Controllers\MprController::class, 'mdInbox'])->name('md.mpr_inbox');
            Route::get('/contract-cases', [\App\Http\Controllers\MD\ContractCaseController::class, 'index'])
                ->name('md.contract-cases.index');
            Route::get('/contract-cases/{id}', [\App\Http\Controllers\MD\ContractCaseController::class, 'show'])
                ->name('md.contract-cases.show');
            Route::post('/contract-cases/{id}/approve', [\App\Http\Controllers\MD\ContractCaseController::class, 'approve'])
                ->name('md.contract-cases.approve');
            Route::post('/contract-cases/{id}/forward', [\App\Http\Controllers\MD\ContractCaseController::class, 'forward'])
                ->name('md.contract-cases.forward');
            Route::post('/contract-cases/{id}/return', [\App\Http\Controllers\MD\ContractCaseController::class, 'return'])
                ->name('md.contract-cases.return');
            Route::post('/contract-cases/{id}/reject', [\App\Http\Controllers\MD\ContractCaseController::class, 'reject'])
                ->name('md.contract-cases.reject');
        });

        // --- DDG CONTRACT CASE ROUTES ---
        Route::prefix('ddg')->middleware('area:hqs,nrdi')->group(function () {
            Route::get('/contract-cases', [\App\Http\Controllers\DDG\ContractCaseController::class, 'index'])
                ->name('ddg.contract-cases.index');
            Route::get('/contract-cases/{id}', [\App\Http\Controllers\DDG\ContractCaseController::class, 'show'])
                ->name('ddg.contract-cases.show');
            Route::post('/contract-cases/{id}/approve', [\App\Http\Controllers\DDG\ContractCaseController::class, 'approve'])
                ->name('ddg.contract-cases.approve');
            Route::post('/contract-cases/{id}/forward', [\App\Http\Controllers\DDG\ContractCaseController::class, 'forward'])
                ->name('ddg.contract-cases.forward');
            Route::post('/contract-cases/{id}/return', [\App\Http\Controllers\DDG\ContractCaseController::class, 'return'])
                ->name('ddg.contract-cases.return');
            Route::post('/contract-cases/{id}/reject', [\App\Http\Controllers\DDG\ContractCaseController::class, 'reject'])
                ->name('ddg.contract-cases.reject');
        });

        // --- DG CONTRACT CASE ROUTES ---
        Route::prefix('dg')->middleware('area:nrdi')->group(function () {
            Route::get('/contract-cases', [\App\Http\Controllers\DG\ContractCaseController::class, 'index'])
                ->name('dg.contract-cases.index');
            Route::get('/contract-cases/{id}', [\App\Http\Controllers\DG\ContractCaseController::class, 'show'])
                ->name('dg.contract-cases.show');
            Route::post('/contract-cases/{id}/approve', [\App\Http\Controllers\DG\ContractCaseController::class, 'approve'])
                ->name('dg.contract-cases.approve');
            Route::post('/contract-cases/{id}/forward', [\App\Http\Controllers\DG\ContractCaseController::class, 'forward'])
                ->name('dg.contract-cases.forward');
            Route::post('/contract-cases/{id}/return', [\App\Http\Controllers\DG\ContractCaseController::class, 'return'])
                ->name('dg.contract-cases.return');
            Route::post('/contract-cases/{id}/reject', [\App\Http\Controllers\DG\ContractCaseController::class, 'reject'])
                ->name('dg.contract-cases.reject');
        });

        // --- DLOG CONTRACT CASE ROUTES ---
        Route::prefix('dlog')->middleware('area:log,dlog')->group(function () {
            Route::get('/contract-cases', [\App\Http\Controllers\DLOG\ContractCaseController::class, 'index'])
                ->name('dlog.contract-cases.index');
            Route::get('/contract-cases/{id}', [\App\Http\Controllers\DLOG\ContractCaseController::class, 'show'])
                ->name('dlog.contract-cases.show');
            Route::post('/contract-cases/{id}/approve', [\App\Http\Controllers\DLOG\ContractCaseController::class, 'approve'])
                ->name('dlog.contract-cases.approve');
            Route::post('/contract-cases/{id}/forward', [\App\Http\Controllers\DLOG\ContractCaseController::class, 'forward'])
                ->name('dlog.contract-cases.forward');
            Route::post('/contract-cases/{id}/return', [\App\Http\Controllers\DLOG\ContractCaseController::class, 'return'])
                ->name('dlog.contract-cases.return');
            Route::post('/contract-cases/{id}/reject', [\App\Http\Controllers\DLOG\ContractCaseController::class, 'reject'])
                ->name('dlog.contract-cases.reject');
        });

        // --- IT CONTRACT CASE ROUTES ---
        Route::prefix('it')->middleware('area:it')->group(function () {
            Route::get('/contract-cases', [\App\Http\Controllers\IT\ContractCaseController::class, 'index'])
                ->name('it.contract-cases.index');
            Route::get('/contract-cases/{id}', [\App\Http\Controllers\IT\ContractCaseController::class, 'show'])
                ->name('it.contract-cases.show');
            Route::post('/contract-cases/{id}/forward', [\App\Http\Controllers\IT\ContractCaseController::class, 'forward'])
                ->name('it.contract-cases.forward');
            Route::post('/contract-cases/{id}/return', [\App\Http\Controllers\IT\ContractCaseController::class, 'return'])
                ->name('it.contract-cases.return');
            Route::post('/contract-cases/{id}/reject', [\App\Http\Controllers\IT\ContractCaseController::class, 'reject'])
                ->name('it.contract-cases.reject');
        });


        // --- RAISING A PROJECT (SORD / DDPMO) ---
        // Projects are raised by SORD on behalf of a division, so these routes must
        // stay reachable for SORD, who is redirected away from the division pages.
        // Division users are stopped by ProjectPolicy@create (project.create).
        Route::group(['middleware' => ['area:prj,rdwprj']], function () {
            Route::get('/addnewproject', [ProjectController::class, 'create'])
                ->name('addnewproject')
                ->middleware('approver');
            Route::post('/save-project', [ProjectController::class, 'store'])
                ->name('save-project')
                ->middleware('approver');
            Route::post('/project/{id}/save-draft', [ProjectController::class, 'updateDraftProject'])
                ->name('projects.save-draft')
                ->middleware('approver');
            Route::post('/project/{id}/delete-draft', [ProjectController::class, 'deleteDraftProject'])
                ->name('projects.delete-draft')
                ->middleware('approver');
            Route::post('/finalize-project/{id}', [ProjectController::class, 'finalizeProject'])
                ->name('finalize-project')
                ->middleware('approver');
        });

        Route::group([
            'middleware' => [
                \App\Http\Middleware\RedirectIfSord::class,
                'area:prj,rdwprj',
            ],
        ], function () {

        // --- PROJECTS ---
        Route::get('/view-projects', [ProjectController::class, 'index'])->name('view-projects');
        Route::put('/project/{id}/update-details', [ProjectController::class, 'updateDetails'])
            ->name('projects.update-details')
            ->middleware('approver');
        Route::get('/openprojectdetails/{id}', [ProjectController::class, 'show'])->name('projects.show');

        // --- NEW MPR SYSTEM (USING DocMprController) ---
        // (Yeh line replace kar rahi hai purane ProjectController logic ko)
        // MPR runs on the legacy engine (prj.prghistory) with its own movement trail
        Route::get('/project/{id}/view-mpr', [\App\Http\Controllers\MprLegacyController::class, 'view'])->name('mpr.view');
        Route::post('/project/{id}/mpr/action', [\App\Http\Controllers\MprLegacyController::class, 'action'])
            ->name('mpr.action')
            ->middleware('approver');
        Route::get('/project/{id}/mpr-report', [DocMprController::class, 'generateReport'])->name('mpr.report');
        // (the doc-engine MPR writer is retired: prj.prghistory is the single source)

        // Old History Route (Keep if needed for other things)
        Route::get('/projecthistory', [ProjectController::class, 'projectHistory'])->name('projecthistory');

        // Attachments & Milestones (Same as before)
        Route::post('/project/{id}/upload-other', [ProjectController::class, 'storeOtherAttachment'])
            ->name('projects.upload-other')
            ->middleware('approver');
        Route::post('/project/{id}/upload-single', [ProjectController::class, 'uploadSingleAttachment'])
            ->name('projects.upload.single')
            ->middleware('approver');
        Route::get('/attachment/delete/{id}', [ProjectController::class, 'deleteAttachment'])->name('attachment.delete');
        Route::get('/attachment/view/{id}', [ProjectController::class, 'viewAttachment'])->name('attachment.view');
        Route::post('/milestone/mark-complete', [ProjectController::class, 'markMilestoneComplete'])
            ->name('milestone.complete')
            ->middleware('approver');
        Route::get('/project/{id}/add-milestone', [ProjectController::class, 'createMilestone'])
            ->name('projects.add-milestone')
            ->middleware('approver');
        Route::post('/project/{id}/save-milestone', [ProjectController::class, 'storeMilestone'])
            ->name('projects.store-milestone')
            ->middleware('approver');
        Route::get('/project/{id}/spendings', [ProjectController::class, 'projectSpendings'])->name('projects.spendings');

        // --- FINANCE OF PROJECT (Division-level head status with Pcc/CSRF drill-down) ---
        Route::get('/finance-of-project', [\App\Http\Controllers\Division\FinanceOfProjectController::class, 'index'])
            ->name('division.finance-of-project.index');
        Route::get('/finance-of-project/{head_id}/{scope}/{figure}/{subhead?}', [\App\Http\Controllers\Division\FinanceOfProjectController::class, 'drillDown'])
            ->name('division.finance-of-project.drilldown');
        Route::get('/finance-of-project/ajax/projects-by-division/{unit_id?}', [\App\Http\Controllers\Division\FinanceOfProjectController::class, 'getProjectsByDivision'])
            ->name('division.finance-of-project.projects-by-division');

        Route::get('/milestone/{id}/edit', [ProjectController::class, 'editMilestone'])->name('milestone.edit');
        Route::post('/milestone/{id}/update', [ProjectController::class, 'updateMilestone'])
            ->name('milestone.update')
            ->middleware('approver');
        Route::get('/milestone/{id}/certificate', [ProjectController::class, 'viewMilestoneCertificate'])
            ->name('milestone.certificate');
        Route::post('/milestone/{id}/certificate', [ProjectController::class, 'uploadMilestoneCertificate'])
            ->name('milestone.certificate.upload')
            ->middleware('approver');
        Route::match(['get', 'post', 'delete'], '/milestone/{id}/delete', [ProjectController::class, 'deleteMilestone'])
            ->name('milestone.delete')
            ->middleware('approver');
        Route::get('/gantchartpr', function () { return view('projects.gantchartpr'); })->name('gantchartpr');

        // --- PURCHASE & REPORTS (Project area) ---
        Route::get('/purchase/receipts', [\App\Http\Controllers\PurchaseReceiptController::class, 'index'])->name('purchase.receipts.index');
        Route::get('/purchase/receipts/{prt_id}', [\App\Http\Controllers\PurchaseReceiptController::class, 'show'])->name('purchase.receipts.show')->where('prt_id', '[0-9]+');
        Route::post('/purchase/receipts/{prt_id}/finalize', [\App\Http\Controllers\PurchaseReceiptController::class, 'finalizeReceipt'])->name('purchase.receipts.finalize')->where('prt_id', '[0-9]+');
        Route::post('/purchase/receipts/{prt_id}/cancel-draft', [\App\Http\Controllers\PurchaseReceiptController::class, 'cancelDraftReceipt'])->name('purchase.receipts.cancel_draft')->where('prt_id', '[0-9]+');
        Route::get('/purchase/receipts/{prt_id}/acceptance', [\App\Http\Controllers\PurchaseReceiptController::class, 'acceptance'])->name('purchase.receipts.acceptance')->where('prt_id', '[0-9]+');
        Route::get('/purchase/receipts/case/{pcs_id}', [\App\Http\Controllers\PurchaseReceiptController::class, 'create'])->name('purchase.receipts.create');
        Route::post('/purchase/receipts/case/{pcs_id}', [\App\Http\Controllers\PurchaseReceiptController::class, 'store'])->name('purchase.receipts.store');
        Route::post('/purchase/receipts/case/{pcs_id}/cancel', [\App\Http\Controllers\PurchaseReceiptController::class, 'cancelCase'])->name('purchase.receipts.cancel');
        Route::get('/inventory/assets', [\App\Http\Controllers\PurchaseReceiptController::class, 'assetsIndex'])->name('inventory.assets.index');
        Route::post('/inventory/assets/transition/{iac_id}', [\App\Http\Controllers\PurchaseReceiptController::class, 'updateAssetStatus'])->name('inventory.assets.update_status');

        Route::get('/pc-initiation', [\App\Http\Controllers\PurchaseInitiationController::class, 'index'])->name('purchase.initiation.index');
        Route::get('/pc-initiation/case/{id}', [\App\Http\Controllers\PurchaseInitiationController::class, 'show'])->name('purchase.initiation.show');
        Route::post('/pc-initiation/case/{id}/save', [\App\Http\Controllers\PurchaseInitiationController::class, 'save'])->name('purchase.initiation.save');
        Route::get('/pc-initiation/statuses', [\App\Http\Controllers\PurchaseInitiationController::class, 'getStatuses'])->name('purchase.initiation.statuses');
        Route::post('/purchase-cases/{id}/cancel', [\App\Http\Controllers\PurchaseApprovalController::class, 'cancel']);
        
        Route::get('/viewpurchasecase', [PurchaseController::class, 'index'])->name('viewpurchasecase');
        Route::get('/purchase/select', [PurchaseController::class, 'select'])
            ->name('purchase.select')
            ->middleware('approver');
        Route::get('/purchase/tada/employee-details/{empId}', [PurchaseController::class, 'getTadaEmployeeDetails'])
            ->name('purchase.tada.employee_details');
        Route::get('/purchase/new/{type}', [PurchaseController::class, 'unifiedCreate'])
            ->name('purchase.unified.create')
            ->middleware('approver');
        Route::post('/purchase/store', [PurchaseController::class, 'store'])
            ->name('purchase.store')
            ->middleware('approver');
        Route::get('/purchase/details/{id}', [PurchaseController::class, 'show'])->name('purchasecasedetails');
        Route::post('/purchase/release/{id}', [PurchaseController::class, 'releaseCase'])
            ->name('purchase.release')
            ->middleware('approver');
        Route::post('/purchase/hold/{id}', [PurchaseController::class, 'holdCase'])
            ->name('purchase.hold')
            ->middleware('approver');
        Route::post('/purchase/update-core/{id}', [PurchaseController::class, 'updateCore'])
            ->name('purchase.update_core')
            ->middleware('approver');
        Route::post('/purchase/select-firm/{id}', [PurchaseController::class, 'selectFirm'])
            ->name('purchase.select_firm');
        Route::get('/training', [TrainingController::class, 'index'])->name('training.index');
        Route::get('/training/create', [TrainingController::class, 'create'])->name('training.create');
        Route::get('/training/books', [TrainingController::class, 'indexBook'])->name('training.books.index');
        Route::get('/training/books/create', [TrainingController::class, 'createBook'])->name('training.books.create');
        Route::get('/training/license', [TrainingController::class, 'indexLicense'])->name('training.license.index');
        Route::get('/training/license/create', [TrainingController::class, 'createLicense'])->name('training.license.create');
        Route::get('/training/purchase/create', [TrainingController::class, 'createPurchase'])->name('training.purchase.create');
        Route::get('/training/{id}', [TrainingController::class, 'show'])->name('training.show');
        Route::post('/training/store', [TrainingController::class, 'store'])
            ->name('training.store')
            ->middleware('approver');
        Route::post('/training/books/store', [TrainingController::class, 'storeBook'])
            ->name('training.books.store')
            ->middleware('approver');
        Route::post('/training/license/store', [TrainingController::class, 'storeLicense'])
            ->name('training.license.store')
            ->middleware('approver');
        Route::post('/training/purchase/store', [TrainingController::class, 'storePurchase'])
            ->name('training.purchase.store')
            ->middleware('approver');
        Route::post('/purchase/quote/store', [PurchaseController::class, 'storeQuote'])
            ->name('quotes.store')
            ->middleware('approver');
        Route::post('/purchase/upload', [PurchaseController::class, 'uploadAttachment'])
            ->name('purchase.upload')
            ->middleware('approver');
        Route::get('/purchase/it-reports', [ReportsController::class, 'index'])->name('purchase.reports.index');
        Route::post('/generate-comparative', [ReportsController::class, 'generateComparative'])->name('reports.generate.comparative');
        Route::post('/generate-it-letter', [ReportsController::class, 'generateITLetter'])->name('reports.generate.itletter');
        Route::get('/get-next-minute-training/{headId}', [TrainingController::class, 'getNextMinuteNumber'])->name('training.get.next.minute');

        // Puritems legacy routes removed in favor of purnew

        // Purnew (layout-integrated, uses DB RDWIS/DB/Individual Sql Files/purnew.sql)
        Route::prefix('purnew')->group(function () {
            Route::get('/create', [PurItemsController::class, 'indexLayout'])->name('purnew.create');
            Route::get('/groups', [PurItemsController::class, 'rfqListLayout'])->name('purnew.groups');
            Route::post('/item', [PurItemsController::class, 'createItem'])
                ->name('purnew.item.create')
                ->middleware('approver');
            Route::post('/rfq/preview', [PurItemsController::class, 'rfqPreview'])
                ->name('purnew.rfq.preview')
                ->middleware('approver');
            Route::post('/rfq/submit', [PurItemsController::class, 'rfqSubmit'])
                ->name('purnew.rfq.submit')
                ->middleware('approver');
            Route::get('/group/{id}', [PurItemsController::class, 'rfqShowLayout'])->name('purnew.group.show');
            Route::post('/setup', [PurItemsController::class, 'setupPurnew'])
                ->name('purnew.setup')
                ->middleware('approver');

            // Quotation System
            Route::get('/quotes/{rfqId}', [PurItemsController::class, 'getQuotationData'])->name('purnew.quotes.get');
            Route::get('/quotes/{rfqId}/items', [PurItemsController::class, 'rfqItemsJson'])->name('purnew.quotes.items');
            Route::post('/quotes/save', [PurItemsController::class, 'saveQuotation'])
                ->name('purnew.quotes.save')
                ->middleware('approver');
            Route::post('/quotes/delete-column', [PurItemsController::class, 'deleteQuotationColumn'])
                ->name('purnew.quotes.deleteColumn')
                ->middleware('approver');
            Route::post('/quotes/accept', [PurItemsController::class, 'acceptQuote'])
                ->name('purnew.quotes.accept')
                ->middleware('approver');
            Route::post('/quotes/accept-item', [PurItemsController::class, 'acceptItemQuote'])
                ->name('purnew.quotes.acceptItem')
                ->middleware('approver');
            Route::get('/vendors', [PurItemsController::class, 'vendorsJson'])->name('purnew.vendors');
            Route::delete('/group/{id}', [PurItemsController::class, 'deleteGroup'])->name('purnew.group.delete');
            Route::get('/group/{id}/details', [PurItemsController::class, 'groupDetailsJson'])->name('purnew.group.details');
        });

        // HR (hr area)
        Route::middleware('area:hr,prj,rdwprj,fin,rdw,hqs,nrdi,it,adm,admin')->group(function () {

            Route::get('/divhr/employelist', [DivHrController::class, 'employeelist'])->name('divhr.employelist');
            Route::prefix('divhr')->group(function () {

                Route::get('/employeelist', [DivHrController::class, 'employeelist'])
                    ->name('divhr.employeelist');

                Route::get('/employee/{id}', [DivHrController::class, 'employeedetail'])
                    ->name('divhr.employeedetail');
                Route::get('/employee/{id}/service-contract/{ctrId?}', [DivHrController::class, 'serviceContractView'])
                    ->name('divhr.employee.service_contract');
                Route::get('/employee/{id}/salary-heads/{ctrId?}', [DivHrController::class, 'salaryHeadsView'])
                    ->name('divhr.employee.salary_heads');
                Route::post('/employee/{id}/salary-heads/{ctrId?}', [DivHrController::class, 'updateSalaryHeads'])
                    ->name('divhr.employee.salary_heads.update');
                Route::get('/employee/{id}/edit', [DivHrController::class, 'employeeEdit'])
                    ->name('divhr.employee.edit');
                Route::post('/employee/{id}/update', [DivHrController::class, 'employeeUpdate'])
                    ->name('divhr.employee.update');
                Route::post('/employee/{id}/photo', [DivHrController::class, 'uploadPhoto'])
                    ->name('divhr.employee.upload_photo');

                Route::get('/attendance', [AttendanceController::class, 'index'])
                    ->name('divhr.attendance');
                Route::post('/attendance/save', [AttendanceController::class, 'save'])
                    ->name('divhr.attendance.save')
                    ->middleware('approver');
                Route::get('/attendance/oneday', [AttendanceController::class, 'oneday'])
                    ->name('divhr.attendance.oneday');
                Route::get('/attendance/summary', [AttendanceController::class, 'summary'])
                    ->name('divhr.attendance.summary');
                Route::get('/attendance/day-details', [AttendanceController::class, 'dayDetails'])
                    ->name('divhr.attendance.day_details');
                Route::post('/attendance/save-remark', [AttendanceController::class, 'saveRemark'])
                    ->name('divhr.attendance.save_remark');
                Route::post('/attendance/bulk-action', [AttendanceController::class, 'bulkAction'])
                    ->name('divhr.attendance.bulk_action')
                    ->middleware('approver');
                Route::post('/attendance/generate-sheet', [AttendanceController::class, 'generateSheet'])
                    ->name('divhr.attendance.generate_sheet')
                    ->middleware('approver');

                // ====================================================
                // SALARY GENERATION PIPELINE (PHASE 4)
                // ====================================================
                Route::prefix('salary')->group(function () {
                    Route::get('/requisitions', [\App\Http\Controllers\SalaryController::class, 'requisitionsIndex'])
                        ->name('divhr.salary.requisitions.index');
                    Route::get('/requisitions/create', [\App\Http\Controllers\SalaryController::class, 'requisitionsCreate'])
                        ->name('divhr.salary.requisitions.create');
                    Route::get('/preview', [\App\Http\Controllers\SalaryController::class, 'preview'])
                        ->name('divhr.salary.preview');
                    Route::post('/requisitions/generate', [\App\Http\Controllers\SalaryController::class, 'generateRequisitions'])
                        ->name('divhr.salary.requisitions.generate')
                        ->middleware('approver');
                    Route::post('/requisitions/{srq_id}/release', [\App\Http\Controllers\SalaryController::class, 'releaseRequisition'])
                        ->name('divhr.salary.requisitions.release')
                        ->middleware('approver');
                    Route::post('/requisitions/{srq_id}/cancel', [\App\Http\Controllers\SalaryController::class, 'cancelRequisition'])
                        ->name('divhr.salary.requisitions.cancel')
                        ->middleware('approver');
                    Route::delete('/requisitions/{srq_id}', [\App\Http\Controllers\SalaryController::class, 'destroyRequisition'])
                        ->name('divhr.salary.requisitions.destroy')
                        ->middleware('approver');
                    Route::post('/requisitions/{srq_id}/split', [\App\Http\Controllers\SalaryController::class, 'splitRequisition'])
                        ->name('divhr.salary.requisitions.split')
                        ->middleware('approver');
                    Route::get('/heads/{hed_id}/balance', [\App\Http\Controllers\SalaryController::class, 'getHeadBalance'])
                        ->name('divhr.salary.heads.balance');
                    Route::post('/requisitions/{srq_id}/create-orders', [\App\Http\Controllers\SalaryController::class, 'createOrders'])
                        ->name('divhr.salary.requisitions.create_orders')
                        ->middleware('approver');
                    Route::get('/requisitions/print', [\App\Http\Controllers\SalaryController::class, 'requisitionsPrintSheet'])
                        ->name('divhr.salary.requisitions.print');
                    Route::get('/payslip/{type}/{id}', [\App\Http\Controllers\SalaryController::class, 'payslip'])
                        ->name('divhr.salary.payslip');
                    Route::patch('/requisitions/{srq_id}/remarks2', [\App\Http\Controllers\SalaryController::class, 'updateRemarks2'])
                        ->name('divhr.salary.requisitions.remarks2');

                    Route::get('/orders', [\App\Http\Controllers\SalaryController::class, 'ordersIndex'])
                        ->name('divhr.salary.orders.index');
                    Route::post('/orders/bulk-approve', [\App\Http\Controllers\SalaryController::class, 'bulkApproveOrders'])
                        ->name('divhr.salary.orders.bulk_approve')
                        ->middleware('approver');
                    Route::get('/orders/bank-scroll', [\App\Http\Controllers\SalaryController::class, 'bankPaymentScroll'])
                        ->name('divhr.salary.orders.bank_scroll');
                    Route::get('/orders/print-sheet', [\App\Http\Controllers\SalaryController::class, 'ordersPrintSheet'])
                        ->name('divhr.salary.orders.print_sheet');
                    Route::get('/orders/export-word', [\App\Http\Controllers\SalaryController::class, 'ordersExportWord'])
                        ->name('divhr.salary.orders.export_word');
                    Route::get('/orders/remaining-employees-data', [\App\Http\Controllers\SalaryController::class, 'remainingEmployees'])
                        ->name('divhr.salary.orders.remaining_employees_data');
                    Route::patch('/orders/{sor_id}/toggle-check', [\App\Http\Controllers\SalaryController::class, 'toggleCheck'])
                        ->whereNumber('sor_id')
                        ->name('divhr.salary.orders.toggle_check');

                    Route::get('/orders/{sor_id}', [\App\Http\Controllers\SalaryController::class, 'orderShow'])
                        ->whereNumber('sor_id')
                        ->name('divhr.salary.orders.show');
                    Route::get('/orders/{sor_id}/slip', [\App\Http\Controllers\SalaryController::class, 'orderPaySlip'])
                        ->whereNumber('sor_id')
                        ->name('divhr.salary.orders.slip');
                    Route::post('/orders/{sor_id}/approve', [\App\Http\Controllers\SalaryController::class, 'approveOrder'])
                        ->whereNumber('sor_id')
                        ->name('divhr.salary.orders.approve')
                        ->middleware('approver');
                    Route::post('/orders/{sor_id}/cancel', [\App\Http\Controllers\SalaryController::class, 'cancelOrder'])
                        ->whereNumber('sor_id')
                        ->name('divhr.salary.orders.cancel')
                        ->middleware('approver');
                    Route::patch('/orders/{sor_id}/salary', [\App\Http\Controllers\SalaryController::class, 'updateSalary'])
                        ->whereNumber('sor_id')
                        ->name('divhr.salary.orders.update_salary')
                        ->middleware('approver');
                    Route::patch('/orders/{sor_id}/remarks2', [\App\Http\Controllers\SalaryController::class, 'updateOrderRemarks2'])
                        ->whereNumber('sor_id')
                        ->name('divhr.salary.orders.remarks2');

                    Route::get('/commitments/verify', [\App\Http\Controllers\SalaryController::class, 'verifyCommitments'])
                        ->name('divhr.salary.commitments.verify');
                });

                // Aliases for div/hr/salary/orders path if requested with extra slash
                Route::patch('/div/hr/salary/orders/{sor_id}/toggle-check', [\App\Http\Controllers\SalaryController::class, 'toggleCheck']);
                Route::patch('/div/hr/salary/orders/{sor_id}/remarks2', [\App\Http\Controllers\SalaryController::class, 'updateOrderRemarks2']);
                Route::get('/div/hr/salary/orders/remaining-employees-data', [\App\Http\Controllers\SalaryController::class, 'remainingEmployees']);

                Route::get('/initiate-contract', [DivHrController::class, 'initiateContract'])
                    ->name('divhr.contract.initiate');

            });
        });

    }); // End Division Group



    // GROUP B: SORD / RDWPRJ AREA ROUTES
    // ====================================================
    Route::group([
        'prefix' => 'sord',
        'as' => 'sord.',
        'middleware' => [
            \App\Http\Middleware\RedirectIfDivision::class,
            'area:rdwprj,rdw',
        ],
    ], function () {

        Route::get('/all-projects', [ProjectController::class, 'sordIndex'])->name('all_projects');
        
        // --- CORRECTED LINES ---
        
        // Inbox
        // URL Banega: /sord/inbox | Name Banega: sord.inbox
        Route::get('/inbox', [MprController::class, 'sordInbox'])->name('inbox');
        
        // Review Page
        // URL Banega: /sord/review/{id} | Name Banega: sord.review_mpr
        Route::get('/review/{doc_id}', [MprController::class, 'reviewMpr'])->name('review_mpr');
        
        // Actions
        // URL Banega: /sord/action | Name Banega: sord.action
        Route::post('/action', [MprController::class, 'sordAction'])->name('action');
        Route::get('/compile-report', [MprController::class, 'compileMprReport'])->name('compile_report');
        
        // SORD Project Details (Read Only)
        Route::get('/project-details/{id}', [ProjectController::class, 'sordShow'])->name('project_details');

        // Global MPR Log
        Route::get('/mpr-log', [MprController::class, 'sordLog'])->name('mpr_log');

    });

    // ====================================================
    // 3. SYSTEM ADMIN ACCOUNT MANAGEMENT (IT approver)
    // ====================================================
    Route::prefix('admin')
        ->name('admin.')
        ->middleware(['area:it', 'approver'])
        ->group(function () {
            Route::get('/', [SystemAdminAccountController::class, 'dashboard'])->name('dashboard');
            Route::get('/crypto-test', [SystemAdminAccountController::class, 'cryptoTest'])->name('crypto.test');
        });

    // ====================================================
    // SYSTEM LOGS -- read-only audit trail (syslog schema)
    // Only GET routes exist here, on purpose: the trail is append-only at the
    // database level too. See docs/SYSTEM_LOGS_SCHEMA_DESIGN.md §5E
    // ====================================================
    Route::prefix('admin/system-logs')
        ->name('admin.syslog.')
        ->middleware('can:syslog.view')
        ->group(function () {
            Route::get('/', [\App\Http\Controllers\Admin\SystemLogController::class, 'home'])->name('home');
            Route::get('/verify', [\App\Http\Controllers\Admin\SystemLogController::class, 'verify'])->name('verify');
            Route::get('/event/{sevId}', [\App\Http\Controllers\Admin\SystemLogController::class, 'event'])
                ->name('event')->whereNumber('sevId');
            Route::get('/export/{category}', [\App\Http\Controllers\Admin\SystemLogController::class, 'export'])
                ->name('export');
            Route::get('/{category}', [\App\Http\Controllers\Admin\SystemLogController::class, 'category'])
                ->name('category');
            Route::get('/{category}/{object}/{id}/print', [\App\Http\Controllers\Admin\SystemLogController::class, 'print'])
                ->name('print')->where('id', '.*');
            Route::get('/{category}/{object}/{id}', [\App\Http\Controllers\Admin\SystemLogController::class, 'record'])
                ->name('record')->where('id', '.*');
        });

    Route::prefix('admin/reversals')
        ->name('admin.reversals.')
        ->group(function () {
            Route::get('/', [\App\Http\Controllers\AdminReversalController::class, 'index'])->name('index');
            Route::get('/draft', [\App\Http\Controllers\AdminReversalController::class, 'draft'])->name('draft');
            Route::get('/open', [\App\Http\Controllers\AdminReversalController::class, 'open'])->name('open');
            Route::get('/closed', [\App\Http\Controllers\AdminReversalController::class, 'closed'])->name('closed');
            Route::get('/{rev}', [\App\Http\Controllers\AdminReversalController::class, 'show'])->name('show')->whereNumber('rev');
            Route::put('/{rev}', [\App\Http\Controllers\AdminReversalController::class, 'update'])->name('update')->whereNumber('rev');
            Route::post('/{rev}/release', [\App\Http\Controllers\AdminReversalController::class, 'release'])->name('release')->whereNumber('rev');
            Route::post('/{rev}/execute', [\App\Http\Controllers\AdminReversalController::class, 'execute'])->name('execute')->whereNumber('rev');
            Route::post('/{rev}/return', [\App\Http\Controllers\AdminReversalController::class, 'return'])->name('return')->whereNumber('rev');
            Route::post('/{rev}/cancel', [\App\Http\Controllers\AdminReversalController::class, 'cancel'])->name('cancel')->whereNumber('rev');
        });

    // ====================================================
    // DATA REVISION INITIATION TOUCHPOINTS (PHASE 7)
    // ====================================================
    // Procurement Touchpoints
    Route::post('/purchase/case/{id}/reverse', [\App\Http\Controllers\PurchaseController::class, 'reverseCase'])->name('purchase.case.reverse');
    Route::post('/purchase/petty/{id}/reverse', [\App\Http\Controllers\PurchaseInitiationController::class, 'reversePetty'])->name('purchase.petty.reverse');
    Route::post('/purchase/tada/{id}/reverse', [\App\Http\Controllers\PurchaseInitiationController::class, 'reverseTada'])->name('purchase.tada.reverse');
    Route::post('/finance/payments/commitments/{id}/reverse', [\App\Http\Controllers\Finance\PaymentController::class, 'reverseCommitment'])->name('finance.payments.commitments.reverse');
    Route::post('/finance/payments/transactions/{id}/reverse', [\App\Http\Controllers\Finance\PaymentController::class, 'reversePayment'])->name('finance.payments.transactions.reverse');

    // Finance Touchpoints
    Route::post('/salary/orders/{id}/reverse', [\App\Http\Controllers\SalaryController::class, 'reverseOrder'])->name('salary.orders.reverse');
    Route::post('/salary/requisitions/{id}/reverse', [\App\Http\Controllers\SalaryController::class, 'reverseRequisition'])->name('salary.requisitions.reverse');
    Route::post('/finance/allocations/{id}/reverse', [\App\Http\Controllers\Finance\FinanceAllocationController::class, 'reverseAllocation'])->name('finance.allocations.reverse');
    Route::post('/finance-of-project/funding/{id}/reverse', [\App\Http\Controllers\Division\FinanceOfProjectController::class, 'reverseFunding'])->name('finance_of_project.funding.reverse');
    Route::post('/finance/account-opening/milestones/{id}/reverse', [\App\Http\Controllers\Finance\AccountOpeningController::class, 'reverseMilestoneCost'])->name('finance.account_opening.milestones.reverse');
    Route::post('/finance/account-opening/heads/{id}/reverse', [\App\Http\Controllers\Finance\AccountOpeningController::class, 'reverseHead'])->name('finance.account_opening.heads.reverse');

    // HR Touchpoints
    Route::post('/contract-cases/{id}/reverse', [\App\Http\Controllers\Division\ContractCaseController::class, 'reverseContract'])->name('contract_cases.reverse');
    Route::post('/contract-cases/plans/{id}/reverse', [\App\Http\Controllers\Division\ContractCaseController::class, 'reversePlan'])->name('contract_cases.plans.reverse');
    Route::post('/divhr/employees/{id}/reverse-full', [\App\Http\Controllers\DivHrController::class, 'reverseEmployeeFull'])->name('divhr.employees.reverse-full');
    Route::post('/divhr/employees/{id}/reverse-field', [\App\Http\Controllers\DivHrController::class, 'reverseEmployeeField'])->name('divhr.employees.reverse-field');
    Route::post('/attendance/reverse-monthly', [\App\Http\Controllers\AttendanceController::class, 'reverseMonthly'])->name('attendance.reverse_monthly');
    Route::post('/attendance/monthly/{id}/reverse', [\App\Http\Controllers\AttendanceController::class, 'reverseMonthly'])->name('attendance.monthly.reverse');
    Route::post('/attendance/reverse-daily', [\App\Http\Controllers\AttendanceController::class, 'reverseDaily'])->name('attendance.reverse_daily');
    Route::post('/attendance/daily/{id}/reverse', [\App\Http\Controllers\AttendanceController::class, 'reverseDaily'])->name('attendance.daily.reverse');

    // Projects Touchpoint (Unified RevType 1 or 2)
    Route::post('/projects/milestones/{id}/reverse', [\App\Http\Controllers\ProjectController::class, 'reverseMilestone'])->name('projects.milestones.reverse');

    Route::prefix('admin/accounts')

        ->name('admin.accounts.')
        ->middleware(['area:it', 'approver'])
        ->group(function () {
            Route::get('/', [SystemAdminAccountController::class, 'index'])->name('index');
            Route::get('/create', [SystemAdminAccountController::class, 'create'])->name('create');
            Route::post('/', [SystemAdminAccountController::class, 'store'])->name('store');
            Route::get('/{account}/edit', [SystemAdminAccountController::class, 'edit'])->name('edit');
            Route::match(['put', 'post'], '/{account}', [SystemAdminAccountController::class, 'update'])->name('update');
            Route::post('/{account}/close', [SystemAdminAccountController::class, 'close'])->name('close');
            Route::post('/{account}/reopen', [SystemAdminAccountController::class, 'reopen'])->name('reopen');
            Route::post('/{account}/reset-password', [SystemAdminAccountController::class, 'resetPassword'])->name('reset_password');
            Route::get('/roles', [SystemAdminAccountController::class, 'fetchRoles'])->name('roles');
        });

    // ====================================================
    // FINANCE AREA ROUTES
    // ====================================================
    Route::prefix('fin')
        ->name('fin.')
        ->group(function () {
            // Finance Dashboard
            Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'finDashboard'])
                ->middleware(['area:fin,nrdi'])
                ->name('dashboard');

            // COMMITMENTS & PAYMENTS - STRICTLY FINANCE ONLY
            Route::middleware(['area:fin'])->group(function () {
                Route::get('/commitments', [\App\Http\Controllers\Finance\PaymentController::class, 'landing'])->name('commitments.landing');
                Route::get('/commitments/salary-orders', [\App\Http\Controllers\Finance\PaymentController::class, 'salaryPlaceholder'])->name('commitments.salary.placeholder');
                Route::get('/payments', [\App\Http\Controllers\Finance\PaymentController::class, 'index'])->name('payments.index');
                Route::get('/payments/{cmt_id}', [\App\Http\Controllers\Finance\PaymentController::class, 'show'])->name('payments.show');
                Route::post('/payments/{cmt_id}/transaction', [\App\Http\Controllers\Finance\PaymentController::class, 'storeTransaction'])->name('payments.store_transaction');
                Route::post('/commitments/salary/{cmt_id}/pay', [\App\Http\Controllers\Finance\PaymentController::class, 'paySalaryCommitment'])->name('commitments.salary.pay');
                Route::post('/commitments/salary/bulk-pay', [\App\Http\Controllers\Finance\PaymentController::class, 'bulkPaySalaryCommitments'])->name('commitments.salary.bulk_pay');

                // VERIFICATION SUB-SCREENS (Salary Verification & Salary Heads)
                Route::prefix('verification')->name('verification.')->group(function () {
                    // Part A: Salary Verification
                    Route::get('/contracts', [\App\Http\Controllers\Finance\FinanceVerificationController::class, 'salaryVerificationIndex'])
                        ->name('contracts.index');
                    Route::post('/contracts/{ctrId}/verify', [\App\Http\Controllers\Finance\FinanceVerificationController::class, 'verifyContract'])
                        ->name('contracts.verify');

                    // Part B: Salary Heads
                    Route::get('/salary-heads', [\App\Http\Controllers\Finance\FinanceVerificationController::class, 'salaryHeadsIndex'])
                        ->name('salary-heads.index');
                    Route::post('/salary-heads/{empId}/update', [\App\Http\Controllers\Finance\FinanceVerificationController::class, 'updateSalaryHead'])
                        ->name('salary-heads.update');
                    Route::post('/salary-heads/{empId}/close', [\App\Http\Controllers\Finance\FinanceVerificationController::class, 'closeSalaryHead'])
                        ->name('salary-heads.close');
                    Route::post('/salary-heads/{empId}/reverse', [\App\Http\Controllers\Finance\FinanceVerificationController::class, 'reverseSalaryHead'])
                        ->name('salary-heads.reverse');
                });

                // Attendance unlocking moved to HR (see the HR ATTENDANCE LOCK HUB
                // group under /hr/attendance). Finance no longer unlocks attendance.
            });
            
            // Finance Reports (Accessible to HQ, Divisions, Fin)
            Route::middleware(['area:fin,prj,rdwprj,hqs,rdw,nrdi,it,adm,admin'])->group(function () {
                Route::get('/reports', [\App\Http\Controllers\Finance\FinanceReportsController::class, 'index'])->name('reports.index');
                Route::get('/reports/data', [\App\Http\Controllers\Finance\FinanceReportsController::class, 'getReportData'])->name('reports.data');
                Route::get('/reports/export', [\App\Http\Controllers\Finance\FinanceReportsController::class, 'exportExcel'])->name('reports.export');
                Route::get('/reports/print-monthly-return', [\App\Http\Controllers\Finance\FinanceReportsController::class, 'printMonthlyReturn'])->name('reports.print_monthly_return');
                Route::get('/reports/print-csrf-status', [\App\Http\Controllers\Finance\FinanceReportsController::class, 'printCsrfStatus'])->name('reports.print_csrf_status');
                Route::get('/reports/print-alloc-subheads', [\App\Http\Controllers\Finance\FinanceReportsController::class, 'printAllocSubheads'])->name('reports.print_alloc_subheads');
            });
        });

    // ====================================================
    // FINANCE - HEAD & PROJECT ACCOUNT OPENING (cen_heads_add, cen_heads_pa_u)
    // ====================================================
    Route::prefix('finance/accounts')
        ->name('finance.accounts.')
        ->middleware(['area:fin'])
        ->group(function () {
            Route::get('/', [\App\Http\Controllers\Finance\AccountOpeningController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Finance\AccountOpeningController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Finance\AccountOpeningController::class, 'store'])->name('store');
            Route::post('/{hedId}/close', [\App\Http\Controllers\Finance\AccountOpeningController::class, 'closeAccount'])->name('close');
            Route::post('/{hedId}/reopen', [\App\Http\Controllers\Finance\AccountOpeningController::class, 'reopenAccount'])->name('reopen');
            Route::get('/ajax/projects/{unitId}', [\App\Http\Controllers\Finance\AccountOpeningController::class, 'getProjectsByUnit'])->name('projects');
            Route::get('/ajax/project-details/{prjId}', [\App\Http\Controllers\Finance\AccountOpeningController::class, 'getProjectDetails'])->name('project-details');
        });

    // ====================================================
    // FINANCE - FUNDING RECEIPTS & MILESTONE COSTS
    // (legacy fin_sharesinstall_add + fin_msncosts_plus)
    // ====================================================
    Route::prefix('finance/fundings')
        ->name('finance.fundings.')
        ->middleware(['area:fin'])
        ->group(function () {
            Route::get('/{hedId}', [\App\Http\Controllers\Finance\FundingController::class, 'index'])
                ->whereNumber('hedId')->name('index');
            Route::post('/{hedId}', [\App\Http\Controllers\Finance\FundingController::class, 'store'])
                ->whereNumber('hedId')->name('store');
            Route::post('/{hedId}/milestone-costs', [\App\Http\Controllers\Finance\FundingController::class, 'storeMilestoneCosts'])
                ->whereNumber('hedId')->name('milestone_costs');
        });

    // Unified Group for Approvals & Scrutiny (Redirect old routes to modern purchase_cases_new hub)
    Route::middleware(['area:proc,prc,fin,rdw,hqs,nrdi,prj,rdwprj,it'])->group(function () {
        Route::get('/approvals/dashboard', function() {
            return redirect()->route('nrdi.purchase_cases_new.index');
        })->name('approvals.dashboard');
        Route::get('/approvals/show/{id}', function($id) {
            return redirect()->route('nrdi.purchase_cases_new.show', $id);
        })->name('approvals.show');
        Route::post('/approvals/action/{id}', [\App\Http\Controllers\PurchaseCaseController::class, 'action'])->name('approvals.action');
    });

    // Procurement Notifications
    Route::get('/notifications/unread', [\App\Http\Controllers\NotificationController::class, 'unread'])->name('notifications.unread');
    Route::post('/notifications/mark-all-read', [\App\Http\Controllers\NotificationController::class, 'markAllRead'])->name('notifications.markAllRead');

    // =========================================================
    // COMPLAINTS & SUGGESTIONS SUPPORT TICKETING SYSTEM
    // =========================================================
    Route::get('/support/tickets/print', [\App\Http\Controllers\SupportTicketController::class, 'printSheet'])->name('support.tickets.print');
    Route::get('/support/tickets', [\App\Http\Controllers\SupportTicketController::class, 'index'])->name('support.tickets.index');
    Route::post('/support/tickets', [\App\Http\Controllers\SupportTicketController::class, 'store'])->name('support.tickets.store');
    Route::get('/support/tickets/{id}', [\App\Http\Controllers\SupportTicketController::class, 'show'])->name('support.tickets.show');
    Route::post('/support/tickets/{id}/reply', [\App\Http\Controllers\SupportTicketController::class, 'reply'])->name('support.tickets.reply');
    Route::post('/support/tickets/{id}/status', [\App\Http\Controllers\SupportTicketController::class, 'updateStatus'])->name('support.tickets.status');

    // =========================================================
    // FUND SHIFTING / REAPPROPRIATION (Data Reversal Parity)
    // =========================================================
    Route::prefix('fund-shifting')
        ->name('fund_shifting.')
        ->middleware(['area:prj,nrdi,it,fin,hr,proc,prc,rdw,hqs,adm,admin'])
        ->group(function () {
            Route::get('/', [\App\Http\Controllers\FundShiftingController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\FundShiftingController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\FundShiftingController::class, 'store'])->name('store');
            Route::get('/subheads/{headId}', [\App\Http\Controllers\FundShiftingController::class, 'getSubheads'])->name('subheads');
            Route::get('/history/{projectId}', [\App\Http\Controllers\FundShiftingController::class, 'history'])->name('history');
            Route::get('/{id}/print', [\App\Http\Controllers\FundShiftingController::class, 'printCase'])->name('print');
            Route::get('/{id}', [\App\Http\Controllers\FundShiftingController::class, 'show'])->name('show');
            Route::post('/{id}/forward', [\App\Http\Controllers\FundShiftingController::class, 'forward'])->name('forward');
            Route::post('/{id}/approve', [\App\Http\Controllers\FundShiftingController::class, 'approve'])->name('approve');
            Route::post('/{id}/return', [\App\Http\Controllers\FundShiftingController::class, 'return'])->name('return');
            Route::post('/{id}/cancel', [\App\Http\Controllers\FundShiftingController::class, 'cancel'])->name('cancel');
            Route::post('/{id}/implement', [\App\Http\Controllers\FundShiftingController::class, 'implement'])->name('implement');
        });

    // =========================================================
    // SALARY ORDER VERIFICATION CASES (Minute Sheet Workflow)
    // =========================================================
    Route::prefix('salary-cases')
        ->name('salary_cases.')
        ->middleware(['area:prj,nrdi,it,fin,hr,proc,prc,rdw,hqs,adm,admin'])
        ->group(function () {
            Route::get('/', [\App\Http\Controllers\SalaryCaseController::class, 'index'])->name('index');
            Route::post('/', [\App\Http\Controllers\SalaryCaseController::class, 'store'])->name('store');
            Route::get('/{id}', [\App\Http\Controllers\SalaryCaseController::class, 'show'])->name('show');
            Route::patch('/{id}/draft', [\App\Http\Controllers\SalaryCaseController::class, 'updateDraft'])->name('update_draft');
            Route::post('/{id}/send', [\App\Http\Controllers\SalaryCaseController::class, 'sendCase'])->name('send');
            Route::post('/{id}/approve', [\App\Http\Controllers\SalaryCaseController::class, 'approve'])->name('approve');
            Route::post('/{id}/cancel', [\App\Http\Controllers\SalaryCaseController::class, 'cancel'])->name('cancel');
            Route::delete('/{id}', [\App\Http\Controllers\SalaryCaseController::class, 'destroy'])->name('destroy');
            Route::get('/{id}/print', [\App\Http\Controllers\SalaryCaseController::class, 'printMinute'])->name('print');
            Route::get('/{id}/export-word', [\App\Http\Controllers\SalaryCaseController::class, 'exportWord'])->name('export_word');
            Route::post('/{id}/sync', [\App\Http\Controllers\SalaryCaseController::class, 'syncOrders'])->name('sync');
        });

    // =========================================================
    // UNIVERSAL CASE FILE SYSTEM (E-Office & Note Sheets)
    // =========================================================
    Route::prefix('cases')
        ->name('cases.')
        ->group(function () {
            Route::get('/', [\App\Http\Controllers\GenericCaseController::class, 'index'])->name('index');
            Route::post('/initiate', [\App\Http\Controllers\GenericCaseController::class, 'initiate'])->name('initiate');
            Route::get('/{id}', [\App\Http\Controllers\GenericCaseController::class, 'show'])->name('show');
            Route::patch('/{id}/draft', [\App\Http\Controllers\GenericCaseController::class, 'updateDraft'])->name('update_draft');
            Route::post('/{id}/send', [\App\Http\Controllers\GenericCaseController::class, 'sendCase'])->name('send');
            Route::post('/{id}/approve', [\App\Http\Controllers\GenericCaseController::class, 'approve'])->name('approve');
            Route::post('/{id}/amendment', [\App\Http\Controllers\GenericCaseController::class, 'updateAmendment'])->name('update_amendment');
            Route::post('/{id}/cancel', [\App\Http\Controllers\GenericCaseController::class, 'cancel'])->name('cancel');
            Route::post('/{id}/attachments', [\App\Http\Controllers\GenericCaseController::class, 'uploadAttachment'])->name('upload_attachment');
            Route::get('/{id}/print', [\App\Http\Controllers\GenericCaseController::class, 'print'])->name('print');
        });

    }); // End force password change
}); // End Auth

// Direct Storage File Serving Route (Handles previews, streaming, and cross-network requests)
Route::get('/storage/{path}', [\App\Http\Controllers\AttachmentController::class, 'serveStorageFile'])
    ->where('path', '.*')
    ->name('storage.serve');
