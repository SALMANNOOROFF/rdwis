<?php

namespace App\Http\Controllers\DDG;

use App\Http\Controllers\Controller;
use App\Models\HrCtrCase;
use App\Services\ContractCaseApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ContractCaseController extends Controller
{
    protected ContractCaseApprovalService $approvalService;

    public function __construct(ContractCaseApprovalService $approvalService)
    {
        $this->approvalService = $approvalService;
    }

    public function index()
    {
        $cases = HrCtrCase::with(['casePlans.project', 'currentSubstatus', 'employee', 'previousContract', 'newContract'])
            ->whereNotIn('ctc_status', ['Draft'])
            ->orderBy('ctc_id', 'desc')
            ->get();

        // 1. Action Required: Cases currently held by DDG
        $actionReqCases = $cases->filter(function ($c) {
            $stage = $c->current_stage;
            return $stage === 'DDG' && !in_array($c->ctc_status, ['Fulfilled', 'Closed', 'Rejected', 'Not Approved', 'Cancelled']);
        });

        // 2. Open / In Pipeline: Cases currently with other authorities
        $actionReqIds = $actionReqCases->pluck('ctc_id')->toArray();
        $initiatedCases = $cases->filter(function ($c) use ($actionReqIds) {
            return !in_array($c->ctc_id, $actionReqIds)
                && !in_array($c->ctc_status, ['Fulfilled', 'Closed', 'Rejected', 'Not Approved', 'Cancelled']);
        });

        // 3. Completed: Finalized cases
        $completedCases = $cases->filter(function ($c) {
            $stage = $c->current_stage;
            return in_array($stage, ['Fulfilled', 'Not Approved', 'Cancelled'])
                || in_array($c->ctc_status, ['Fulfilled', 'Closed', 'Rejected', 'Not Approved', 'Cancelled']);
        });

        $pageTitle = 'DDG Approval Portal';
        // Per-tab dates: when the case reached me (Pending), when I sent it on
        // (Open) and when it was finally acted on (Close).
        $stageDates = app(\App\Services\CaseStageDateService::class)->for(
            'contract_case',
            collect($actionReqCases)->pluck('ctc_id')
                ->merge(collect($initiatedCases)->pluck('ctc_id'))
                ->merge(collect($completedCases)->pluck('ctc_id'))
        );

        return view('md.contract-cases.index', compact('stageDates', 'cases', 'actionReqCases', 'initiatedCases', 'completedCases', 'pageTitle'));
    }

    public function show($id)
    {
        $case = HrCtrCase::with([
            'casePlans.project',
            'attachments',
            'remarksHistory',
            'currentSubstatus',
            'previousContract',
            'newContract',
            'employee',
            'unit'
        ])->findOrFail($id);

        $this->authorize('view', $case);

        $authorityRole = 'DDG';
        $authDetails = $this->approvalService->getApprovalAuthorityDetails($case);
        $canApprove = false;

        return view('md.contract-cases.show', compact('case', 'authorityRole', 'authDetails', 'canApprove'));
    }

    public function approve($id, Request $request)
    {
        $case = HrCtrCase::findOrFail($id);
        $this->authorize('processAction', [$case, 'approve']);
        $user = Auth::user();

        if (!$this->approvalService->canApprove('DDG', $case)) {
            $required = $this->approvalService->getRequiredAuthority($case);
            return response()->json([
                'success' => false,
                'message' => "Case terms exceed DDG delegated approval authority. This case must be forwarded to {$required} for approval."
            ], 403);
        }

        $remarks = $request->input('remarks');
        if (empty(trim($remarks ?? ''))) {
            return response()->json(['success' => false, 'message' => 'Remarks are mandatory.'], 422);
        }

        $this->approvalService->approve($case, $user, $request->all(), $remarks);

        return response()->json([
            'success' => true,
            'message' => 'Contract Case approved by DDG under delegated authority.'
        ]);
    }

    public function forward($id, Request $request)
    {
        $case = HrCtrCase::findOrFail($id);
        $this->authorize('processAction', [$case, 'forward']);
        $user = Auth::user();
        $remarks = $request->input('remarks');
        if (empty(trim($remarks ?? ''))) {
            return response()->json(['success' => false, 'message' => 'Remarks are mandatory.'], 422);
        }
        $targetStage = $request->input('target_destination') ?? $request->input('target_stage') ?? 'DG';

        $nextStage = $this->approvalService->forward($case, $user, $remarks, $targetStage);

        return response()->json([
            'success' => true,
            'message' => "Case forwarded to {$nextStage} successfully.",
            'next_stage' => $nextStage
        ]);
    }

    public function return($id, Request $request)
    {
        $case = HrCtrCase::findOrFail($id);
        $this->authorize('processAction', [$case, 'return']);
        $user = Auth::user();
        $remarks = $request->input('remarks');
        if (empty(trim($remarks ?? ''))) {
            return response()->json(['success' => false, 'message' => 'Remarks are mandatory.'], 422);
        }
        $targetStage = $request->input('target_destination') ?? $request->input('target_stage') ?? 'MD';

        $destStage = $this->approvalService->return($case, $user, $remarks, $targetStage);

        return response()->json([
            'success' => true,
            'message' => "Case returned to {$destStage}."
        ]);
    }

    public function reject($id, Request $request)
    {
        $case = HrCtrCase::findOrFail($id);
        $this->authorize('processAction', [$case, 'reject']);
        $user = Auth::user();
        $remarks = $request->input('remarks', 'Case rejected by DDG.');
        if (empty(trim($remarks ?? ''))) {
            return response()->json(['success' => false, 'message' => 'Remarks are mandatory.'], 422);
        }

        $this->approvalService->reject($case, $user, $remarks);

        return response()->json([
            'success' => true,
            'message' => 'Case marked as Not Approved.'
        ]);
    }
}
