<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Services\PurchaseApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PurchaseCaseController extends Controller
{
    protected $approvalService;

    public function __construct(PurchaseApprovalService $approvalService)
    {
        $this->approvalService = $approvalService;
    }

    /**
     * Display the approval dashboard for the current role
     */
    public function index()
    {
        $user = Auth::user();
        $area = strtolower(trim((string) ($user->acc_untarea ?? '')));
        if (in_array($area, ['proc', 'prc'], true)) $area = 'proc';
        $pageTitle = 'Purchase Scrutiny Hub';
        
        $isDivision = in_array($area, ['prj', 'rdwprj', 'division', 'initiation'], true) || (method_exists($user, 'isDivision') && $user->isDivision());
        $isDlog = (method_exists($user, 'isDlog') && $user->isDlog()) || in_array($area, ['log', 'dlog', 'logistics'], true);

        if ($isDlog) {
            $pageTitle = 'Director Logistics (DLOG) Approval Portal';

            // 1. Pending (Action Required): Strictly cases forwarded to DLOG by MD / DDG (current stage is DLOG)
            // If MD or DDG has not forwarded any case to DLOG, queue remains completely empty
            $pending = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus', 'decisions'])
                ->atStage(['DLOG'])
                ->whereNotIn('pcs_status', ['Approved', 'Fulfilled', 'Partially Fulfilled', 'Completed', 'Cancelled', 'Not Approved', 'Rejected'])
                ->orderBy('pcs_id', 'desc')
                ->get();

            $pending = $pending->filter(function($case) use ($user) {
                $latest = $case->latestDecision;
                if ($latest && (int)$latest->pdec_acc_id === (int)$user->acc_id && in_array($latest->pdec_action, ['forward', 'forward_negative', 'return', 'float_to_proc', 'reshare_to_proc'])) {
                    return false;
                }
                return true;
            });

            $pendingIds = $pending->pluck('pcs_id')->toArray();

            // 2. Open: Active pipeline cases that were routed through DLOG (and DLOG has already processed/forwarded)
            $open = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus', 'decisions'])
                ->where(function($q) use ($user) {
                    $q->whereHas('decisions', function($d) use ($user) {
                        $d->where('pdec_acc_id', $user->acc_id)
                          ->orWhere('pdec_to_status', 'LIKE', '%DLOG%');
                    })->orWhereHas('substatusHistory', function($s) {
                        $s->where('pss_stage', 'DLOG');
                    });
                })
                ->whereNotIn('pcs_status', ['Draft', 'Fulfilled', 'Partially Fulfilled', 'Completed', 'Cancelled', 'Not Approved', 'Rejected'])
                ->whereNotIn('pcs_id', $pendingIds)
                ->orderBy('pcs_id', 'desc')
                ->get();

            // 3. Closed: Finalized cases that were routed through DLOG
            $closed = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus', 'decisions'])
                ->where(function($q) use ($user) {
                    $q->whereHas('decisions', function($d) use ($user) {
                        $d->where('pdec_acc_id', $user->acc_id)
                          ->orWhere('pdec_to_status', 'LIKE', '%DLOG%');
                    })->orWhereHas('substatusHistory', function($s) {
                        $s->where('pss_stage', 'DLOG');
                    });
                })
                ->whereIn('pcs_status', ['Fulfilled', 'Partially Fulfilled', 'Completed', 'Cancelled', 'Not Approved', 'Rejected'])
                ->orderBy('pcs_id', 'desc')
                ->get();

            $actionTaken = collect([]);
            $actionTakenCount = 0;

        } elseif ($isDivision) {
            $pageTitle = 'Division Purchase Cases Hub';
            [$lower, $upper] = $user->acc_lowers == 0
                ? [$user->acc_lowerm, $user->acc_upperm]
                : [$user->acc_lowers, $user->acc_uppers];
            $psTypes = app(\App\Services\PurchaseApprovalService::class)->getAssignedCaseTypes('PS');
            $userUnitId = (int) ($user->acc_unt_id ?? 0);
            $divisionScope = function($q) use ($userUnitId, $lower, $upper) {
                $q->where(function($sub) use ($userUnitId, $lower, $upper) {
                    if ($userUnitId > 0) {
                        $sub->where('pcs_unt_id', $userUnitId)
                            ->orWhere('pcs_intunt_id', $userUnitId);
                    }
                    if ($lower > 0 && $upper > 0) {
                        $sub->orWhereBetween('pcs_unt_id', [$lower, $upper])
                            ->orWhereBetween('pcs_intunt_id', [$lower, $upper]);
                    }
                });
            };

            if ($area === 'prj') {
                // Division Initiator View
                // 1. Pending: Action Required by Division
                // - Cases Returned to Division
                // - Non-PS draft cases (directly releasable)
                // - PS draft cases: not floated yet, OR DProc has saved (dproc_save) and returned to Division
                $pending = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus', 'decisions'])
                    ->where($divisionScope)
                    ->where(function($q) use ($psTypes) {
                        $q->where('pcs_status', 'Returned')
                          ->orWhere(function($sub) use ($psTypes) {
                              $sub->where('pcs_status', 'Draft')
                                  ->where(function($s2) use ($psTypes) {
                                      $s2->whereNotIn(\Illuminate\Support\Facades\DB::raw("LOWER(TRIM(COALESCE(pcs_type, 'ps')))"), $psTypes)
                                         ->orWhereDoesntHave('decisions', function($d) {
                                             $d->whereIn('pdec_action', ['float_to_proc', 'reshare_to_proc']);
                                         })
                                         ->orWhereHas('decisions', function($d) {
                                             $d->where('pdec_action', 'dproc_save');
                                         });
                                  });
                          });
                    })
                    ->whereNotIn('pcs_status', ['Fulfilled', 'Completed', 'Cancelled', 'Rejected'])
                    ->orderBy('pcs_id', 'desc')
                    ->get();
            } else {
                // 1. Pending (Action Required):
                // - Returned cases
                // - Non-PS draft cases
                // - PS draft cases: not floated yet, OR DProc has saved (dproc_save) and returned to Division
                $pending = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus', 'decisions'])
                    ->where($divisionScope)
                    ->where(function($q) {
                        $q->where('pcs_status', 'Returned')
                          ->orWhere(function($sub) {
                              $sub->where('pcs_status', 'Draft')
                                  ->where(function($s2) {
                                      $s2->whereRaw("LOWER(TRIM(COALESCE(pcs_type, 'ps'))) != 'ps'")
                                         ->orWhereDoesntHave('decisions', function($d) {
                                             $d->whereIn('pdec_action', ['float_to_proc', 'reshare_to_proc']);
                                         })
                                         ->orWhereHas('decisions', function($d) {
                                             $d->where('pdec_action', 'dproc_save');
                                         });
                                  });
                          });
                    })
                    ->whereNotIn('pcs_status', ['Fulfilled', 'Completed', 'Cancelled', 'Rejected'])
                    ->orderBy('pcs_id', 'desc')
                    ->get();
            }

            $pending = $pending->filter(function($case) use ($user) {
                $latest = $case->latestDecision;
                if ($latest && (int)$latest->pdec_acc_id === (int)$user->acc_id && in_array($latest->pdec_action, ['forward', 'forward_negative', 'return', 'float_to_proc', 'reshare_to_proc'])) {
                    return false;
                }
                return true;
            });
            $pendingIds = $pending->pluck('pcs_id')->toArray();

            // 2. Open: Active cases currently in pipeline (waiting with DProc or moving through HQ)
            $open = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus', 'decisions'])
                ->where($divisionScope)
                ->whereNotIn('pcs_status', ['Fulfilled', 'Completed', 'Cancelled', 'Rejected'])
                ->whereNotIn('pcs_id', $pendingIds)
                ->orderBy('pcs_id', 'desc')
                ->get();

            // 3. Closed: Truly finalized cases
            $closed = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus'])
                ->where($divisionScope)
                ->whereIn('pcs_status', ['Fulfilled', 'Completed', 'Cancelled', 'Rejected'])
                ->orderBy('pcs_id', 'desc')
                ->get();

            $actionTaken = $open;
            $actionTakenCount = $open->count();

        } elseif ($area === 'proc') {
            $pageTitle = 'Procurement Purchase Cases Hub';
            $lower = 0;
            $upper = 99999999;
            $psTypes = app(\App\Services\PurchaseApprovalService::class)->getAssignedCaseTypes('PS');
            $pending = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus', 'decisions'])
                ->whereBetween('pcs_unt_id', [$lower, $upper])
                ->whereIn(\Illuminate\Support\Facades\DB::raw("LOWER(TRIM(COALESCE(pcs_type, 'ps')))"), $psTypes)
                ->where(function($q) {
                    $q->where(function($sub) {
                        $sub->whereHas('decisions', function($d) {
                            $d->whereIn('pdec_action', ['float_to_proc', 'reshare_to_proc']);
                        })->whereDoesntHave('decisions', function($d) {
                            $d->where('pdec_action', 'dproc_save');
                        });
                    })
                    ->orWhere('pcs_status', 'Under Scrutiny')
                    ->orWhereHas('currentSubstatus', function($s) {
                        $s->where('pss_stage', 'DProc');
                    });
                })
                ->whereNotIn('pcs_status', ['Fulfilled', 'Completed', 'Cancelled', 'Rejected'])
                ->orderBy('pcs_id', 'desc')
                ->get();

            $pending = $pending->filter(function($case) use ($user) {
                $latest = $case->latestDecision;
                if ($latest && (int)$latest->pdec_acc_id === (int)$user->acc_id && in_array($latest->pdec_action, ['forward', 'forward_negative', 'return', 'float_to_proc', 'reshare_to_proc', 'dproc_save'])) {
                    return false;
                }
                return true;
            });
            $pendingIds = $pending->pluck('pcs_id')->toArray();

            // Open: Active PS cases released to HQ pipeline or forwarded by Procurement (including Approved awaiting fulfillment)
            $open = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus'])
                ->whereBetween('pcs_unt_id', [0, 99999999])
                ->whereIn(\Illuminate\Support\Facades\DB::raw("LOWER(TRIM(COALESCE(pcs_type, 'ps')))"), $psTypes)
                ->whereNotIn('pcs_status', ['Fulfilled', 'Partially Fulfilled', 'Completed', 'Cancelled', 'Not Approved', 'Rejected'])
                ->whereNotIn('pcs_id', $pendingIds)
                ->where(function($q) use ($user) {
                    $q->whereHas('decisions', function($d) use ($user) {
                        $d->where('pdec_acc_id', $user->acc_id);
                    })->orWhereIn('pcs_status', ['Under Approval', 'Under Scrutiny', 'Returned', 'Approved']);
                })
                ->orderBy('pcs_id', 'desc')->get();
            
            // Closed: Finalized PS cases (Fulfilled, Completed, Cancelled, Rejected, Not Approved)
            $closed = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus'])
                ->whereBetween('pcs_unt_id', [0, 99999999])
                ->whereIn(\Illuminate\Support\Facades\DB::raw("LOWER(TRIM(COALESCE(pcs_type, 'ps')))"), $psTypes)
                ->whereIn('pcs_status', ['Fulfilled', 'Partially Fulfilled', 'Completed', 'Cancelled', 'Not Approved', 'Rejected'])
                ->orderBy('pcs_id', 'desc')->get();

            $actionTaken = collect([]);
            $actionTakenCount = 0;
        } else {
            // Other HQ Authorities (DFinance, MD, DDG, DG, IS, IT, Admin)
            $stageMap = [
                'fin'  => ['DFinance'],
                'rdw'  => ['MD'],
                'hqs'  => ['DDG'],
                'nrdi' => ['DG'],
                'is'   => ['IS'],
                'it'   => ['IT'],
                'adm'  => ['Admin'],
            ];
            $titleMap = [
                'fin'  => 'Director Finance Queue',
                'rdw'  => 'MD Approval Portal',
                'hqs'  => 'DDG Approval Portal',
                'nrdi' => 'DG Approval Dashboard',
                'is'   => 'Information Systems Queue',
                'it'   => 'Information Technology Queue',
                'adm'  => 'Administration Department Queue',
            ];
            $context = \App\Services\Auth\UserAccessContext::forUser($user);
            $isDdg = $context->isDdg() || $area === 'hqs';
            if ($isDdg) {
                $targetStages = ['DDG'];
                $pageTitle = 'DDG Approval Portal';
            } else {
                $targetStages = $stageMap[$area] ?? [];
                $pageTitle = $titleMap[$area] ?? 'Purchase Scrutiny Hub';
            }

            $pending = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus'])
                ->atStage($targetStages)
                ->whereNotIn('pcs_status', ['Approved', 'Fulfilled', 'Partially Fulfilled', 'Completed', 'Cancelled', 'Not Approved', 'Rejected'])
                ->orderBy('pcs_id', 'desc')
                ->get();

            $pending = $pending->filter(function($case) use ($user) {
                $latest = $case->latestDecision;
                if ($latest && (int)$latest->pdec_acc_id === (int)$user->acc_id && in_array($latest->pdec_action, ['forward', 'forward_negative', 'return', 'float_to_proc', 'reshare_to_proc'])) {
                    return false;
                }
                return true;
            });

            $pendingIds = $pending->pluck('pcs_id')->toArray();

            // Open: Active pipeline cases (including cases forwarded by this user, and Approved cases awaiting fulfillment)
            $open = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus'])
                ->whereNotIn('pcs_status', ['Draft', 'Fulfilled', 'Partially Fulfilled', 'Completed', 'Cancelled', 'Not Approved', 'Rejected'])
                ->whereNotIn('pcs_id', $pendingIds)
                ->orderBy('pcs_id', 'desc')
                ->get();

            // Closed: Finalized cases (Fulfilled, Completed, Cancelled, Rejected, Not Approved)
            $closed = Purchase::with(['unit', 'project', 'latestDecision.account', 'currentSubstatus'])
                ->whereIn('pcs_status', ['Fulfilled', 'Partially Fulfilled', 'Completed', 'Cancelled', 'Not Approved', 'Rejected'])
                ->orderBy('pcs_id', 'desc')
                ->get();

            $actionTaken = collect([]);
            $actionTakenCount = 0;
        }

        $unitNameMap = DB::table('cen.units')->pluck('unt_namesh', 'unt_id');
        $detailsRouteName = 'nrdi.purchase_cases_new.show';

        // Metrics
        $totalVolume = $pending->sum('pcs_price');
        $caseCount = $pending->count();
        $openCount = $open->count();
        $closedCount = $closed->count();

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
            'pending', 'open', 'closed', 'actionTaken', 'unitNameMap', 'area', 'pageTitle',
            'detailsRouteName', 'totalVolume', 'caseCount', 'openCount', 'closedCount', 'actionTakenCount',
            'projectCodes', 'stageDates'
        ));
    }

    /**
     * Show the detailed view for approval
     */
    public function show($id)
    {
        try {
            \Illuminate\Support\Facades\Artisan::call('view:clear');
            \Illuminate\Support\Facades\Artisan::call('route:clear');
            \Illuminate\Support\Facades\Artisan::call('config:clear');
        } catch (\Exception $e) {}

        $user = Auth::user();
        $area = strtolower(trim($user->acc_untarea));
        if (in_array($area, ['proc', 'prc'], true)) $area = 'proc';
        
        $purchase = Purchase::with(['unit', 'items.employee', 'quotes.firm', 'noQuotes.firm', 'project', 'attachments', 'decisions.account', 'currentSubstatus', 'firm'])
            ->findOrFail($id);
        $this->authorize('view', $purchase);

        // Fetch Live Financials from cen.heads
        $project = $purchase->project;
        if ($project) {
            $totalSpent = Purchase::where('pcs_hed_id', $project->prj_id)
                ->where('pcs_status', 'Approved')
                ->sum('pcs_price');
            $project->hed_balance = ($project->prj_aprvcost ?? 0) - $totalSpent;
        }
        $head = $project;

        // Load division name
        $divisionName = DB::table('cen.units')->where('unt_id', $purchase->pcs_unt_id)->value('unt_name');

        // Check if user is authorized to approve
        $context = \App\Services\Auth\UserAccessContext::forUser($user);
        $isDlog = (method_exists($user, 'isDlog') && $user->isDlog()) || in_array($area, ['log', 'dlog', 'logistics'], true);
        $isDdg = $context->isDdg() || $area === 'hqs';
        $checkArea = $isDlog ? 'log' : ($isDdg ? 'hqs' : $area);
        $canApprove = $this->approvalService->canApprove($checkArea, (float)($purchase->pcs_price ?? 0), $purchase);
        $firms = \App\Models\Firm::orderBy('frm_name')->get();


        // Titles for show view
        $titleMap = [
            'proc' => 'DProc Scrutiny Case',
            'fin'  => 'DFin Financial Review',
            'rdw'  => 'MD Approval Case',
            'hqs'  => 'DDG Approval Case',
            'nrdi' => 'DG Approval Case',
            'log'  => 'Director Logistics (DLOG) Scrutiny Case',
            'dlog' => 'Director Logistics (DLOG) Scrutiny Case',
            'it'   => 'Staff Officer IT (SO IT) Scrutiny Case',
        ];
        $pageTitle = ($isDlog ? 'Director Logistics (DLOG) Scrutiny Case' : ($isDdg ? 'DDG Approval Case' : null)) ?? ($titleMap[$area] ?? 'Purchase Case Details');

        // Financial Intelligence (Legacy Logic)
        $headId = $purchase->pcs_hed_id ?: $purchase->pcs_effhed_id;
        $finService = app(\App\Services\FinancialIntelligenceService::class);
        $head = $headId ? $finService->getHeadStatus($headId) : (object)[];
        $subheads = $headId ? $finService->getSubheadBreakdown($headId) : [];

        // Recent Approved Cases for the same project/head
        $recentApproved = Purchase::withCount('items')
            ->where(function($q) use ($headId) {
                if ($headId) {
                    $q->where('pcs_hed_id', $headId)->orWhere('pcs_effhed_id', $headId);
                }
            })
            ->where(function($q) {
                $q->whereRaw('LOWER(pcs_status) = ?', ['approved'])
                  ->orWhere('pcs_status', 'Approved');
            })
            ->where('pcs_id', '!=', $purchase->pcs_id)
            ->orderBy('pcs_date', 'desc')
            ->orderBy('pcs_id', 'desc')
            ->limit(10)
            ->get();

        // Fallback: If no approved cases exist for this specific project head, show recent approved cases of any project
        if ($recentApproved->isEmpty()) {
            $recentApproved = Purchase::withCount('items')
                ->where(function($q) {
                    $q->whereRaw('LOWER(pcs_status) = ?', ['approved'])
                      ->orWhere('pcs_status', 'Approved');
                })
                ->where('pcs_id', '!=', $purchase->pcs_id)
                ->orderBy('pcs_date', 'desc')
                ->orderBy('pcs_id', 'desc')
                ->limit(10)
                ->get();
        }

        $currentAuthority = $purchase->current_stage_display ?? $this->approvalService->getStatusDisplayName($purchase->pcs_status);
        $nextAuthority = $this->approvalService->getNextAuthorityName($purchase, $area);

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
            'purchase', 'head', 'canApprove', 'area', 'pageTitle', 
            'divisionName', 'canEdit', 'firms', 'subheads', 'currentAuthority', 'nextAuthority', 'recentApproved',
            'employees', 'projectSubheads'
        ));
    }

    /**
     * Render printable official A4 case sheet for any authorized viewer.
     */
    public function printCase($id)
    {
        $purchase = Purchase::with([
            'unit',
            'items.employee',
            'quotes.firm',
            'noQuotes.firm',
            'project',
            'attachments',
            'decisions.account',
            'currentSubstatus',
            'firm',
            'itLetter',
        ])->findOrFail($id);

        $this->authorize('view', $purchase);

        $divisionName = DB::table('cen.units')->where('unt_id', $purchase->pcs_unt_id)->value('unt_name') ?? 'Division Office';
        $headId = $purchase->pcs_hed_id ?: $purchase->pcs_effhed_id;
        $finService = app(\App\Services\FinancialIntelligenceService::class);
        $head = $headId ? $finService->getHeadStatus($headId) : (object)[];
        $currentAuthority = $purchase->current_stage_display ?? $this->approvalService->getStatusDisplayName($purchase->pcs_status);

        // Material / fulfillment receipts (if goods/services received)
        $receipts = DB::table('pur.purreceipts')
            ->where('prt_pcs_id', $purchase->pcs_id)
            ->orderBy('prt_id')
            ->get();

        // Chronological seat-wise remarks trail
        $remarksList = $purchase->decisions
            ->where('pdec_action', '!=', 'save_draft')
            ->sortBy(fn($d) => [$d->created_at ? strtotime((string)$d->created_at) : 0, $d->pdec_id])
            ->values()
            ->map(function ($d) {
                $actionRaw = strtolower(trim((string) $d->pdec_action));
                $tone = 'normal';
                if (in_array($actionRaw, ['approve', 'approved', 'fulfill', 'fulfilled'], true)) {
                    $tone = 'approve';
                } elseif (in_array($actionRaw, ['return', 'returned', 'reverse_case', 'dproc_save'], true)) {
                    $tone = 'return';
                } elseif (in_array($actionRaw, ['reject', 'not_approved', 'cancel', 'cancelled'], true)) {
                    $tone = 'reject';
                }

                $actionLabel = match($actionRaw) {
                    'forward'         => 'Forwarded' . ($d->pdec_to_status ? ' → ' . $d->pdec_to_status : ''),
                    'forward_negative'=> 'Forwarded (With Observations)' . ($d->pdec_to_status ? ' → ' . $d->pdec_to_status : ''),
                    'return'          => 'Returned' . ($d->pdec_to_status ? ' → ' . $d->pdec_to_status : ''),
                    'approve'         => 'Approved',
                    'reject', 'not_approved' => 'Not Approved',
                    'cancel'          => 'Cancelled',
                    'float_to_proc'   => 'Floated to Procurement',
                    'reshare_to_proc' => 'Re-shared with Procurement',
                    'dproc_save'      => 'Procurement Scrutiny Completed',
                    'reverse_case'    => 'Reversed Case',
                    default           => ucwords(str_replace('_', ' ', (string) $d->pdec_action)),
                };

                return [
                    'actor'     => $d->account->acc_name ?? 'Authorized Officer',
                    'seat'      => strtoupper(trim((string) ($d->pdec_role ?: $d->pdec_from_status ?: 'Officer'))),
                    'action'    => $actionLabel,
                    'tone'      => $tone,
                    'timestamp' => $d->created_at ? \Carbon\Carbon::parse($d->created_at)->format('d M Y, h:i A') : '—',
                    'remarks'   => $d->pdec_remarks ?? '',
                ];
            })
            ->all();

        // Consolidated attached files (Case Attachments + Vendor Quotation Attachments)
        $enclosuresList = [];
        $imageExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

        foreach ($purchase->attachments->filter(fn($a) => !empty(trim((string)$a->pat_path))) as $att) {
            $normPath = str_replace('\\', '/', (string)$att->pat_path);
            $fn = basename($normPath);
            $fnLower = strtolower($fn);
            $typeLabel = trim((string)($att->pat_type ?: ''));
            if ($typeLabel === '' || strtolower($typeLabel) === 'attachment') {
                $typeLabel = match(true) {
                    str_starts_with($fnLower, 'frm-') => 'Form',
                    str_starts_with($fnLower, 'min-') => 'Minute',
                    str_starts_with($fnLower, 'san-') => 'Sanction',
                    str_starts_with($fnLower, 'fs-')  => 'Financial Status',
                    str_starts_with($fnLower, 'app-') => 'Approval',
                    str_starts_with($fnLower, 'aip-') => 'Approval in Principal',
                    str_starts_with($fnLower, 'mrr-') => 'Market Research Report',
                    str_starts_with($fnLower, 'wo-')  => 'Work Order',
                    str_starts_with($fnLower, 'pcs-') => 'Case Document',
                    default => $fn,
                };
            }
            $ext = strtolower(pathinfo($normPath, PATHINFO_EXTENSION));
            $uploadedBy = null;
            if (!empty($att->pat_acc_id)) {
                $uploadedBy = DB::table('cen.accounts')->where('acc_id', $att->pat_acc_id)->value('acc_name');
            }
            $enclosuresList[] = [
                'title'       => $typeLabel,
                'filename'    => $fn,
                'source'      => 'Case Attachment',
                'uploaded_by' => $uploadedBy ?: ($divisionName ?: 'Division / Office'),
                'meta'        => strtoupper($ext ?: 'FILE'),
                'url'         => route('purchase.quote_attachment.view', $att->pat_id),
                'is_image'    => in_array($ext, $imageExts, true),
                'is_pdf'      => $ext === 'pdf',
            ];
        }

        // Vendor quote documents linked via pat_objtype = 'qte'
        $quoteIds = $purchase->quotes->pluck('qte_id')->filter()->values()->all();
        if (!empty($quoteIds)) {
            $quotesById = $purchase->quotes->keyBy('qte_id');
            $quoteAtts = DB::table('pur.purattachments')
                ->where('pat_objtype', 'qte')
                ->whereIn('pat_objid', $quoteIds)
                ->whereNotNull('pat_path')
                ->where('pat_path', '<>', '')
                ->get();

            foreach ($quoteAtts as $qAtt) {
                $normPath = str_replace('\\', '/', (string)$qAtt->pat_path);
                $fn = basename($normPath);
                $ext = strtolower(pathinfo($normPath, PATHINFO_EXTENSION));
                $qObj = $quotesById->get($qAtt->pat_objid);
                $firmName = $qObj?->firm?->frm_name ?? $qObj?->qte_firmname ?? 'Vendor';
                $isWinner = (bool)($qObj?->qte_recomm ?? false);
                $qUploadedBy = null;
                if (!empty($qAtt->pat_acc_id)) {
                    $qUploadedBy = DB::table('cen.accounts')->where('acc_id', $qAtt->pat_acc_id)->value('acc_name');
                }

                $enclosuresList[] = [
                    'title'       => 'Quotation: ' . $firmName . ($isWinner ? ' (Selected)' : ''),
                    'filename'    => $fn,
                    'source'      => $isWinner ? 'Winning Quote' : 'Vendor Quotation',
                    'uploaded_by' => $qUploadedBy ?: ($purchase->decisions->where('pdec_action', 'dproc_save')->first()?->account?->acc_name ?? 'Procurement / Initiator'),
                    'meta'        => strtoupper($ext ?: 'FILE'),
                    'url'         => route('purchase.quote_attachment.view', $qAtt->pat_id),
                    'is_image'    => in_array($ext, $imageExts, true),
                    'is_pdf'      => $ext === 'pdf',
                ];
            }
        }

        return view('nrdi.purchase_cases_new.print', compact(
            'purchase', 'head', 'divisionName', 'currentAuthority', 'receipts', 'remarksList', 'enclosuresList'
        ));
    }



    /**
     * Process decision (Forward, Return, Approve, Reject)
     */
    public function action(Request $request, $id)
    {
        $request->validate([
            'action' => 'required|in:forward,forward_negative,return,approve,reject,not_approved,cancel,save_draft,dproc_save,float_to_proc,reshare_to_proc',
            'remarks' => 'nullable|string',
            'target_status' => 'nullable|string',
        ]);

        $purchase = Purchase::findOrFail($id);
        $this->authorize('processAction', [$purchase, $request->action]);
        $remarks = $request->remarks ?: 'No remarks provided.';
        
        try {
            $this->approvalService->processDecision(
                $case = $purchase, 
                $action = $request->action, 
                $remarks = $remarks, 
                $targetStage = $request->target_status
            );
            
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => true, 'message' => 'Remarks saved successfully!']);
            }

            return redirect()->route('nrdi.purchase_cases_new.index')->with('success', 'Action completed successfully!');
        } catch (\Exception $e) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            return back()->with('error', 'Error: ' . $e->getMessage());
        }
    }

    /**
     * Reverse an Approved, Fulfilled, or Closed purchase case to Under Process (Finance)
     */
    public function reverse(Request $request, $id)
    {
        $request->validate([
            'remarks' => 'required|string|min:3|max:2000',
        ]);

        $purchase = Purchase::findOrFail($id);
        $this->authorize('reverse', $purchase);

        try {
            $user = Auth::user();
            $this->approvalService->reverseCase($purchase, $user, $request->remarks);

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Purchase case reversed to Under Process successfully! The case is now in your Pending Actions queue.'
                ]);
            }

            return redirect()->route('nrdi.purchase_cases_new.finance.show', $purchase->pcs_id)
                ->with('success', 'Purchase case reversed to Under Process successfully! The case is now in your Pending Actions queue.');
        } catch (\Exception $e) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            return back()->with('error', 'Reversal failed: ' . $e->getMessage());
        }
    }

    /**
     * Toggle or update MTSS submission status for an approved purchase case (Finance only)
     */
    public function toggleMtss(Request $request, $id)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $area = strtolower(trim((string)($user->acc_untarea ?? '')));
        $isFinance = in_array($area, ['fin', 'finance', 'dfinance'], true) 
            || (method_exists($user, 'isFinance') && $user->isFinance());

        if (!$isFinance) {
            return response()->json([
                'success' => false, 
                'message' => 'Permission denied. Only Finance Directorate can submit documents to MTSS.'
            ], 403);
        }

        $purchase = Purchase::findOrFail($id);

        if (strtolower(trim((string)$purchase->pcs_status)) !== 'approved') {
            return response()->json([
                'success' => false, 
                'message' => 'Only Approved purchase cases can be marked as sent to MTSS.'
            ], 422);
        }

        if ($request->has('status')) {
            $newStatus = (bool) $request->input('status');
        } else {
            $newStatus = !$purchase->pcs_mtss_sent;
        }

        // Prevent accidental unsend: require explicit 'unsend' confirmation phrase
        if ($purchase->pcs_mtss_sent && !$newStatus) {
            $confirmPhrase = strtolower(trim((string)$request->input('confirm_phrase', '')));
            if ($confirmPhrase !== 'unsend') {
                return response()->json([
                    'success' => false,
                    'message' => "Confirmation failed. You must type 'unsend' to revert MTSS submission status."
                ], 422);
            }
        }

        $purchase->pcs_mtss_sent = $newStatus;
        $purchase->pcs_mtss_date = $newStatus ? now() : null;
        $purchase->save();

        // Audit Trail Decision
        try {
            \App\Models\PurDecision::create([
                'pdec_pcs_id'      => $purchase->pcs_id,
                'pdec_acc_id'      => $user->acc_id,
                'pdec_role'        => $user->acc_desigshort ?: 'Finance',
                'pdec_action'      => $newStatus ? 'send_to_mtss' : 'revert_mtss',
                'pdec_from_status' => $purchase->pcs_status,
                'pdec_to_status'   => $purchase->pcs_status,
                'pdec_remarks'     => $newStatus ? 'Case documents submitted/sent to MTSS' : 'MTSS submission reverted',
                'pdec_amount'      => $purchase->pcs_price,
            ]);
        } catch (\Throwable $t) {
            // Log decision failure silently if optional
        }

        return response()->json([
            'success' => true,
            'pcs_id' => $purchase->pcs_id,
            'is_sent' => $newStatus,
            'date_formatted' => $purchase->pcs_mtss_date ? \Carbon\Carbon::parse($purchase->pcs_mtss_date)->format('d M, Y') : null,
            'message' => $newStatus ? 'Case documents marked as Sent to MTSS.' : 'MTSS submission reverted.'
        ]);
    }
}

