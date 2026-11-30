<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurchaseInitiationController extends Controller
{
    /**
     * Display the Division Initiation Dashboard
     */
    public function index()
    {
        $user = Auth::user();
        if (!$user) return redirect()->route('login');

        $userArea = strtolower(trim((string) ($user->acc_untarea ?? '')));
        $isHqOrProc = in_array($userArea, ['rdw', 'hqs', 'nrdi', 'rdwprj', 'prjrdw', 'fin', 'proc', 'prc'], true);

        if ($user->isMyDepartmentMode()) {
            $isHqOrProc = false;
        }

        if ($isHqOrProc) {
            $lower = 0;
            $upper = 99999999;
        } else {
            [$lower, $upper] = $user->acc_lowers == 0
                ? [$user->acc_lowerm, $user->acc_upperm]
                : [$user->acc_lowers, $user->acc_uppers];
        }

        $unitId = $user->acc_unt_id;

        // Fetch all cases initiated by this unit/division with rich context
        $purchases = Purchase::with(['project', 'latestDecision.account', 'items', 'quotes.firm', 'decisions', 'currentSubstatus'])
            ->where(function($q) use ($user, $lower, $upper) {
                $userUnitId = (int) ($user->acc_unt_id ?? 0);
                if ($user->isMyDepartmentMode() && $userUnitId) {
                    $q->where('pcs_unt_id', $userUnitId)
                      ->orWhere('pcs_intunt_id', $userUnitId);
                } else {
                    $q->where(function($sub) use ($userUnitId, $lower, $upper) {
                        if ($userUnitId) {
                            $sub->where('pcs_unt_id', $userUnitId)
                                ->orWhere('pcs_intunt_id', $userUnitId);
                        }
                        if ($lower > 0 && $upper > 0) {
                            $sub->orWhereBetween('pcs_unt_id', [$lower, $upper])
                                ->orWhereBetween('pcs_intunt_id', [$lower, $upper]);
                        }
                    });
                }
            })
            ->orderBy('pcs_id', 'desc')
            ->get();

        $actionReqCases = $purchases->filter(function($p) use ($user, $unitId) {
            $status = strtolower(trim($p->pcs_status));
            if (in_array($status, ['fulfilled', 'completed', 'cancelled', 'rejected', 'not approved', 'approved'])) {
                return false;
            }

            $latest = $p->latestDecision;

            // 1. Initial Draft:
            if ($status === 'draft') {
                $hasFloatedOrForwarded = $p->decisions->contains(fn($d) => in_array($d->pdec_action, ['float_to_proc', 'reshare_to_proc', 'forward', 'forward_negative']));
                if ($hasFloatedOrForwarded) {
                    return false; // Floated / forwarded into pipeline
                }
                return true; // Unfloated initial draft
            }

            // 2. Active cases (Returned or Under Approval):
            $currentStage = $p->currentSubstatus?->pss_stage;
            $isWithDivision = ($currentStage === 'Division');

            $isLatestByMyUnit = ($latest && (int)($latest->account?->acc_unt_id ?? 0) === (int)$unitId);
            $isLatestByMe = ($latest && (int)$latest->pdec_acc_id === (int)$user->acc_id);
            $isDivisionAction = ($isLatestByMyUnit || $isLatestByMe) && in_array($latest->pdec_action, ['forward', 'forward_negative', 'float_to_proc', 'reshare_to_proc']);

            if ($isDivisionAction) {
                return false; // Division forwarded it out -> in Open pipeline
            }

            if ($isWithDivision || $status === 'returned') {
                return true; // In Division's hands -> Action Required!
            }

            return false;
        });

        $initiatedCases = $purchases->filter(function($p) use ($actionReqCases) {
            $status = strtolower(trim($p->pcs_status));
            if (in_array($status, ['fulfilled', 'partially fulfilled', 'completed', 'cancelled', 'rejected', 'not approved'])) return false;
            return !$actionReqCases->contains('pcs_id', $p->pcs_id);
        });

        $completedCases = $purchases->filter(function($p) {
            $status = strtolower(trim($p->pcs_status));
            return in_array($status, ['fulfilled', 'partially fulfilled', 'completed', 'cancelled', 'rejected', 'not approved']);
        });

        $pageTitle = "PC Initiation Hub";
        $detailsRouteName = 'purchase.initiation.show'; // New dedicated route

        // Financial Intelligence Summary
        $finService = app(\App\Services\FinancialIntelligenceService::class);
        $head = DB::table('cen.heads')->where('hed_unt_id', $unitId)->orWhereBetween('hed_unt_id', [$lower, $upper])->first();
        $finSummary = null;
        if ($head) {
            $s = $finService->getHeadStatus($head->hed_id);
            $alloc = (float)($s->prj_share ?? 0);
            if ($alloc <= 0 && isset($s->rdw_share)) {
                $rdw = (float)($s->rdw_share ?? 0);
                $cf  = (float)($s->cf_share ?? ($s->csrf_share ?? 0));
                if ($rdw > 0) $alloc = max(0, $rdw - $cf);
            }
            if ($alloc <= 0) {
                $alloc = (float)($s->allocation ?? 0);
            }
            $finSummary = [
                'allocation' => $alloc,
                'received' => $s->received,
                'expenditure' => $s->expenditure,
                'commitments' => $s->commitments,
                'in_process' => $s->in_process,
                'balance' => $s->balance,
                'available' => $s->available
            ];
        }

        return view('purchase.initiation.index', compact(
            'purchases', 'pageTitle', 'detailsRouteName', 'unitId',
            'initiatedCases', 'actionReqCases', 'completedCases', 'finSummary'
        ));
    }

    /**
     * Show the detailed view for Division Initiation (Editable if Draft)
     */
    public function show($id)
    {
        $user = Auth::user();
        $isDProc = str_contains(strtolower(trim($user->acc_untarea)), 'proc') || str_contains(strtolower(trim($user->acc_untarea)), 'prc');
        
        $query = Purchase::with(['items.employee', 'quotes.firm', 'noQuotes.firm', 'project', 'attachments', 'decisions.account', 'firm']);
        
        $userArea = strtolower(trim((string) ($user->acc_untarea ?? '')));
        $isHqOrProc = in_array($userArea, ['rdw', 'hqs', 'nrdi', 'rdwprj', 'prjrdw', 'fin', 'proc', 'prc'], true);

        if ($isHqOrProc) {
            $lower = 0;
            $upper = 99999999;
        } else {
            [$lower, $upper] = $user->acc_lowers == 0
                ? [$user->acc_lowerm, $user->acc_upperm]
                : [$user->acc_lowers, $user->acc_uppers];
        }

        $query->where(function($q) use ($user, $lower, $upper) {
            $q->where('pcs_unt_id', $user->acc_unt_id)
              ->orWhereBetween('pcs_unt_id', [$lower, $upper]);
        });


        $purchase = $query->findOrFail($id);


        $service = app(\App\Services\PurchaseApprovalService::class);
        $currentAuthority = $service->getStatusDisplayName($purchase->pcs_status);
        $nextAuthority = $service->getNextAuthorityName($purchase, 'prj'); // prj is Division

        // Financial Intelligence (Legacy Logic)
        $headId = $purchase->pcs_hed_id ?: $purchase->pcs_effhed_id;
        $finService = app(\App\Services\FinancialIntelligenceService::class);
        $fin = $headId ? $finService->getHeadStatus($headId) : (object)[];
        $subheads = $headId ? $finService->getSubheadBreakdown($headId) : [];
        $head = $fin;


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
                ->limit(10)
                ->get();
        }

        $firms = \App\Models\Firm::orderBy('frm_name')->get();
        $canEdit = in_array(strtolower($purchase->pcs_status), ['draft', 'returned']);
        $pageTitle = "Initiation Details: " . $purchase->pcs_title;
        $area = 'prj';

        $employees = collect();
        if ($purchase->pcs_type === 'Rb') {
            $userArea = strtolower(trim((string) ($user->acc_untarea ?? '')));
            $isHqOrProc = in_array($userArea, ['rdw', 'hqs', 'nrdi', 'rdwprj', 'prjrdw', 'fin', 'proc', 'prc'], true);

            if ($isHqOrProc || empty($user->acc_unt_id)) {
                $lower = 0;
                $upper = 99999999;
            } else {
                $lower = (int) ($user->acc_lowers == 0 ? $user->acc_lowerm : $user->acc_lowers);
                $upper = (int) ($user->acc_lowers == 0 ? $user->acc_upperm : $user->acc_uppers);
            }

            $employees = DB::table('hr.emps')
                ->where(function($q) use ($user, $lower, $upper, $isHqOrProc) {
                    if (!$isHqOrProc && $user->acc_unt_id) {
                        $q->where('emp_unt_id', $user->acc_unt_id);
                        if ($lower > 0 && $upper > 0) {
                            $q->orWhereBetween('emp_unt_id', [$lower, $upper]);
                        }
                    }
                })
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

        $projectSubheads = $headId ? DB::table('fin.subheads')->where('sbh_hed_id', $headId)->pluck('sbh_name')->all() : [];

        return view('nrdi.purchase_cases_new.show', compact('purchase', 'head', 'firms', 'pageTitle', 'canEdit', 'currentAuthority', 'nextAuthority', 'area', 'subheads', 'projectSubheads', 'recentApproved', 'employees'));
    }

    /**
     * Initiate a data revision for a Petty Purchase Case.
     * Legacy pur_purcasespetty_detail.bas:245.
     */
    public function reversePetty(Request $request, $id, \App\Services\DataRevisionService $revisionService)
    {
        \Illuminate\Support\Facades\Gate::authorize('initiate', \App\Models\AudRev::class);

        $user = Auth::user();
        $purchase = Purchase::findOrFail($id);

        $userArea = strtolower(trim((string) ($user->acc_untarea ?? '')));
        $isProcOrAdmin = in_array($userArea, ['proc', 'prc', 'rdw', 'hqs', 'it'], true) || ($user->acc_username === 'superadminrdw');

        if (!$isProcOrAdmin) {
            if (!app(\App\Services\Auth\DataScopeService::class)->canAccessUnit($user, (int) $purchase->pcs_unt_id)) {
                abort(403, 'Unauthorized. Purchase Case is outside your unit scope.');
            }
        }

        $reason = $request->input('rev_reason') ?: $request->input('reason');

        $revision = $revisionService->createDataRevision(
            revObject: 'Purchase Case',
            objectId: $purchase->pcs_id,
            unitId: (int) $purchase->pcs_unt_id,
            revType: \App\Enums\RevType::FULL_CASCADE,
            revRef: null,
            revObjectExt: null,
            intUnitId: (int) ($purchase->pcs_intunt_id ?? $user->acc_unt_id ?? $purchase->pcs_unt_id),
            revReason: $reason
        );

        return redirect()->route('admin.reversals.show', $revision->rev_id)
            ->with('success', "Data revision draft #{$revision->rev_id} for Petty Purchase Case #{$id} created successfully.");
    }

    /**
     * Initiate a data revision for a TA/DA Purchase Case.
     * Legacy pur_purcasestada_detail.bas:241.
     */
    public function reverseTada(Request $request, $id, \App\Services\DataRevisionService $revisionService)
    {
        \Illuminate\Support\Facades\Gate::authorize('initiate', \App\Models\AudRev::class);

        $user = Auth::user();
        $purchase = Purchase::findOrFail($id);

        $userArea = strtolower(trim((string) ($user->acc_untarea ?? '')));
        $isProcOrAdmin = in_array($userArea, ['proc', 'prc', 'rdw', 'hqs', 'it'], true) || ($user->acc_username === 'superadminrdw');

        if (!$isProcOrAdmin) {
            if (!app(\App\Services\Auth\DataScopeService::class)->canAccessUnit($user, (int) $purchase->pcs_unt_id)) {
                abort(403, 'Unauthorized. Purchase Case is outside your unit scope.');
            }
        }

        $reason = $request->input('rev_reason') ?: $request->input('reason');

        $revision = $revisionService->createDataRevision(
            revObject: 'Purchase Case',
            objectId: $purchase->pcs_id,
            unitId: (int) $purchase->pcs_unt_id,
            revType: \App\Enums\RevType::FULL_CASCADE,
            revRef: null,
            revObjectExt: null,
            intUnitId: (int) ($purchase->pcs_intunt_id ?? $user->acc_unt_id ?? $purchase->pcs_unt_id),
            revReason: $reason
        );

        return redirect()->route('admin.reversals.show', $revision->rev_id)
            ->with('success', "Data revision draft #{$revision->rev_id} for TA/DA Purchase Case #{$id} created successfully.");
    }


    /**
     * Pull back a case from HQ to Division (Hold/Revert)
     */
    public function holdCase($id)
    {
        $purchase = Purchase::with('currentSubstatus')->findOrFail($id);
        $this->authorize('update', $purchase);
        
        // Security check
        if ($purchase->pcs_unt_id != Auth::user()->acc_unt_id) {
            return back()->with('error', 'Unauthorized access.');
        }

        // Fix #3: Gate on substatus stage, not pcs_status.
        // Only allow hold if case is at DFinance (first post-Division stage)
        $currentStage = $purchase->currentSubstatus?->pss_stage;
        if ($currentStage !== 'DFinance') {
            return back()->with('error', 'Case cannot be held — it has already been processed beyond Finance.');
        }

        return DB::transaction(function () use ($purchase, $currentStage) {
            $purchase->pcs_status = 'Draft';
            $purchase->save();

            // Transition substatus back to Division
            \App\Models\PurCaseSubstatus::where('pss_pcs_id', $purchase->pcs_id)
                ->where('pss_is_current', true)
                ->update(['pss_is_current' => false, 'pss_until' => now()]);

            \App\Models\PurCaseSubstatus::create([
                'pss_pcs_id'    => $purchase->pcs_id,
                'pss_stage'     => 'Division',
                'pss_is_current'=> true,
                'pss_since'     => now(),
            ]);

            // Record the hold action in the decision trail
            DB::table('pur.purdecisions')->insert([
                'pdec_pcs_id' => $purchase->pcs_id,
                'pdec_role' => 'Initiator',
                'pdec_acc_id' => Auth::id(),
                'pdec_action' => 'hold',
                'pdec_remarks' => 'Case held by Division for internal review/corrections.',
                'pdec_from_status' => $currentStage,
                'pdec_to_status' => 'Division',
                'created_at' => now()
            ]);

            return back()->with('success', 'Case has been pulled back to Draft and is now editable.');
        });
    }

    public function save(Request $request, $id)
    {
        $op = (string) $request->input('op', '');
        $rules = [
            'op' => 'required|in:save_title,save_remarks,save_metadata,save_tax,add_files,delete_file,add_item,edit_item,delete_item,add_quote,delete_quote,upload_quote_file,add_noquote,delete_noquote',
        ];

        if ($op === 'save_title') {
            $rules['pcs_title'] = 'required|string|max:500';
        } elseif ($op === 'save_tax') {
            $rules['tax_type'] = 'required|in:GST,SST,gst,sst';
            $rules['tax_percent'] = 'required|numeric|min:0|max:100';
        } elseif ($op === 'save_remarks') {
            $rules['pcs_remarks'] = 'nullable|string';
        } elseif ($op === 'save_metadata') {
            $rules['subhead'] = 'nullable|string|max:255';
            $rules['pcs_frm_id'] = 'nullable|integer';
        } elseif ($op === 'add_files') {
            $rules['doc_title'] = 'nullable|string|max:255';
            $rules['doc_type'] = 'nullable|string|max:255';
            $rules['attachments'] = 'nullable|array';
            $rules['attachments.*'] = 'file|mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx|max:20480';
            $rules['file'] = 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx|max:20480';
        } elseif ($op === 'delete_file') {
            $rules['pat_id'] = 'required|integer';
        } elseif ($op === 'add_item') {
            $rules['item_desc'] = 'nullable|string|max:2000';
            $rules['item_qty'] = 'nullable|numeric|min:0.0001';
            $rules['item_qtyunit'] = 'nullable|string|max:50';
            $rules['item_price'] = 'nullable|numeric|min:0';
            $rules['item_type'] = 'nullable|integer';
            $rules['item_subtype'] = 'nullable|string|max:255';
            $rules['item_type2'] = 'nullable|integer';
            $rules['item_subhead'] = 'nullable|string|max:255';
            $rules['emp_id'] = 'nullable|string|max:50';
        } elseif ($op === 'edit_item') {
            $rules['pci_id'] = 'required|integer';
            $rules['item_desc'] = 'nullable|string|max:2000';
            $rules['item_qty'] = 'nullable|numeric|min:0.0001';
            $rules['item_qtyunit'] = 'nullable|string|max:50';
            $rules['item_price'] = 'nullable|numeric|min:0';
            $rules['item_type'] = 'nullable|integer';
            $rules['item_subtype'] = 'nullable|string|max:255';
            $rules['item_type2'] = 'nullable|integer';
            $rules['item_subhead'] = 'nullable|string|max:255';
            $rules['emp_id'] = 'nullable|string|max:50';
        } elseif ($op === 'delete_item') {
            $rules['pci_id'] = 'required|integer';
        } elseif ($op === 'add_quote') {
            $rules['firm_name'] = 'required|string|max:255';
            $rules['item_prices'] = 'array';
            $rules['item_prices.*'] = 'numeric|min:0';
            $rules['quote_file'] = 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:15360';
        } elseif ($op === 'delete_quote') {
            $rules['qte_id'] = 'required|integer';
        } elseif ($op === 'upload_quote_file') {
            $rules['qte_id'] = 'required|integer';
            $rules['quote_file'] = 'required|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:15360';
        } elseif ($op === 'add_noquote') {
            $rules['nqt_frm_id'] = 'required|integer';
        } elseif ($op === 'delete_noquote') {
            $rules['nqt_id'] = 'required|integer';
        }

        $request->validate($rules);

        $user = Auth::user();
        $isDProc = str_contains(strtolower(trim($user->acc_untarea ?? '')), 'proc') || str_contains(strtolower(trim($user->acc_untarea ?? '')), 'prc');

        if ($op === 'add_files') {
            // Any authenticated user with view access can upload case attachments across all stages
            $purchase = Purchase::findOrFail($id);
            $this->authorize('view', $purchase);
        } elseif ($op === 'delete_file') {
            return response()->json([
                'ok' => false,
                'message' => 'Permission denied: Deletion of attachments is permanently disabled.'
            ], 403);
        } else {
            if ($isDProc) {
                $purchase = Purchase::findOrFail($id);
            } else {
                $unitId = $user->acc_unt_id;
                [$lower, $upper] = $user->acc_lowers == 0
                    ? [$user->acc_lowerm, $user->acc_upperm]
                    : [$user->acc_lowers, $user->acc_uppers];

                $query = Purchase::query();
                $query->where(function($q) use ($unitId, $lower, $upper) {
                    $q->where('pcs_unt_id', $unitId)
                      ->orWhereBetween('pcs_unt_id', [$lower, $upper]);
                });
                $purchase = $query->findOrFail($id);
            }
            $this->authorize('update', $purchase);
        }

        // Restrict quote operations strictly to Procurement and the initiating Division
        if (in_array($op, ['add_quote', 'delete_quote', 'upload_quote_file'], true)) {
            $userArea = strtolower(trim((string)($user->acc_untarea ?? '')));
            $isProc = str_contains($userArea, 'proc') || str_contains($userArea, 'prc') || ($user->acc_username === 'superadminrdw');
            $isInitiatorDivision = ($purchase->pcs_unt_id == $user->acc_unt_id) || ($purchase->pcs_intunt_id == $user->acc_unt_id);

            if (!$isProc && !$isInitiatorDivision) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Unauthorized: Quotations can only be added or modified by Procurement or the initiating Division.',
                    'pcsId' => (int) $purchase->pcs_id
                ], 403);
            }
        }

        $result = DB::transaction(function () use ($request, $purchase, $op) {
            if ($op === 'save_title') {
                $purchase->pcs_title = trim((string) $request->input('pcs_title'));
                $purchase->save();
                return ['ok' => true, 'message' => 'Title updated.', 'pcsId' => (int) $purchase->pcs_id];
            }

            if ($op === 'save_remarks') {
                $purchase->pcs_remarks = (string) $request->input('pcs_remarks', '');
                $purchase->save();
                return ['ok' => true, 'message' => 'Remarks updated.', 'pcsId' => (int) $purchase->pcs_id];
            }

            if ($op === 'save_tax') {
                // One explicit declaration for the whole case: which tax and at what
                // rate. It is stored as an amount (the schema has no rate column), so
                // resolveCaseTaxes() keeps it by rescaling it to the new base whenever
                // an item is edited afterwards - including a rate of 0, meaning "no tax".
                $declaredTax = [
                    'type'    => strtoupper(trim((string) $request->input('tax_type', 'GST'))),
                    'percent' => (float) $request->input('tax_percent', 0),
                ];

                $this->recalcCasePricing($purchase->pcs_id, $declaredTax);

                $case = DB::table('pur.purcases')->where('pcs_id', $purchase->pcs_id)->first();
                $applied = (float) (($case->pcs_inttax ?? 0) + ($case->pcs_midtax ?? 0));

                $message = $declaredTax['percent'] > 0
                    ? $declaredTax['type'] . ' set to ' . rtrim(rtrim(number_format($declaredTax['percent'], 2), '0'), '.')
                        . '% (PKR ' . number_format($applied, 2) . ').'
                    : 'Tax removed from this case.';

                return ['ok' => true, 'message' => $message, 'pcsId' => (int) $purchase->pcs_id];
            }

            if ($op === 'save_metadata') {
                if ($request->filled('subhead')) {
                    $subhead = trim((string)$request->input('subhead'));
                    $this->syncCaseSubheads($purchase->pcs_id, $subhead);
                }
                if ($request->filled('pcs_frm_id')) {
                    $purchase->pcs_frm_id = (int)$request->input('pcs_frm_id');
                    $purchase->save();
                }
                return ['ok' => true, 'message' => 'Details updated successfully.', 'pcsId' => (int) $purchase->pcs_id];
            }

            if ($op === 'add_files') {
                $files = $request->file('attachments', []);
                if (empty($files) && $request->hasFile('file')) {
                    $files = [$request->file('file')];
                }

                $docTitle = trim((string) $request->input('doc_title', $request->input('doc_type', '')));
                $count = 0;
                $insertedAttachment = null;
                $storage = app(\App\Services\FileStorageService::class);

                foreach ($files as $file) {
                    if (!$file || !$file->isValid()) {
                        continue;
                    }
                    $storedPath = $storage->store($file, 'pur', 'pcs-', (string) $purchase->pcs_id);
                    $finalType = $docTitle ?: ($file->getClientOriginalName() ?: 'Supporting Document');

                    $patId = DB::table('pur.purattachments')->insertGetId([
                        'pat_objtype' => 'pcs',
                        'pat_objid'   => $purchase->pcs_id,
                        'pat_type'    => $finalType,
                        'pat_path'    => $storedPath,
                    ], 'pat_id');

                    $insertedAttachment = [
                        'pat_id'   => $patId,
                        'id'       => $patId,
                        'title'    => $finalType,
                        'filename' => $file->getClientOriginalName(),
                        'url'      => \App\Facades\FileStorage::url($storedPath),
                    ];
                    $count++;
                }

                return [
                    'ok'         => true,
                    'message'    => "Attachment uploaded successfully.",
                    'pcsId'      => (int) $purchase->pcs_id,
                    'attachment' => $insertedAttachment
                ];
            }

            if ($op === 'delete_file') {
                return [
                    'ok'      => false,
                    'message' => 'Permission denied: Deletion of attachments is permanently disabled.',
                    'pcsId'   => (int) $purchase->pcs_id
                ];
            }

            if ($op === 'add_item') {
                $maxSerial = (int) (DB::table('pur.purcaseitems')->where('pci_pcs_id', $purchase->pcs_id)->max('pci_serial') ?? 0);
                $nextSerial = $maxSerial + 1;
                $desc = trim((string) $request->input('item_desc'));
                $qty = (float) $request->input('item_qty');
                $unit = trim((string) $request->input('item_qtyunit', $request->input('item_unit', 'num'))) ?: 'num';
                $empId = trim((string) $request->input('emp_id', ''));
                $itemPrice = (float) $request->input('item_price', 0);

                if ($purchase->pcs_type === 'Rb' && !empty($empId)) {
                    try {
                        $pricingService = app(\App\Services\PurchasePricingService::class);
                        $tadaData = $pricingService->getEmployeeTadaDetails($empId);
                        $itemPrice = $request->filled('item_price') ? (float)$request->input('item_price') : $tadaData['tada_amount'];
                        $desc = $desc ?: $tadaData['description'];
                        $qty = $qty > 0 ? $qty : 1;
                        $unit = $unit !== 'num' ? $unit : 'Days';
                    } catch (\Throwable $e) {
                        return ['ok' => false, 'message' => $e->getMessage(), 'pcsId' => (int) $purchase->pcs_id];
                    }
                }

                // Subhead resolution
                $caseSubhead = DB::table('pur.purcases_shd')
                    ->where('pcd_pcs_id', $purchase->pcs_id)
                    ->value('pcd_subhead');

                if (empty($caseSubhead)) {
                    $caseSubhead = ($purchase->pcs_type === 'Ps') ? 'Equipment' : 'Misc';
                    DB::table('pur.purcases_shd')->updateOrInsert(
                        ['pcd_pcs_id' => $purchase->pcs_id, 'pcd_subhead' => $caseSubhead],
                        ['pcd_type' => $purchase->pcs_type ?: 'Ps', 'pcd_ratio' => 1.0]
                    );
                }

                $itemSubhead = trim((string)$request->input('item_subhead', '')) ?: $caseSubhead;
                $itemType = (int)($request->input('item_type') ?? ($purchase->pcs_type === 'Rb' ? 3 : 7));
                $itemSubtype = trim((string)($request->input('item_subtype') ?? ($purchase->pcs_type === 'Rb' ? 'Travelling/Boarding/Lodging' : ($itemSubhead === 'Equipment' ? 'Parts' : $itemSubhead))));
                $itemType2 = null;
                if ($itemType != 3) {
                    $itemType2 = (int)($request->input('item_type2') ?? ($itemType == 2 ? 5 : 6));
                }

                $pciId = DB::table('pur.purcaseitems')->insertGetId([
                    'pci_pcs_id' => $purchase->pcs_id,
                    'pci_emp_id' => !empty($empId) ? $empId : null,
                    'pci_serial' => $nextSerial,
                    'pci_desc' => $desc,
                    'pci_qty' => $qty ?: 1,
                    'pci_qtyunit' => $unit,
                    'pci_price' => $itemPrice,
                    'pci_type' => $itemType,
                    'pci_subtype' => $itemSubtype ?: ($itemSubhead === 'Equipment' ? 'Parts' : 'Misc'),
                    'pci_type2' => $itemType2,
                    'pci_subhead' => $itemSubhead,
                ], 'pci_id');

                // On a Ps case the firms have yet to quote this line, so it starts at 0.
                // On a single-vendor Pt case the item price IS the vendor's price, and a
                // 0 here would wipe the new line's value off the case on the next recalc.
                $newQuoteItemPrice = $purchase->pcs_type === 'Pt' ? $itemPrice : 0;

                $quotes = DB::table('pur.quotes')->where('qte_pcs_id', $purchase->pcs_id)->get(['qte_id', 'qte_num']);
                foreach ($quotes as $q) {
                    DB::table('pur.quoteitems')->insert([
                        'qti_qte_id' => $q->qte_id,
                        'qti_pci_id' => $pciId,
                        'qti_price' => $newQuoteItemPrice,
                        'qti_qty' => $qty,
                        'qti_serial' => $nextSerial,
                        'qti_desc' => $desc,
                        'qti_qtyunit' => $unit,
                        'qti_pcsdesc' => $desc,
                    ]);
                }

                $this->syncSingleVendorQuoteItems($purchase);
                $this->recalcCasePricing($purchase->pcs_id);
                $this->syncCaseSubheads($purchase->pcs_id);
                return ['ok' => true, 'message' => 'Item added.', 'pcsId' => (int) $purchase->pcs_id];
            }

            if ($op === 'edit_item') {
                $pciId = (int) $request->input('pci_id');
                $desc = trim((string) $request->input('item_desc'));
                $qty = (float) $request->input('item_qty');
                $unit = trim((string) $request->input('item_qtyunit', $request->input('item_unit', 'num'))) ?: 'num';

                $item = DB::table('pur.purcaseitems')
                    ->where('pci_pcs_id', $purchase->pcs_id)
                    ->where('pci_id', $pciId)
                    ->first();

                if (!$item) {
                    return ['ok' => false, 'message' => 'Item not found.', 'pcsId' => (int) $purchase->pcs_id];
                }

                $updateData = [
                    'pci_desc' => $desc ?: $item->pci_desc,
                    'pci_qty' => $qty > 0 ? $qty : $item->pci_qty,
                    'pci_qtyunit' => $unit ?: $item->pci_qtyunit
                ];

                if ($request->has('item_price')) {
                    $updateData['pci_price'] = (float) $request->input('item_price');
                }
                if ($request->has('item_type')) {
                    $updateData['pci_type'] = (int) $request->input('item_type');
                }
                if ($request->has('item_subtype')) {
                    $updateData['pci_subtype'] = trim((string) $request->input('item_subtype'));
                }
                if ($request->has('item_type2')) {
                    $updateData['pci_type2'] = (int) $request->input('item_type2');
                }
                if ($request->has('item_subhead')) {
                    $updateData['pci_subhead'] = trim((string) $request->input('item_subhead'));
                }

                if ($request->has('emp_id')) {
                    $empId = trim((string) $request->input('emp_id'));
                    $updateData['pci_emp_id'] = !empty($empId) ? $empId : null;
                    if (!empty($empId) && $purchase->pcs_type === 'Rb') {
                        try {
                            $pricingService = app(\App\Services\PurchasePricingService::class);
                            $tadaData = $pricingService->getEmployeeTadaDetails($empId);
                            if (!$request->filled('item_price')) {
                                $updateData['pci_price'] = $tadaData['tada_amount'];
                            }
                            if (empty($desc) || str_contains((string)($item->pci_desc), 'TA/DA')) {
                                $updateData['pci_desc'] = $tadaData['description'];
                                $desc = $tadaData['description'];
                            }
                        } catch (\Throwable $e) {}
                    }
                }

                DB::table('pur.purcaseitems')
                    ->where('pci_pcs_id', $purchase->pcs_id)
                    ->where('pci_id', $pciId)
                    ->update($updateData);

                DB::table('pur.quoteitems')
                    ->where('qti_pci_id', $pciId)
                    ->update([
                        'qti_desc' => $updateData['pci_desc'],
                        'qti_qty' => $updateData['pci_qty'],
                        'qti_qtyunit' => $updateData['pci_qtyunit'],
                        'qti_pcsdesc' => $updateData['pci_desc']
                    ]);

                $this->syncSingleVendorQuoteItems($purchase);
                $this->recalcCasePricing($purchase->pcs_id);
                $this->syncCaseSubheads($purchase->pcs_id);
                return ['ok' => true, 'message' => 'Item updated successfully.', 'pcsId' => (int) $purchase->pcs_id];
            }

            if ($op === 'add_noquote') {
                $frmId = (int) $request->input('nqt_frm_id');
                if ($frmId > 0) {
                    DB::table('pur.noquotes')->updateOrInsert(
                        ['nqt_pcs_id' => $purchase->pcs_id, 'nqt_frm_id' => $frmId]
                    );
                }
                return ['ok' => true, 'message' => 'Firm recorded under Quotes Not Received.', 'pcsId' => (int) $purchase->pcs_id];
            }

            if ($op === 'delete_noquote') {
                $nqtId = (int) $request->input('nqt_id');
                DB::table('pur.noquotes')->where('nqt_id', $nqtId)->where('nqt_pcs_id', $purchase->pcs_id)->delete();
                return ['ok' => true, 'message' => 'Record removed from Quotes Not Received.', 'pcsId' => (int) $purchase->pcs_id];
            }

            if ($op === 'delete_item') {
                $pciId = (int) $request->input('pci_id');
                $item = DB::table('pur.purcaseitems')->where('pci_pcs_id', $purchase->pcs_id)->where('pci_id', $pciId)->first();
                if (!$item) {
                    return ['ok' => false, 'message' => 'Item not found.', 'pcsId' => (int) $purchase->pcs_id];
                }
                DB::table('pur.quoteitems')->where('qti_pci_id', $pciId)->delete();
                DB::table('pur.purcaseitems')->where('pci_pcs_id', $purchase->pcs_id)->where('pci_id', $pciId)->delete();
                $this->syncSingleVendorQuoteItems($purchase);
                $this->recalcCasePricing($purchase->pcs_id);
                $this->syncCaseSubheads($purchase->pcs_id);
                return ['ok' => true, 'message' => 'Item deleted.', 'pcsId' => (int) $purchase->pcs_id];
            }

            if ($op === 'add_quote') {
                $qteId = $request->input('qte_id');
                $firmId = $request->input('qte_frm_id'); 
                $firmName = trim((string) $request->input('firm_name'));
                $qteNum = $request->input('qte_num');
                if ($qteNum === null || $qteNum === '') {
                    if ($qteId) {
                        $qteNum = DB::table('pur.quotes')->where('qte_id', $qteId)->value('qte_num');
                    }
                    if ($qteNum === null || $qteNum === '') {
                        $qteNum = (int) (DB::table('pur.quotes')->where('qte_pcs_id', $purchase->pcs_id)->max('qte_num') ?? 0) + 1;
                    }
                }
                $qteDate = $request->input('qte_date') ?: $purchase->pcs_date;
                
                // Tax parameters
                $taxMode = strtolower(trim((string) $request->input('tax_mode', 'exclusive')));
                $taxType = strtoupper(trim((string) $request->input('tax_type', 'GST')));
                $taxPercent = (float) $request->input('tax_percent', 18);

                // Nested items from the modal OR flat array
                $inputItems = (array) $request->input('items', []);
                $flatItemPrices = (array) $request->input('item_prices', []);
                
                // Fetch case items to ensure consistency
                $caseItems = DB::table('pur.purcaseitems')->where('pci_pcs_id', $purchase->pcs_id)->get();
                
                $rawSubtotal = 0.0;
                foreach ($caseItems as $it) {
                    $price = 0.0;
                    if (isset($inputItems[$it->pci_id]['price'])) {
                        $price = (float) $inputItems[$it->pci_id]['price'];
                    } elseif (isset($flatItemPrices[$it->pci_id])) {
                        $price = (float) $flatItemPrices[$it->pci_id];
                    }
                    $rawSubtotal += ($price * (float)$it->pci_qty);
                }

                if ($taxMode === 'inclusive' && $taxPercent > 0) {
                    $total = $rawSubtotal;
                    $subtotal = round($total / (1 + ($taxPercent / 100)), 2);
                    $taxAmount = round($total - $subtotal, 2);
                } else {
                    $subtotal = round($rawSubtotal, 2);
                    $taxAmount = round($subtotal * ($taxPercent / 100), 2);
                    $total = round($subtotal + $taxAmount, 2);
                }

                // Identify Firm
                if (!$firmId && $firmName) {
                    $firm = DB::table('frm.firmz')->where('frm_name', $firmName)->first();
                    $firmId = $firm ? $firm->frm_id : null;
                } elseif ($firmId) {
                    $firm = DB::table('frm.firmz')->where('frm_id', $firmId)->first();
                    $firmName = $firm ? $firm->frm_name : $firmName;
                }

                $isSst = $taxType === 'SST';
                $sstAmount = $isSst ? $taxAmount : 0.0;
                $gstAmount = !$isSst ? $taxAmount : 0.0;
                $midPrice = $subtotal + $sstAmount;

                if ($qteId) {
                    // Update existing quote
                    DB::table('pur.quotes')->where('qte_id', $qteId)->update([
                        'qte_frm_id' => $firmId,
                        'qte_firmname' => $firmName,
                        'qte_price' => $total,
                        'qte_intprice' => $subtotal,
                        'qte_inttax' => $sstAmount,
                        'qte_midprice' => $midPrice,
                        'qte_midtax' => $gstAmount,
                        'qte_num' => $qteNum,
                        'qte_date' => $qteDate,
                    ]);
                    DB::table('pur.quoteitems')->where('qti_qte_id', $qteId)->delete();
                } else {
                    // Insert new quote
                    $qteId = DB::table('pur.quotes')->insertGetId([
                        'qte_pcs_id' => $purchase->pcs_id,
                        'qte_frm_id' => $firmId,
                        'qte_firmname' => $firmName,
                        'qte_price' => $total,
                        'qte_intprice' => $subtotal,
                        'qte_inttax' => $sstAmount,
                        'qte_midprice' => $midPrice,
                        'qte_midtax' => $gstAmount,
                        'qte_num' => $qteNum,
                        'qte_date' => $qteDate,
                        'qte_techaccept' => true,
                    ], 'qte_id');
                }

                // Handle Scanned Quote Document Upload
                if ($request->hasFile('quote_file')) {
                    $qFile = $request->file('quote_file');
                    if ($qFile && $qFile->isValid()) {
                        $stored = app(\App\Services\FileStorageService::class)->storeQuote($qFile, (int) $purchase->pcs_id, (int) $qteId);

                        $existingAtt = DB::table('pur.purattachments')
                            ->where('pat_objtype', 'qte')
                            ->where('pat_objid', $qteId)
                            ->orderBy('pat_id', 'desc')
                            ->first();

                        if ($existingAtt) {
                            // Update existing record to point to new file (preserving previous file on disk)
                            DB::table('pur.purattachments')->where('pat_id', $existingAtt->pat_id)->update([
                                'pat_path' => $stored,
                                'pat_type' => 'Quotation Document',
                            ]);
                        } else {
                            DB::table('pur.purattachments')->insert([
                                'pat_objtype' => 'qte',
                                'pat_objid' => $qteId,
                                'pat_type' => 'Quotation Document',
                                'pat_path' => $stored,
                            ]);
                        }
                    }
                }

                foreach ($caseItems as $it) {
                    $price = 0.0;
                    if (isset($inputItems[$it->pci_id]['price'])) {
                        $price = (float) $inputItems[$it->pci_id]['price'];
                    } elseif (isset($flatItemPrices[$it->pci_id])) {
                        $price = (float) $flatItemPrices[$it->pci_id];
                    }
                    
                    DB::table('pur.quoteitems')->insert([
                        'qti_qte_id' => $qteId,
                        'qti_pci_id' => $it->pci_id,
                        'qti_price' => $price,
                        'qti_qty' => (float) $it->pci_qty,
                        'qti_serial' => (int) $it->pci_serial,
                        'qti_desc' => (string) $it->pci_desc,
                        'qti_qtyunit' => (string) $it->pci_qtyunit,
                        'qti_pcsdesc' => (string) $it->pci_desc,
                    ]);
                }

                $declaredTax = $this->declaredTaxFrom($request);
                $this->recalcCasePricing($purchase->pcs_id, $declaredTax);

                return ['ok' => true, 'message' => 'Quotation saved successfully.', 'pcsId' => (int) $purchase->pcs_id];
            }

            if ($op === 'upload_quote_file') {
                $qteId = (int) $request->input('qte_id');
                $quote = DB::table('pur.quotes')->where('qte_pcs_id', $purchase->pcs_id)->where('qte_id', $qteId)->first();
                if (!$quote) {
                    $quote = DB::table('pur.quotes')->where('qte_pcs_id', $purchase->pcs_id)->first();
                }
                if (!$quote && $purchase->pcs_frm_id) {
                    $qteId = DB::table('pur.quotes')->insertGetId([
                        'qte_pcs_id' => $purchase->pcs_id,
                        'qte_frm_id' => $purchase->pcs_frm_id,
                        'qte_date'   => now(),
                        'qte_price'  => $purchase->pcs_price ?? 0,
                    ], 'qte_id');
                    $quote = DB::table('pur.quotes')->where('qte_id', $qteId)->first();
                }
                if (!$quote) {
                    return ['ok' => false, 'message' => 'Vendor quotation record not found.', 'pcsId' => (int) $purchase->pcs_id];
                }
                $qteId = $quote->qte_id;

                if ($request->hasFile('quote_file')) {
                    $qFile = $request->file('quote_file');
                    if ($qFile && $qFile->isValid()) {
                        $stored = app(\App\Services\FileStorageService::class)->storeQuote($qFile, (int) $purchase->pcs_id, (int) $qteId);

                        $existingAtt = DB::table('pur.purattachments')
                            ->where('pat_objtype', 'qte')
                            ->where('pat_objid', $qteId)
                            ->orderBy('pat_id', 'desc')
                            ->first();

                        if ($existingAtt) {
                            // Update record to point to new file, keeping the old file on disk as archive
                            DB::table('pur.purattachments')->where('pat_id', $existingAtt->pat_id)->update([
                                'pat_path' => $stored,
                                'pat_type' => 'Quotation Document',
                            ]);
                        } else {
                            DB::table('pur.purattachments')->insert([
                                'pat_objtype' => 'qte',
                                'pat_objid' => $qteId,
                                'pat_type' => 'Quotation Document',
                                'pat_path' => $stored,
                            ]);
                        }

                        return ['ok' => true, 'message' => 'Attested quotation document uploaded successfully.', 'pcsId' => (int) $purchase->pcs_id];
                    }
                }
                return ['ok' => false, 'message' => 'Invalid document file.', 'pcsId' => (int) $purchase->pcs_id];
            }

            if ($op === 'delete_quote') {
                $qteId = (int) $request->input('qte_id');
                $quote = DB::table('pur.quotes')->where('qte_pcs_id', $purchase->pcs_id)->where('qte_id', $qteId)->first();
                if (!$quote) {
                    return ['ok' => false, 'message' => 'Quotation not found.', 'pcsId' => (int) $purchase->pcs_id];
                }
                $existingAtt = DB::table('pur.purattachments')->where('pat_objtype', 'qte')->where('pat_objid', $qteId)->first();
                if ($existingAtt && !empty($existingAtt->pat_path)) {
                    app(\App\Services\FileStorageService::class)->delete($existingAtt->pat_path);
                }
                DB::table('pur.purattachments')->where('pat_objtype', 'qte')->where('pat_objid', $qteId)->delete();
                DB::table('pur.quoteitems')->where('qti_qte_id', $qteId)->delete();
                DB::table('pur.quotes')->where('qte_id', $qteId)->delete();
                $this->recalcCasePricing($purchase->pcs_id);
                return ['ok' => true, 'message' => 'Quotation deleted.', 'pcsId' => (int) $purchase->pcs_id];
            }

            return ['ok' => false, 'message' => 'Invalid operation.', 'pcsId' => (int) $purchase->pcs_id];
        });

        return $this->respond($request, (int) ($result['pcsId'] ?? $purchase->pcs_id), (bool) ($result['ok'] ?? false), (string) ($result['message'] ?? ''));
    }

    protected function respond(Request $request, int $pcsId, bool $ok, string $message)
    {
        if ($request->expectsJson() || $request->ajax()) {
            $status = $ok ? 200 : 422;
            return response()->json([
                'ok' => $ok,
                'message' => $message,
                'data' => $ok ? $this->snapshot($pcsId) : null,
            ], $status);
        }

        return back()->with($ok ? 'success' : 'error', $message);
    }

    protected function snapshot(int $pcsId): array
    {
        $purchase = Purchase::with(['items.employee', 'quotes.firm', 'noQuotes.firm', 'attachments', 'firm'])->findOrFail($pcsId);

        $items = $purchase->items->sortBy('pci_serial')->values()->map(fn($i) => [
            'pci_id' => (int) $i->pci_id,
            'pci_serial' => (int) $i->pci_serial,
            'pci_desc' => (string) $i->pci_desc,
            'pci_qty' => (float) $i->pci_qty,
            'pci_qtyunit' => (string) ($i->pci_qtyunit ?: 'num'),
            'pci_price' => (float) ($i->pci_price ?? 0),
            'pci_type' => (int) ($i->pci_type ?? 7),
            'pci_type_name' => $i->type_name,
            'pci_subtype' => (string) ($i->pci_subtype ?? ''),
            'pci_type2' => $i->pci_type2 ? (int) $i->pci_type2 : null,
            'pci_type2_name' => $i->type2_name,
            'pci_subhead' => (string) ($i->pci_subhead ?? ''),
            'pci_emp_id' => (string) ($i->pci_emp_id ?? ''),
            'emp_name' => (string) ($i->employee?->emp_name ?? ''),
            'emp_rank' => (string) ($i->employee?->emp_rank ?? ($i->employee?->emp_title ?? '')),
        ])->values();

        $quoteAttachments = DB::table('pur.purattachments')
            ->where('pat_objtype', 'qte')
            ->whereIn('pat_objid', $purchase->quotes->pluck('qte_id')->toArray())
            ->get()
            ->keyBy('pat_objid');

        $quotes = $purchase->quotes->values()->map(function($q) use ($quoteAttachments) {
            $att = $quoteAttachments->get($q->qte_id);
            $filePath = $att ? (string) $att->pat_path : null;
            $fileName = $filePath ? basename(str_replace('\\', '/', $filePath)) : null;
            $qBase = (float) ($q->qte_intprice ?: $q->qte_price);
            $qSst = (float) ($q->qte_inttax ?? 0);
            $qGst = (float) ($q->qte_midtax ?? 0);
            $qTot = (float) ($q->qte_price ?: ($qBase + $qSst + $qGst));
            return [
                'qte_id' => (int) $q->qte_id,
                'qte_num' => (int) ($q->qte_num ?? 0),
                'firm_name' => (string) ($q->firm?->frm_name ?? $q->qte_firmname),
                'qte_price' => $qTot,
                'qte_subtotal' => $qBase,
                'qte_inttax' => $qSst,
                'qte_midtax' => $qGst,
                'qte_tax' => $qSst + $qGst,
                'tax_type' => $qSst > 0 ? 'SST' : 'GST',
                'attachment_path' => $filePath,
                'attachment_name' => $fileName ?? 'Quote Document',
            ];
        })->values();

        $noQuotes = $purchase->noQuotes->values()->map(fn($nq) => [
            'nqt_id' => (int) $nq->nqt_id,
            'nqt_frm_id' => (int) $nq->nqt_frm_id,
            'firm_name' => (string) ($nq->firm?->frm_name ?? $nq->nqt_firmname ?? ('Firm #' . $nq->nqt_frm_id)),
            'nqt_reason' => (string) ($nq->nqt_reason ?? 'Quotation Not Received'),
        ])->values();

        $quoteIds = $quotes->pluck('qte_id')->toArray();
        $quoteItems = [];
        if (count($quoteIds) > 0) {
            $rows = DB::table('pur.quoteitems')
                ->whereIn('qti_qte_id', $quoteIds)
                ->get(['qti_qte_id', 'qti_pci_id', 'qti_price']);
            foreach ($rows as $r) {
                $qid = (string) $r->qti_qte_id;
                $pid = (string) $r->qti_pci_id;
                if (!isset($quoteItems[$qid])) $quoteItems[$qid] = [];
                $quoteItems[$qid][$pid] = (float) $r->qti_price;
            }
        }

        $attachments = $purchase->attachments->values()->map(fn($a) => [
            'pat_id' => (int) $a->pat_id,
            'pat_path' => (string) $a->pat_path,
            'pat_type' => (string) ($a->pat_type ?: ''),
            'pat_filename' => basename(str_replace('\\', '/', (string)($a->pat_path ?? ''))),
        ])->values();

        // The rate the case effectively carries, so the tax panel and the quotation
        // modal reopen on what is stored rather than on a hard-coded 18%.
        $taxBase = (float) ($purchase->pcs_intprice ?? 0);
        $taxSst  = (float) ($purchase->pcs_inttax ?? 0);
        $taxGst  = (float) ($purchase->pcs_midtax ?? 0);
        $taxType = $taxSst > 0 ? 'SST' : 'GST';
        $taxPercent = $taxBase > 0
            ? round(($taxSst + $taxGst) / $taxBase * 100, 2)
            : 0.0;

        return [
            'pcs_id' => (int) $purchase->pcs_id,
            'pcs_title' => (string) $purchase->pcs_title,
            'tax_type' => $taxType,
            'tax_percent' => $taxPercent,
            'pcs_type' => (string) ($purchase->pcs_type ?: 'Ps'),
            'pcs_subhead' => (string) ($purchase->subhead_display ?: 'Equipment'),
            'pcs_frm_id' => (int) ($purchase->pcs_frm_id ?? 0),
            'vendor_name' => (string) ($purchase->firm?->frm_name ?? ''),
            'pcs_quotetype' => (int) ($purchase->pcs_quotetype ?? 1),
            'pcs_remarks' => (string) ($purchase->pcs_remarks ?? ''),
            'pcs_intprice' => (float) ($purchase->pcs_intprice ?? 0),
            'pcs_inttax' => (float) ($purchase->pcs_inttax ?? 0),
            'pcs_midprice' => (float) ($purchase->pcs_midprice ?? 0),
            'pcs_midtax' => (float) ($purchase->pcs_midtax ?? 0),
            'pcs_price' => (float) ($purchase->pcs_price ?? 0),
            'items' => $items,
            'quotes' => $quotes,
            'no_quotes' => $noQuotes,
            'attachments' => $attachments,
            'quote_items' => $quoteItems,
        ];
    }

    /**
     * Re-price a case the way legacy did (App\Services\PurchasePricingService).
     *
     * Replaces the old flat "18% on the lowest quote" arithmetic, which wrote the
     * same tax figure into both pcs_inttax and pcs_midtax and set pcs_midprice to
     * the tax-inclusive total - breaking the legacy cascade
     * (pcs_midprice = pcs_intprice + pcs_inttax, pcs_price = pcs_midprice + pcs_midtax)
     * and leaving list and detail screens reading different numbers.
     *
     * @param  array|null  $declaredTax  ['type' => 'GST'|'SST', 'percent' => float]
     */
    protected function recalcCasePricing(int $pcsId, ?array $declaredTax = null): void
    {
        $pricing = app(\App\Services\PurchasePricingService::class);

        // Only a quote that actually carries priced lines can price the case. The Pt
        // (incidental, single-vendor) flow records the awarded vendor as a bare
        // pur.quotes row with no pur.quoteitems and zero figures; letting that row
        // drive the cascade zeroed the case's tax on every later item edit, because
        // applyRecommendedQuote() lifts qte_inttax / qte_midtax verbatim on
        // pcs_quotetype = 2. Such a row stays as the vendor record only.
        $quoteIds = DB::table('pur.quotes')
            ->where('qte_pcs_id', $pcsId)
            ->whereExists(function ($q) {
                $q->selectRaw('1')
                  ->from('pur.quoteitems')
                  ->whereColumn('pur.quoteitems.qti_qte_id', 'pur.quotes.qte_id');
            })
            ->pluck('qte_id')
            ->all();

        if (count($quoteIds) === 0) {
            // No priced quote yet: the case is still an estimate off its own item lines.
            $pricing->recalcCaseFromItems($pcsId, $declaredTax);
            $pricing->updateFirmAndRecomm($pcsId);
            return;
        }

        $quoteType = (int) (DB::table('pur.purcases')->where('pcs_id', $pcsId)->value('pcs_quotetype') ?: 1);

        foreach ($quoteIds as $qteId) {
            $pricing->recalcQuoteFromItems((int) $qteId, $quoteType, $declaredTax);
        }

        // Keep a selection the user already made; otherwise pick the cheapest
        // technically acceptable offer, as CompareQuotesAndMarkLowest() did. The
        // choice is confined to the priced quotes, so an unpriced vendor row can
        // never win on its zero.
        $current = DB::table('pur.quotes')
            ->where('qte_pcs_id', $pcsId)
            ->where('qte_recomm', true)
            ->whereIn('qte_id', $quoteIds)
            ->value('qte_id');

        if (!$current) {
            $current = DB::table('pur.quotes')
                ->whereIn('qte_id', $quoteIds)
                ->where('qte_techaccept', true)
                ->orderBy('qte_price')
                ->orderBy('qte_id')
                ->value('qte_id');
        }

        $pricing->markRecommended($pcsId, $current ? (int) $current : null);
        $pricing->applyRecommendedQuote($pcsId, $declaredTax);
    }

    /**
     * Keep a single-vendor (Pt / Incidental Expenditure) case and its one vendor
     * quotation in step, in both directions.
     *
     * Such a case has nothing to compare: the item price IS the vendor's price. But
     * the pricing cascade reads the quote, not the items — applyRecommendedQuote()
     * copies qti_price onto pci_price and takes the case base from qte_intprice. So a
     * quote that is missing a line for an item silently drops that item's value from
     * the case, and a stale line hands back the old price the moment an item is edited.
     *
     * This mirrors every case item onto the vendor's quotation at the item's own price,
     * and drops lines whose item is gone. Multi-vendor (Ps) cases are untouched: there
     * the firms' prices are their own and must never be overwritten by the case.
     */
    protected function syncSingleVendorQuoteItems($purchase): void
    {
        if (($purchase->pcs_type ?? '') !== 'Pt') {
            return;
        }

        $quotes = DB::table('pur.quotes')->where('qte_pcs_id', $purchase->pcs_id)->pluck('qte_id')->all();
        if (count($quotes) !== 1) {
            return;
        }

        $qteId = (int) $quotes[0];
        $items = DB::table('pur.purcaseitems')->where('pci_pcs_id', $purchase->pcs_id)->get();
        $existing = DB::table('pur.quoteitems')
            ->where('qti_qte_id', $qteId)
            ->pluck('qti_id', 'qti_pci_id');

        foreach ($items as $item) {
            $row = [
                'qti_price'   => (float) ($item->pci_price ?? 0),
                'qti_qty'     => (float) ($item->pci_qty ?: 1),
                'qti_serial'  => (int) $item->pci_serial,
                'qti_desc'    => (string) $item->pci_desc,
                'qti_qtyunit' => (string) ($item->pci_qtyunit ?: 'num'),
                'qti_pcsdesc' => (string) $item->pci_desc,
            ];

            if (isset($existing[$item->pci_id])) {
                DB::table('pur.quoteitems')->where('qti_id', $existing[$item->pci_id])->update($row);
            } else {
                DB::table('pur.quoteitems')->insert($row + [
                    'qti_qte_id' => $qteId,
                    'qti_pci_id' => (int) $item->pci_id,
                ]);
            }
        }

        $liveIds = $items->pluck('pci_id')->all();
        $orphans = DB::table('pur.quoteitems')->where('qti_qte_id', $qteId);
        if (count($liveIds) > 0) {
            $orphans->whereNotIn('qti_pci_id', $liveIds);
        }
        $orphans->delete();
    }

    /**
     * Synchronize pur.purcases_shd (and fin.docs_shd) based on item subheads and pricing.
     * If $forceSubhead is provided, updates all item lines to that subhead as well.
     */
    protected function syncCaseSubheads(int $pcsId, ?string $forceSubhead = null): void
    {
        $case = DB::table('pur.purcases')->where('pcs_id', $pcsId)->first();
        if (!$case) return;

        $caseType = $case->pcs_type ?: 'Ps';

        if (!empty($forceSubhead)) {
            $forceSubhead = trim($forceSubhead);
            // 1. Force update all item lines to this subhead
            DB::table('pur.purcaseitems')
                ->where('pci_pcs_id', $pcsId)
                ->update(['pci_subhead' => $forceSubhead]);

            // 2. Set purcases_shd with single row at 1.0 ratio
            DB::table('pur.purcases_shd')->where('pcd_pcs_id', $pcsId)->delete();
            DB::table('pur.purcases_shd')->insert([
                'pcd_pcs_id'  => $pcsId,
                'pcd_subhead' => $forceSubhead,
                'pcd_ratio'   => 1.0,
                'pcd_type'    => $caseType,
            ]);
            return;
        }

        // Auto-sync from item lines
        $items = DB::table('pur.purcaseitems')
            ->where('pci_pcs_id', $pcsId)
            ->get();

        if ($items->isEmpty()) {
            return;
        }

        $subheadCosts = [];
        $totalCost = 0.0;

        foreach ($items as $item) {
            $sh = trim((string)($item->pci_subhead ?: ''));
            if (empty($sh)) {
                $sh = ($caseType === 'Ps') ? 'Equipment' : 'Misc';
            }
            $cost = (float)($item->pci_qty ?: 1) * (float)($item->pci_price ?: 0);
            if ($cost < 0) $cost = 0;
            $subheadCosts[$sh] = ($subheadCosts[$sh] ?? 0.0) + $cost;
            $totalCost += $cost;
        }

        DB::table('pur.purcases_shd')->where('pcd_pcs_id', $pcsId)->delete();

        $subheadCount = count($subheadCosts);
        if ($totalCost <= 0 || $subheadCount === 1) {
            $singleSubhead = array_key_first($subheadCosts) ?: (($caseType === 'Ps') ? 'Equipment' : 'Misc');
            DB::table('pur.purcases_shd')->insert([
                'pcd_pcs_id'  => $pcsId,
                'pcd_subhead' => $singleSubhead,
                'pcd_ratio'   => 1.0,
                'pcd_type'    => $caseType,
            ]);
        } else {
            $allocatedRatio = 0.0;
            $keys = array_keys($subheadCosts);
            $lastIndex = $subheadCount - 1;

            foreach ($keys as $idx => $shName) {
                if ($idx === $lastIndex) {
                    $ratio = round(max(0.0, 1.0 - $allocatedRatio), 4);
                } else {
                    $ratio = round($subheadCosts[$shName] / $totalCost, 4);
                    $allocatedRatio += $ratio;
                }

                DB::table('pur.purcases_shd')->insert([
                    'pcd_pcs_id'  => $pcsId,
                    'pcd_subhead' => $shName,
                    'pcd_ratio'   => $ratio,
                    'pcd_type'    => $caseType,
                ]);
            }
        }
    }

    /**
     * Tax type / percentage declared by the case form, or null when it sent none.
     */
    protected function declaredTaxFrom(Request $request): ?array
    {
        if (!$request->filled('tax_percent') && !$request->filled('tax_type')) {
            return null;
        }

        return [
            'type'    => strtoupper(trim((string) $request->input('tax_type', 'GST'))),
            'percent' => (float) $request->input('tax_percent', 0),
        ];
    }

    /**
     * JSON endpoint for JQuery polling of statuses
     */
    public function getStatuses()
    {
        $user = Auth::user();
        $unitId = $user->acc_unt_id;

        $statuses = Purchase::where('pcs_unt_id', $unitId)
            ->select('pcs_id', 'pcs_status')
            ->get()
            ->pluck('pcs_status', 'pcs_id');

        return response()->json($statuses);
    }
}
