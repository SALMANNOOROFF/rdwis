<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    /**
     * Ensure only authenticated Finance Directorate users can access Commitments & Payments.
     */
    private function ensureFinanceAuthorized(): void
    {
        $user = Auth::user();
        if (!$user) {
            abort(401, 'Unauthenticated.');
        }
        $userArea = strtolower(trim((string) ($user->acc_untarea ?? '')));
        if ($userArea !== 'fin' && $user->acc_username !== 'superadminrdw') {
            abort(403, 'Unauthorized. Only Finance Directorate is authorized to access Commitments & Payments.');
        }
    }

    /**
     * Sign convention of a commitment: -1 for money going out (Ps, Pt, Rb, Sa, FO, TO),
     * +1 for money coming in (FI, TI). fin.commitments.cmt_amount and every
     * fin.transactions row of that commitment carry this sign; a RETURN of money
     * already disbursed is stored with the opposite sign so it nets off the total.
     */
    private function commitmentDirection($commitment): int
    {
        $amount = (float)($commitment->cmt_amount ?? 0);
        if ($amount > 0) {
            return 1;
        }
        if ($amount < 0) {
            return -1;
        }

        // cmt_amount of exactly 0 carries no sign: fall back to the type's own direction.
        return in_array((string)($commitment->cmt_type ?? ''), ['FI', 'TI'], true) ? 1 : -1;
    }

    /**
     * Commitments Landing (Hub for Purchase Cases and Salary Payroll).
     */
    public function landing()
    {
        $this->ensureFinanceAuthorized();
        $user = Auth::user();
        [$lower, $upper] = $this->getUserHorizon($user);

        $openPurchaseCount = DB::table('fin.commitments')
            ->where('cmt_type', '!=', 'Sa')
            ->where('cmt_status', 'Awaited')
            ->whereBetween('cmt_unt_id', [$lower, $upper])
            ->count();

        $closedPurchaseCount = DB::table('fin.commitments')
            ->where('cmt_type', '!=', 'Sa')
            ->whereIn('cmt_status', ['Paid', 'Cancelled'])
            ->whereBetween('cmt_unt_id', [$lower, $upper])
            ->count();

        return view('finance.payments.landing', compact('openPurchaseCount', 'closedPurchaseCount'));
    }

    /**
     * Display a listing of purchase case commitments (fin_commitments_u_pcs equivalent).
     * Two tabs: Open (Awaited) and Closed (Paid, Cancelled).
     */
    public function index(Request $request)
    {
        $this->ensureFinanceAuthorized();
        $user = Auth::user();
        [$lower, $upper] = $this->getUserHorizon($user);

        $tab = $request->get('tab', 'Open'); // 'Open' or 'Closed'
        $unitFilter = $request->get('unit_id', 'All');
        $search = trim($request->get('search', ''));

        $typeFilter = $request->get('type', 'purchase'); // 'purchase' or 'salary'

        $query = DB::table('fin.commitments as c');

        if ($typeFilter === 'salary') {
            $query->join('fin.salorders as s', function ($join) {
                $join->on('c.cmt_docid', '=', 's.sor_id')
                     ->where('c.cmt_type', '=', 'Sa');
            })
            ->leftJoin('cen.heads as eh', function ($j) {
                $j->on(DB::raw('COALESCE(c.cmt_effhed_id, s.sor_effhed_id)'), '=', 'eh.hed_id');
            })
            ->leftJoin('cen.units as eu', 'eh.hed_unt_id', '=', 'eu.unt_id')
            ->leftJoin('cen.heads as fh', function ($j) {
                $j->on(DB::raw('COALESCE(c.cmt_hed_id, s.sor_hed_id)'), '=', 'fh.hed_id');
            })
            ->leftJoin('cen.units as fu', 'fh.hed_unt_id', '=', 'fu.unt_id')
            ->leftJoin('cen.units as su', 's.sor_effunt_id', '=', 'su.unt_id')
            ->leftJoin('hr.emps as emp', 's.sor_emp_id', '=', 'emp.emp_id')
            ->where(function ($w) use ($lower, $upper) {
                $w->whereBetween('s.sor_effunt_id', [$lower, $upper])
                  ->orWhereBetween('s.sor_unt_id', [$lower, $upper]);
            })
            ->select(
                'c.cmt_id',
                'c.cmt_docid',
                'c.cmt_type',
                'c.cmt_date',
                'c.cmt_amount',
                'c.cmt_status',
                'c.cmt_effhed_id',
                'c.cmt_hed_id',
                'c.cmt_remarks',
                's.sor_id',
                's.sor_emp_id',
                's.sor_empnamecomp',
                'emp.emp_name as emp_clean_name',
                's.sor_month',
                's.sor_salary',
                's.sor_transtype',
                's.sor_noloan',
                's.sor_id as pcs_id',
                DB::raw("'Salary: ' || COALESCE(emp.emp_name, s.sor_empnamecomp) || ' (' || to_char(s.sor_month, 'Mon-YYYY') || ')' as pcs_title"),
                DB::raw("'Sa' as pcs_type"),
                's.sor_id as pcs_minute',
                's.sor_month as pcs_date',
                's.sor_salary as pcs_intprice',
                DB::raw("0 as pcs_inttax"),
                's.sor_salary as pcs_midprice',
                DB::raw("0 as pcs_midtax"),
                's.sor_salary as pcs_price',
                's.sor_transtype as pcs_transtype',
                's.sor_noloan as pcs_noloan',
                's.sor_effunt_id as pcs_intunt_id',
                'eh.hed_code as eff_hed_code',
                'eh.hed_name as eff_hed_name',
                'eu.unt_namesh as eff_unt_namesh',
                'eu.unt_name as eff_unt_name',
                'fh.hed_code as for_hed_code',
                'fh.hed_name as for_hed_name',
                'fu.unt_namesh as for_unt_namesh',
                'fu.unt_name as for_unt_name',
                'su.unt_namesh as int_unt_namesh',
                'su.unt_name as int_unt_name',
                's.sor_bnkacctitle as frm_name'
            );
        } else {
            $query->join('pur.purcases as p', function ($join) {
                $join->on('c.cmt_docid', '=', 'p.pcs_id')
                     ->on('c.cmt_type', '=', 'p.pcs_type');
            })
            ->leftJoin('cen.heads as eh', 'c.cmt_effhed_id', '=', 'eh.hed_id')
            ->leftJoin('cen.units as eu', 'eh.hed_unt_id', '=', 'eu.unt_id')
            ->leftJoin('cen.heads as fh', 'c.cmt_hed_id', '=', 'fh.hed_id')
            ->leftJoin('cen.units as fu', 'fh.hed_unt_id', '=', 'fu.unt_id')
            ->leftJoin('cen.units as iu', 'p.pcs_intunt_id', '=', 'iu.unt_id')
            ->leftJoin('frm.firmz as f', 'p.pcs_frm_id', '=', 'f.frm_id')
            ->whereBetween('p.pcs_intunt_id', [$lower, $upper])
            ->select(
                'c.cmt_id',
                'c.cmt_docid',
                'c.cmt_type',
                'c.cmt_date',
                'c.cmt_amount',
                'c.cmt_status',
                'c.cmt_effhed_id',
                'c.cmt_hed_id',
                'c.cmt_remarks',
                'p.pcs_id',
                'p.pcs_title',
                'p.pcs_type',
                'p.pcs_minute',
                'p.pcs_date',
                'p.pcs_intprice',
                'p.pcs_inttax',
                'p.pcs_midprice',
                'p.pcs_midtax',
                'p.pcs_price',
                'p.pcs_transtype',
                'p.pcs_noloan',
                'p.pcs_intunt_id',
                'eh.hed_code as eff_hed_code',
                'eh.hed_name as eff_hed_name',
                'eu.unt_namesh as eff_unt_namesh',
                'fh.hed_code as for_hed_code',
                'fh.hed_name as for_hed_name',
                'fu.unt_namesh as for_unt_namesh',
                'iu.unt_namesh as int_unt_namesh',
                'f.frm_name'
            );
        }

        // Tab filter: Open = Awaited, Closed = Paid + Cancelled
        if ($tab === 'Closed') {
            $query->whereIn('c.cmt_status', ['Paid', 'Cancelled']);
        } else {
            $tab = 'Open';
            $query->where('c.cmt_status', 'Awaited');
        }

        // Division / Unit filter (interactive narrowing within user's horizon)
        if ($unitFilter !== 'All' && is_numeric($unitFilter)) {
            if ($typeFilter === 'salary') {
                $query->where(function ($q) use ($unitFilter) {
                    $q->where('s.sor_effunt_id', (int)$unitFilter)
                      ->orWhere('s.sor_unt_id', (int)$unitFilter);
                });
            } else {
                $query->where('p.pcs_intunt_id', (int)$unitFilter);
            }
        }

        // Search filter
        if (!empty($search)) {
            $query->where(function ($q) use ($search, $typeFilter) {
                if ($typeFilter === 'salary') {
                    $q->where('s.sor_empnamecomp', 'ILIKE', "%{$search}%")
                      ->orWhere('emp.emp_name', 'ILIKE', "%{$search}%")
                      ->orWhere('s.sor_emp_id', 'ILIKE', "%{$search}%")
                      ->orWhere('s.sor_bnkacctitle', 'ILIKE', "%{$search}%");
                } else {
                    $q->where('p.pcs_title', 'ILIKE', "%{$search}%")
                      ->orWhere('f.frm_name', 'ILIKE', "%{$search}%");
                }
                $q->orWhere('eh.hed_code', 'ILIKE', "%{$search}%")
                  ->orWhere('eh.hed_name', 'ILIKE', "%{$search}%")
                  ->orWhere('fh.hed_code', 'ILIKE', "%{$search}%")
                  ->orWhere('fh.hed_name', 'ILIKE', "%{$search}%");

                if (is_numeric($search)) {
                    if ($typeFilter === 'salary') {
                        $q->orWhere('s.sor_id', (int)$search);
                    } else {
                        $q->orWhere('p.pcs_id', (int)$search)
                          ->orWhere('p.pcs_minute', (int)$search);
                    }
                    $q->orWhere('c.cmt_id', (int)$search);
                }
            });
        }

        // Counts for tab badges
        if ($typeFilter === 'salary') {
            $openCount = DB::table('fin.commitments as c')
                ->join('fin.salorders as s', function ($join) {
                    $join->on('c.cmt_docid', '=', 's.sor_id')
                         ->where('c.cmt_type', '=', 'Sa');
                })
                ->where(function ($w) use ($lower, $upper) {
                    $w->whereBetween('s.sor_effunt_id', [$lower, $upper])
                      ->orWhereBetween('s.sor_unt_id', [$lower, $upper]);
                })
                ->where('c.cmt_status', 'Awaited')
                ->count();

            $closedCount = DB::table('fin.commitments as c')
                ->join('fin.salorders as s', function ($join) {
                    $join->on('c.cmt_docid', '=', 's.sor_id')
                         ->where('c.cmt_type', '=', 'Sa');
                })
                ->where(function ($w) use ($lower, $upper) {
                    $w->whereBetween('s.sor_effunt_id', [$lower, $upper])
                      ->orWhereBetween('s.sor_unt_id', [$lower, $upper]);
                })
                ->whereIn('c.cmt_status', ['Paid', 'Cancelled'])
                ->count();
        } else {
            $openCount = DB::table('fin.commitments as c')
                ->join('pur.purcases as p', function ($join) {
                    $join->on('c.cmt_docid', '=', 'p.pcs_id')
                         ->on('c.cmt_type', '=', 'p.pcs_type');
                })
                ->whereBetween('p.pcs_intunt_id', [$lower, $upper])
                ->where('c.cmt_status', 'Awaited')
                ->count();

            $closedCount = DB::table('fin.commitments as c')
                ->join('pur.purcases as p', function ($join) {
                    $join->on('c.cmt_docid', '=', 'p.pcs_id')
                         ->on('c.cmt_type', '=', 'p.pcs_type');
                })
                ->whereBetween('p.pcs_intunt_id', [$lower, $upper])
                ->whereIn('c.cmt_status', ['Paid', 'Cancelled'])
                ->count();
        }

        // Available units within horizon for dropdown
        $units = DB::table('cen.units')
            ->whereBetween('unt_id', [$lower, $upper])
            ->orderBy('unt_namesh')
            ->get();

        $commitments = $query->orderBy('c.cmt_date', 'desc')
                             ->orderBy('c.cmt_id', 'desc')
                             ->paginate(20);

        return view('finance.payments.index', compact(
            'commitments',
            'tab',
            'unitFilter',
            'search',
            'typeFilter',
            'units',
            'openCount',
            'closedCount'
        ));
    }

    /**
     * Show detail and payment entry form for a commitment (fin_commitments_u_pcs_detail equivalent).
     */
    public function show($cmt_id)
    {
        $this->ensureFinanceAuthorized();
        $commitment = DB::table('fin.commitments as c')
            ->leftJoin('pur.purcases as p', function ($join) {
                $join->on('c.cmt_docid', '=', 'p.pcs_id')
                     ->on('c.cmt_type', '=', 'p.pcs_type');
            })
            ->leftJoin('fin.salorders as s', function ($join) {
                $join->on('c.cmt_docid', '=', 's.sor_id')
                     ->where('c.cmt_type', '=', 'Sa');
            })
            ->leftJoin('cen.heads as eh', 'c.cmt_effhed_id', '=', 'eh.hed_id')
            ->leftJoin('cen.units as eu', 'eh.hed_unt_id', '=', 'eu.unt_id')
            ->leftJoin('cen.heads as fh', 'c.cmt_hed_id', '=', 'fh.hed_id')
            ->leftJoin('cen.units as fu', 'fh.hed_unt_id', '=', 'fu.unt_id')
            ->leftJoin('cen.units as iu', 'p.pcs_intunt_id', '=', 'iu.unt_id')
            ->leftJoin('cen.units as su', 's.sor_effunt_id', '=', 'su.unt_id')
            ->leftJoin('frm.firmz as f', 'p.pcs_frm_id', '=', 'f.frm_id')
            ->select(
                'c.*',
                DB::raw("COALESCE(p.pcs_id, s.sor_id) as pcs_id"),
                DB::raw("COALESCE(p.pcs_title, 'Salary: ' || s.sor_empnamecomp || ' (' || to_char(s.sor_month, 'Mon-YYYY') || ')') as pcs_title"),
                DB::raw("COALESCE(p.pcs_minute, s.sor_id) as pcs_minute"),
                DB::raw("COALESCE(p.pcs_date, s.sor_month) as pcs_date"),
                DB::raw("COALESCE(p.pcs_type, s.sor_type, c.cmt_type) as pcs_type"),
                DB::raw("COALESCE(p.pcs_transtype, s.sor_transtype, 1) as pcs_transtype"),
                DB::raw("COALESCE(p.pcs_noloan, s.sor_noloan, false) as pcs_noloan"),
                DB::raw("COALESCE(p.pcs_intprice, s.sor_salary) as pcs_intprice"),
                DB::raw("COALESCE(p.pcs_inttax, 0) as pcs_inttax"),
                DB::raw("COALESCE(p.pcs_midprice, s.sor_salary) as pcs_midprice"),
                DB::raw("COALESCE(p.pcs_midtax, 0) as pcs_midtax"),
                DB::raw("COALESCE(p.pcs_price, s.sor_salary) as pcs_price"),
                'eh.hed_code as eff_hed_code',
                'eh.hed_name as eff_hed_name',
                'eu.unt_namesh as eff_unt_namesh',
                'fh.hed_code as for_hed_code',
                'fh.hed_name as for_hed_name',
                'fu.unt_namesh as for_unt_namesh',
                DB::raw("COALESCE(iu.unt_namesh, su.unt_namesh) as int_unt_namesh"),
                DB::raw("COALESCE(f.frm_name, s.sor_bnkacctitle) as frm_name")
            )
            ->where('c.cmt_id', $cmt_id)
            ->first();

        if (!$commitment) {
            return redirect()->route('fin.payments.index')->with('error', 'Commitment record not found.');
        }

        // Transactions list for this commitment
        $transactions = DB::table('fin.transactions')
            ->where('trn_cmt_id', $cmt_id)
            ->orderBy('trn_seq', 'asc')
            ->get();

        // Sanctioned case figures. Legacy's canonical document mapping (Queries/fin_docs_ipc1.sql)
        // is pcs_midprice => amount1, pcs_midtax => tax1, pcs_price => amount2 — the same triple
        // fin.transactions stores. pcs_intprice/pcs_inttax are the INITIATION estimate (tax is
        // usually still 0 there), never the sanctioned amount, so they must not be used here.
        $pa = abs((float)($commitment->pcs_midprice ?? 0));
        $pt = abs((float)($commitment->pcs_midtax ?? 0));
        $pat = abs((float)($commitment->pcs_price ?: ($pa + $pt)));

        // fin.transactions stores every instalment SIGNED in the commitment's own direction:
        // outflow types (Ps/Pt/Rb/Sa/FO/TO) are negative, inflow types (FI/TI) positive — the
        // same sign cmt_amount carries. A RETURN of money already disbursed is therefore stored
        // with the OPPOSITE sign, so a signed sum (not sum of absolutes) is what nets a refund
        // off the paid total. Summing absolutes used to add refunds to "paid" instead.
        $dir = $this->commitmentDirection($commitment);
        $aa = $dir * (float)$transactions->sum(fn($t) => (float)$t->trn_amount1);
        $at = $dir * (float)$transactions->sum(fn($t) => (float)$t->trn_tax1);
        $aat = $dir * (float)$transactions->sum(fn($t) => (float)$t->trn_amount2);

        // Remaining 1
        $ra1 = max(0, $pa - $aa);
        $rt1 = max(0, $pt - $at);
        $rat1 = max(0, $pat - $aat);

        return view('finance.payments.show', compact(
            'commitment',
            'transactions',
            'dir',
            'pa',
            'pt',
            'pat',
            'aa',
            'at',
            'aat',
            'ra1',
            'rt1',
            'rat1'
        ));
    }

    /**
     * Record a payment transaction and/or close commitment (cmdSettle in legacy).
     */
    public function storeTransaction(Request $request, $cmt_id)
    {
        $this->ensureFinanceAuthorized();
        $commitment = DB::table('fin.commitments as c')
            ->leftJoin('pur.purcases as p', function ($join) {
                $join->on('c.cmt_docid', '=', 'p.pcs_id')
                     ->on('c.cmt_type', '=', 'p.pcs_type');
            })
            ->leftJoin('fin.salorders as s', function ($join) {
                $join->on('c.cmt_docid', '=', 's.sor_id')
                     ->where('c.cmt_type', '=', 'Sa');
            })
            ->where('c.cmt_id', $cmt_id)
            ->select(
                'c.*',
                DB::raw("COALESCE(p.pcs_transtype, s.sor_transtype, 1) as pcs_transtype"),
                DB::raw("COALESCE(p.pcs_noloan, s.sor_noloan, false) as pcs_noloan"),
                DB::raw("COALESCE(p.pcs_intprice, s.sor_salary) as pcs_intprice"),
                DB::raw("COALESCE(p.pcs_inttax, 0) as pcs_inttax"),
                DB::raw("COALESCE(p.pcs_midprice, s.sor_salary) as pcs_midprice"),
                DB::raw("COALESCE(p.pcs_midtax, 0) as pcs_midtax"),
                DB::raw("COALESCE(p.pcs_price, s.sor_salary) as pcs_price")
            )
            ->first();

        if (!$commitment) {
            return back()->with('error', 'Commitment record not found.');
        }

        $request->validate([
            'trn_date'       => 'nullable|date|before_or_equal:today',
            'amount'         => 'nullable|numeric',
            'tax'            => 'nullable|numeric',
            'is_complete'    => 'nullable|boolean',
            'cmt_remarks'    => 'nullable|string',
            'confirm_return' => 'nullable|boolean',
        ], [
            'trn_date.before_or_equal' => 'The disbursement date cannot be in the future.',
            'trn_date.date'            => 'Please enter a valid disbursement date.',
        ], [
            'trn_date' => 'disbursement date',
            'amount'   => 'payment amount',
            'tax'      => 'tax amount',
        ]);

        $amount = (float)($request->amount ?? 0);
        $tax = (float)($request->tax ?? 0);
        $installmentTotal = $amount + $tax;

        $hasAmount = $request->filled('amount') && abs($amount) > 0.004;
        $hasTax = $request->filled('tax') && abs($tax) > 0.004;
        $isComplete = $request->boolean('is_complete');
        $remarks = $request->input('cmt_remarks');

        // A MINUS figure means money already disbursed has come back (a return / refund).
        // It is booked as an ordinary instalment carrying the opposite sign, so it nets off
        // the paid total instead of adding to it.
        $isReturn = $installmentTotal < -0.004;

        // Check if nothing to do
        if (!$hasAmount && !$hasTax && !$isComplete && $remarks === $commitment->cmt_remarks) {
            return back()->with('error', 'Please enter a payment amount or select Close Commitment.');
        }

        // Amount and tax must point the same way: a return is a return of both, never a
        // payment on one line and a refund on the other.
        if ($hasAmount && $hasTax && ($amount < 0) !== ($tax < 0)) {
            return back()->with('error', 'Amount and tax must both be positive (a payment) or both negative (a return). Record them as two separate entries if they really move in opposite directions.');
        }

        // A mixed pair that still nets out (e.g. amount 100, tax -100) is not a meaningful entry.
        if (($hasAmount || $hasTax) && abs($installmentTotal) <= 0.004) {
            return back()->with('error', 'The installment total works out to zero. Enter a positive figure to pay, or a minus figure to return money.');
        }

        // If payment values are provided, date is required
        if (($hasAmount || $hasTax) && !$request->filled('trn_date')) {
            return back()->with('error', 'Disbursement date is required when adding a payment installment.');
        }

        // A return must be confirmed explicitly — the browser dialog sets this, so a stray
        // minus sign can never be posted straight through.
        if ($isReturn && !$request->boolean('confirm_return')) {
            return back()->with('error', 'Returning PKR ' . number_format(abs($installmentTotal), 2)
                . ' was not confirmed. Enter the minus figure again and confirm the return when asked.');
        }

        // Remaining balance check. The sanctioned total is TAX-INCLUSIVE (pcs_price =
        // pcs_midprice + pcs_midtax), whereas cmt_amount is PRE-tax for transtype 1
        // (Queries/aud_chk_purcases-commitments.sql). Capping an amount+tax installment
        // against cmt_amount would reject every legitimate full settlement of a taxed case.
        $dir = $this->commitmentDirection($commitment);
        $currentTransactions = DB::table('fin.transactions')->where('trn_cmt_id', $cmt_id)->get();
        $totalAlreadyPaid = $dir * (float)$currentTransactions->sum(fn($t) => (float)$t->trn_amount2);
        $sanctionedTotal = abs((float)($commitment->pcs_price
            ?: (abs((float)$commitment->cmt_amount) + (float)($commitment->pcs_midtax ?? 0))));
        $remainingBalance = max(0, $sanctionedTotal - $totalAlreadyPaid);

        // You cannot hand back more than has actually gone out on this commitment.
        if ($isReturn && ($totalAlreadyPaid + $installmentTotal) < -0.50) {
            return back()->with('error', 'Return of PKR ' . number_format(abs($installmentTotal), 2)
                . ' is more than the PKR ' . number_format($totalAlreadyPaid, 2)
                . ' disbursed on this commitment. Reduce the figure to PKR '
                . number_format(max(0, $totalAlreadyPaid), 2) . ' or less.');
        }

        // Legacy never blocked an over-payment; Queries/aud_chk_purcases-transactions.sql only
        // *flags* anything outside ±10% of the sanctioned figure, and real history has 112
        // commitments settled above pcs_price (extra withholding tax, roundings). So allow up
        // to 110% with a warning and block only beyond that.
        $hardCeiling = $sanctionedTotal * 1.10;
        $paidAfterThis = $totalAlreadyPaid + $installmentTotal;

        if ($installmentTotal > 0 && $sanctionedTotal > 0 && $paidAfterThis > ($hardCeiling + 0.50)) {
            return back()->with('error', 'Payment of PKR ' . number_format($installmentTotal, 2)
                . ' would take the total paid to PKR ' . number_format($paidAfterThis, 2)
                . ', beyond 110% of the sanctioned total (PKR ' . number_format($sanctionedTotal, 2)
                . '). Correct the amount or raise a Data Revision on the case.');
        }

        $overSanction = $installmentTotal > 0 && $sanctionedTotal > 0
            && $paidAfterThis > ($sanctionedTotal + 0.50);

        DB::transaction(function () use ($cmt_id, $commitment, $request, $dir, $amount, $tax, $installmentTotal, $isComplete, $remarks) {
            // 1. Insert transaction if amount/tax was entered
            if (abs($installmentTotal) > 0.004) {
                $lastSeq = DB::table('fin.transactions')
                    ->where('trn_cmt_id', $cmt_id)
                    ->max('trn_seq') ?? 0;

                // Signed in the commitment's own direction: a payment keeps cmt_amount's sign,
                // a return (the operator typed a minus figure) gets the opposite one.
                DB::table('fin.transactions')->insert([
                    'trn_cmt_id'    => $cmt_id,
                    'trn_date'      => $request->trn_date,
                    'trn_amount1'   => $dir * $amount,
                    'trn_tax1'      => $dir * $tax,
                    'trn_amount2'   => $dir * $installmentTotal,
                    'trn_balance'   => 0,
                    'trn_seq'       => $lastSeq + 1,
                    'trn_transtype' => $commitment->pcs_transtype ?? 1,
                    'trn_noloan'    => $commitment->pcs_noloan ?? false,
                ]);
            }

            // 2. Update commitment status and remarks
            $updates = [];
            if ($isComplete) {
                $updates['cmt_status'] = 'Paid';
            }
            if ($remarks !== null) {
                $updates['cmt_remarks'] = $remarks;
            }

            if (!empty($updates)) {
                DB::table('fin.commitments')
                    ->where('cmt_id', $cmt_id)
                    ->update($updates);
            }

            // 3. If a salary commitment is settled as Paid, sync fin.salorders and hr.salreqs
            // (Legacy: fin_commitments_u_so.bas:70-85)
            if ($isComplete && $commitment->cmt_type === 'Sa') {
                $sor = DB::table('fin.salorders')->where('sor_id', $commitment->cmt_docid)->first();
                if ($sor) {
                    DB::table('fin.salorders')->where('sor_id', $sor->sor_id)->update([
                        'sor_status'   => 'Fulfilled',
                        'sor_closedtg' => now(),
                    ]);
                    if ($sor->sor_srq_id) {
                        DB::table('hr.salreqs')->where('srq_id', $sor->sor_srq_id)->update([
                            'srq_fulfilment' => $sor->sor_salary,
                            'srq_status'     => 'Fulfilled',
                            'srq_closedtg'   => now(),
                        ]);
                    }
                }
            }
        });

        if ($isReturn) {
            $msg = 'Return of PKR ' . number_format(abs($installmentTotal), 2)
                . ' recorded. Total paid on this commitment is now PKR ' . number_format($paidAfterThis, 2)
                . ', leaving PKR ' . number_format(max(0, $sanctionedTotal - $paidAfterThis), 2) . ' outstanding.';
        } elseif ($installmentTotal > 0) {
            $msg = 'Payment transaction of PKR ' . number_format($installmentTotal, 2) . ' recorded successfully.';
        } else {
            $msg = 'Commitment updated successfully.';
        }

        if ($isComplete) {
            $msg .= ' Commitment marked as Paid.';
        }

        if ($overSanction) {
            $msg .= ' NOTE: total paid (PKR ' . number_format($paidAfterThis, 2)
                . ') now exceeds the sanctioned total (PKR ' . number_format($sanctionedTotal, 2) . ').';
        }

        return redirect()->route('fin.payments.show', $cmt_id)->with('success', $msg);
    }

    /**
     * Screen for Salary Order Commitments (equivalent to legacy fin_commitments_u_so).
     */
    public function salaryPlaceholder(Request $request)
    {
        $this->ensureFinanceAuthorized();
        return redirect()->route('fin.payments.index', array_merge($request->all(), ['type' => 'salary']));
    }

    /**
     * 1-Click Pay for Salary Order Commitment (fin_commitments_u_so.bas cmdPaid_Click).
     * Disburses salary, creates fin.transactions record, sets cmt_status='Paid',
     * sor_status='Fulfilled', srq_status='Fulfilled', srq_fulfilment=sor_salary.
     */
    public function paySalaryCommitment(Request $request, int $cmtId)
    {
        $this->ensureFinanceAuthorized();

        $trnDate = $request->input('trn_date') ?? $request->input('payment_date');
        $request->merge(['trn_date' => $trnDate]);

        $request->validate([
            'trn_date' => 'required|date',
        ]);

        $commitment = DB::table('fin.commitments')
            ->where('cmt_id', $cmtId)
            ->where('cmt_type', 'Sa')
            ->first();

        if (!$commitment) {
            return back()->with('error', 'Salary commitment not found.');
        }

        if ($commitment->cmt_status !== 'Awaited') {
            return back()->with('error', "Commitment already has status '{$commitment->cmt_status}'.");
        }

        $sor = DB::table('fin.salorders')->where('sor_id', $commitment->cmt_docid)->first();
        if (!$sor) {
            return back()->with('error', 'Associated salary order not found.');
        }

        DB::transaction(function () use ($commitment, $sor, $request) {
            // 1. Add payment in fin.transactions (matching fin_commitments_u_so.bas)
            $lastSeq = DB::table('fin.transactions')
                ->where('trn_cmt_id', $commitment->cmt_id)
                ->max('trn_seq') ?? 0;

            DB::table('fin.transactions')->insert([
                'trn_cmt_id'    => $commitment->cmt_id,
                'trn_date'      => $request->trn_date,
                'trn_amount1'   => -1 * abs((float)$sor->sor_salary),
                'trn_tax1'      => 0,
                'trn_amount2'   => -1 * abs((float)$sor->sor_salary),
                'trn_balance'   => 0,
                'trn_seq'       => $lastSeq + 1,
                'trn_transtype' => $sor->sor_transtype ?? 1,
                'trn_noloan'    => $sor->sor_noloan ?? false,
            ]);

            // 2. Close salary order
            DB::table('fin.salorders')->where('sor_id', $sor->sor_id)->update([
                'sor_status'   => 'Fulfilled',
                'sor_closedtg' => now(),
            ]);

            // 3. Close salary requisition
            if ($sor->sor_srq_id) {
                DB::table('hr.salreqs')->where('srq_id', $sor->sor_srq_id)->update([
                    'srq_fulfilment' => $sor->sor_salary,
                    'srq_status'     => 'Fulfilled',
                    'srq_closedtg'   => now(),
                ]);
            }

            // 4. Close commitment
            DB::table('fin.commitments')->where('cmt_id', $commitment->cmt_id)->update([
                'cmt_status' => 'Paid',
            ]);
        });

        return back()->with('success', "Salary commitment #{$commitment->cmt_id} (Order #{$sor->sor_id} - {$sor->sor_empnamecomp}) marked as Paid successfully.");
    }

    /**
     * Bulk Pay for Salary Order Commitments (fin_commitments_u_so.bas cmdPaid_Click batch).
     */
    public function bulkPaySalaryCommitments(Request $request)
    {
        $this->ensureFinanceAuthorized();

        $trnDate = $request->input('trn_date') ?? $request->input('payment_date') ?? date('Y-m-d');
        $request->merge(['trn_date' => $trnDate]);

        $request->validate([
            'trn_date' => 'required|date',
            'cmt_ids'  => 'required|array|min:1',
            'cmt_ids.*'=> 'required|integer',
        ]);

        $cmtIds = $request->input('cmt_ids');
        $paidCount = 0;

        DB::transaction(function () use ($cmtIds, $trnDate, &$paidCount) {
            foreach ($cmtIds as $cmtId) {
                $commitment = DB::table('fin.commitments')
                    ->where('cmt_id', $cmtId)
                    ->where('cmt_type', 'Sa')
                    ->where('cmt_status', 'Awaited')
                    ->first();

                if (!$commitment) continue;

                $sor = DB::table('fin.salorders')->where('sor_id', $commitment->cmt_docid)->first();
                if (!$sor) continue;

                $lastSeq = DB::table('fin.transactions')
                    ->where('trn_cmt_id', $commitment->cmt_id)
                    ->max('trn_seq') ?? 0;

                DB::table('fin.transactions')->insert([
                    'trn_cmt_id'    => $commitment->cmt_id,
                    'trn_date'      => $trnDate,
                    'trn_amount1'   => -1 * abs((float)$sor->sor_salary),
                    'trn_tax1'      => 0,
                    'trn_amount2'   => -1 * abs((float)$sor->sor_salary),
                    'trn_balance'   => 0,
                    'trn_seq'       => $lastSeq + 1,
                    'trn_transtype' => $sor->sor_transtype ?? 1,
                    'trn_noloan'    => $sor->sor_noloan ?? false,
                ]);

                DB::table('fin.salorders')->where('sor_id', $sor->sor_id)->update([
                    'sor_status'   => 'Fulfilled',
                    'sor_closedtg' => now(),
                ]);

                if ($sor->sor_srq_id) {
                    DB::table('hr.salreqs')->where('srq_id', $sor->sor_srq_id)->update([
                        'srq_fulfilment' => $sor->sor_salary,
                        'srq_status'     => 'Fulfilled',
                        'srq_closedtg'   => now(),
                    ]);
                }

                DB::table('fin.commitments')->where('cmt_id', $commitment->cmt_id)->update([
                    'cmt_status' => 'Paid',
                ]);

                $paidCount++;
            }
        });

        return back()->with('success', "Successfully marked {$paidCount} salary order commitment(s) as Paid on {$trnDate}.");
    }

    /**
     * Helper to resolve the logged-in user's horizon lower and upper bounds.
     */
    private function getUserHorizon($user): array
    {
        if (!$user) {
            return [0, 99999999];
        }

        $userArea = strtolower(trim((string) ($user->acc_untarea ?? '')));
        $isHqOrFinance = in_array($userArea, ['fin', 'rdw', 'hqs', 'nrdi', 'it', 'rdwprj', 'prjrdw'], true);

        if ($isHqOrFinance) {
            $lower = (int)($user->acc_lowerm ?: 0);
            $upper = (int)($user->acc_upperm ?: 99999999);
        } else {
            $lower = (int)$user->acc_lowers;
            $upper = (int)$user->acc_uppers;

            if ($lower === 0 && $upper === 0) {
                $lower = (int)$user->acc_lowerm;
                $upper = (int)$user->acc_upperm;
            }

            if ($lower === 0 && $upper === 0) {
                $lower = (int)$user->acc_unt_id;
                $upper = (int)$user->acc_unt_id;
            }
        }

        return [$lower, $upper];
    }

    /**
     * Initiate a data revision for a Commitment (PCS).
     * Legacy fin_commitments_u_pcs_detail.bas:117.
     */
    public function reverseCommitment(Request $request, $id, \App\Services\DataRevisionService $revisionService)
    {
        \Illuminate\Support\Facades\Gate::authorize('initiate', \App\Models\AudRev::class);

        $user = Auth::user();
        $cmt = DB::table('fin.commitments')->where('cmt_id', $id)->first();
        if (!$cmt) {
            abort(404, 'Commitment not found.');
        }

        $userArea = strtolower(trim((string) ($user->acc_untarea ?? '')));
        $isFinOrAdmin = in_array($userArea, ['fin', 'rdw', 'hqs', 'it'], true) || ($user->acc_username === 'superadminrdw');

        if (!$isFinOrAdmin) {
            $cmtUnit = (int) ($cmt->cmt_unt_id ?? $cmt->cmt_effunt_id ?? 0);
            if (!app(\App\Services\Auth\DataScopeService::class)->canAccessUnit($user, $cmtUnit)) {
                abort(403, 'Unauthorized. Commitment is outside your unit scope.');
            }
        }

        $reason = $request->input('rev_reason') ?: $request->input('reason');

        $revision = $revisionService->createDataRevision(
            revObject: 'Commitment',
            objectId: $cmt->cmt_id,
            unitId: (int) ($cmt->cmt_unt_id ?? $cmt->cmt_effunt_id ?? $user->acc_unt_id),
            revType: \App\Enums\RevType::FULL_CASCADE,
            revRef: null,
            revObjectExt: null,
            intUnitId: (int) ($user->acc_unt_id ?? $cmt->cmt_unt_id),
            revReason: $reason
        );

        return redirect()->route('admin.reversals.show', $revision->rev_id)
            ->with('success', "Data revision draft #{$revision->rev_id} for Commitment #{$id} created successfully.");
    }

    /**
     * Initiate a data revision for a Payment Transaction.
     * Legacy fin_commitments_u_pcs_detail_sub2.bas:20.
     * RevType 3 (LINKED_CASCADE) exercising verified 'Payment - 3' cascade.
     */
    public function reversePayment(Request $request, $id, \App\Services\DataRevisionService $revisionService)
    {
        \Illuminate\Support\Facades\Gate::authorize('initiate', \App\Models\AudRev::class);

        $user = Auth::user();
        $trn = DB::table('fin.transactions')->where('trn_id', $id)->first();
        if (!$trn) {
            abort(404, 'Payment transaction not found.');
        }

        $cmt = DB::table('fin.commitments')->where('cmt_id', $trn->trn_cmt_id)->first();

        $userArea = strtolower(trim((string) ($user->acc_untarea ?? '')));
        $isFinOrAdmin = in_array($userArea, ['fin', 'rdw', 'hqs', 'it'], true) || ($user->acc_username === 'superadminrdw');

        if (!$isFinOrAdmin) {
            $cmtUnit = (int) ($cmt->cmt_unt_id ?? $cmt->cmt_effunt_id ?? 0);
            if (!app(\App\Services\Auth\DataScopeService::class)->canAccessUnit($user, $cmtUnit)) {
                abort(403, 'Unauthorized. Payment transaction is outside your unit scope.');
            }
        }

        $reason = $request->input('rev_reason') ?: $request->input('reason');

        $revision = $revisionService->createDataRevision(
            revObject: 'Payment',
            objectId: $trn->trn_id,
            unitId: (int) ($cmt->cmt_unt_id ?? $cmt->cmt_effunt_id ?? $user->acc_unt_id),
            revType: \App\Enums\RevType::LINKED_CASCADE, // Strictly RevType 3
            revRef: null,
            revObjectExt: null,
            intUnitId: (int) ($user->acc_unt_id ?? $cmt->cmt_unt_id),
            revReason: $reason
        );

        return redirect()->route('admin.reversals.show', $revision->rev_id)
            ->with('success', "Data revision draft #{$revision->rev_id} for Payment #{$id} created successfully.");
    }
}

