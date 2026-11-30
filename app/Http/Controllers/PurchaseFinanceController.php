<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Services\PurchaseApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PurchaseFinanceController extends Controller
{
    protected $approvalService;

    public function __construct(PurchaseApprovalService $approvalService)
    {
        $this->approvalService = $approvalService;
    }

    /**
     * Display the Finance Approval Dashboard
     */
    public function index()
    {
        $user = Auth::user();
        $pageTitle = 'Director Finance | Budget Hub';

        // 1. Pending: Cases currently at DFinance stage
        $pending = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus'])
            ->atStage('DFinance')
            ->whereNotIn('pcs_status', ['Fulfilled', 'Partially Fulfilled', 'Completed', 'Cancelled', 'Rejected'])
            ->orderBy('pcs_id', 'desc')
            ->get();

        $pendingIds = $pending->pluck('pcs_id')->toArray();

        // 2. Action Taken (Cases already processed by this user)
        $actionTaken = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus'])
            ->whereHas('decisions', function($q) use ($user) {
                $q->where('pdec_acc_id', $user->acc_id);
            })
            ->whereNotIn('pcs_id', $pendingIds)
            ->orderBy('pcs_id', 'desc')
            ->get();

        // 3. Open: Active cases forwarded to HQ approval chain (MD, DDG, DG, Approved)
        $open = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus'])
            ->whereNotIn('pcs_status', ['Draft', 'Returned', 'Fulfilled', 'Partially Fulfilled', 'Completed', 'Cancelled', 'Rejected'])
            ->whereNotIn('pcs_id', $pendingIds)
            ->orderBy('pcs_id', 'desc')
            ->get();

        // 4. Closed: Finalized cases (Fulfilled / Partially Fulfilled / Completed / Cancelled / Rejected)
        $closed = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus'])
            ->whereIn('pcs_status', ['Fulfilled', 'Partially Fulfilled', 'Completed', 'Cancelled', 'Not Approved', 'Rejected'])
            ->orderBy('pcs_id', 'desc')
            ->get();

        // Metrics for Finance
        $totalVolume = $pending->sum('pcs_price');
        $caseCount = $pending->count();
        $openCount = $open->count();
        $closedCount = $closed->count();
        $actionTakenCount = $actionTaken->count();
        
        $unitNameMap = DB::table('cen.units')->pluck('unt_namesh', 'unt_id');
        $detailsRouteName = 'nrdi.purchase_cases_new.finance.show';
        $area = 'fin';

        // Project code shown in the hub list (bulk resolved - 2 queries for all tabs)
        $projectCodes = \App\Services\PurchaseProjectCodeService::mapFor($pending, $open, $closed, $actionTaken);

        // Per-tab dates: when the case reached me (Pending), when I sent it on
        // (Open) and when it was finally acted on (Close).
        $stageDates = app(\App\Services\CaseStageDateService::class)->for(
            'purchase',
            collect($pending)->pluck('pcs_id')
                ->merge(collect($open)->pluck('pcs_id'))
                ->merge(collect($closed)->pluck('pcs_id'))
                ->merge(collect($actionTaken)->pluck('pcs_id'))
        );

        return view('nrdi.purchase_cases_new.index', compact(
            'pending', 'open', 'closed', 'actionTaken', 'pageTitle', 'totalVolume', 'caseCount',
            'openCount', 'closedCount', 'actionTakenCount', 'unitNameMap', 'detailsRouteName', 'area',
            'projectCodes', 'stageDates'
        ));
    }

    /**
     * Show the detailed view for Finance review
     */
    public function show($id)
    {
        $purchase = Purchase::with(['unit', 'items.employee', 'quotes.firm', 'noQuotes.firm', 'project', 'attachments', 'decisions.account', 'currentSubstatus', 'firm'])
            ->findOrFail($id);

        // Financial Intelligence (Legacy Logic)
        $headId = $purchase->pcs_hed_id ?: $purchase->pcs_effhed_id;
        $finService = app(\App\Services\FinancialIntelligenceService::class);
        $fin = $headId ? $finService->getHeadStatus($headId) : (object)[];
        $subheads = $headId ? $finService->getSubheadBreakdown($headId) : [];
        $head = $fin;
        
        $divisionName = DB::table('cen.units')->where('unt_id', $purchase->pcs_unt_id)->value('unt_name');
        $canApprove = $this->approvalService->canApprove('fin', (float)($purchase->pcs_price ?? 0), $purchase);
        $pageTitle = 'DFin Review: ' . $purchase->pcs_title;
        $area = 'fin';

        $firms = \App\Models\Firm::orderBy('frm_name')->get();
        $canEdit = in_array(strtolower($purchase->pcs_status), ['draft', 'returned']);

        $employees = collect();
        if ($purchase->pcs_type === 'Rb') {
            $employees = DB::table('hr.emps')
                ->where('emp_status', 'ILIKE', 'Active%')
                ->whereExists(function($q) {
                    $q->select(DB::raw(1))
                      ->from('hr.contracts')
                      ->whereColumn('hr.contracts.ctr_num', 'hr.emps.emp_id');
                })
                ->select('emp_id', 'emp_name', 'emp_rank', 'emp_title', 'emp_status', 'emp_unt_id')
                ->orderBy('emp_name')
                ->get();
        }

        $projectSubheads = DB::table('fin.subheads')->where('sbh_hed_id', $purchase->pcs_hed_id)->pluck('sbh_name')->all();

        return view('nrdi.purchase_cases_new.show', compact(
            'purchase', 'head', 'canApprove', 'area', 'pageTitle', 'divisionName', 'firms', 'canEdit', 'subheads',
            'employees', 'projectSubheads'
        ));

    }

}
