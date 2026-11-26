@extends('welcome')

@section('content')
<style>
    @import url('https://fonts.googleapis.com/css2?family=Rajdhani:wght@600;700;800&family=Inter:wght@400;500;600;700&display=swap');

    .hr-unlock-hub {
        font-family: 'Inter', sans-serif;
        background: var(--rd-bg, #f8fafc) !important;
        min-height: 90vh;
        color: var(--rd-text1, #0f172a);
        padding-top: 18px;
        padding-bottom: 90px;
    }

    .rajdhani {
        font-family: 'Rajdhani', sans-serif;
        letter-spacing: 0.5px;
    }

    .card-clean {
        background: #ffffff;
        border: 1.5px solid #e2e8f0;
        border-radius: 12px;
        box-shadow: 0 4px 16px rgba(15, 23, 42, 0.04);
    }

    .table-clean { background: #ffffff; color: #1e293b; }
    .table-clean th {
        background: #f8fafc !important;
        border-bottom: 2px solid #e2e8f0 !important;
        border-top: none !important;
        color: #475569 !important;
        font-family: 'Rajdhani', sans-serif;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        font-size: 13px;
        font-weight: 700;
        padding: 10px 14px !important;
        white-space: nowrap;
    }
    .table-clean td {
        border-bottom: 1px solid #f1f5f9 !important;
        padding: 10px 14px !important;
        vertical-align: middle;
    }
    .table-clean tbody tr.row-picked { background: #fffbeb !important; }

    .badge-status {
        padding: 5px 10px;
        border-radius: 20px;
        font-size: 11px;
        font-weight: 700;
        text-transform: uppercase;
    }

    .pick-box { width: 17px; height: 17px; cursor: pointer; }

    /* Sticky bulk action bar */
    .bulk-bar {
        position: sticky;
        bottom: 0;
        z-index: 30;
        background: #ffffff;
        border-top: 3px solid #d97706;
        box-shadow: 0 -6px 20px rgba(15, 23, 42, 0.10);
        border-radius: 12px 12px 0 0;
    }

    .select2-container--bootstrap4 .select2-selection {
        border-radius: 6px !important;
        border-color: #cbd5e1 !important;
        font-size: 12px !important;
        min-height: 31px !important;
        height: 31px !important;
    }
    .select2-container--bootstrap4 .select2-selection--single .select2-selection__rendered {
        line-height: 29px !important;
        padding-left: 8px !important;
    }
</style>

<div class="content-wrapper hr-unlock-hub">
    <div class="container-fluid px-4">

        <!-- Header -->
        <div class="d-flex justify-content-between align-items-center flex-wrap mb-3" style="gap: 15px;">
            <div>
                <div class="d-flex align-items-center" style="gap: 10px;">
                    <a href="{{ route('divhr.employelist', ['mode' => 'm']) }}" class="btn btn-sm btn-outline-secondary rounded-circle shadow-sm" style="width: 32px; height: 32px; display: inline-flex; align-items: center; justify-content: center;" title="Back to Hired Employees">
                        <i class="fas fa-arrow-left"></i>
                    </a>
                    <h2 class="m-0 rajdhani font-weight-bold" style="color: #d97706; font-size: 1.7rem;">
                        <i class="fas fa-unlock-alt mr-2"></i> HR ATTENDANCE UNLOCK HUB
                    </h2>
                </div>
                <div class="text-muted small mt-1">
                    <span class="badge badge-warning text-dark font-weight-bold mr-2"><i class="fas fa-shield-alt mr-1"></i> HR EXCLUSIVE</span>
                    Tick the employees, pick a date range, and unlock in one go. Every unlock relocks by itself at <strong>5:00 PM</strong>.
                </div>
            </div>
            <div class="d-flex align-items-center" style="gap: 8px;">
                <a href="{{ route('hr.attendance.holidays') }}" class="btn btn-sm btn-outline-info shadow-sm font-weight-bold">
                    <i class="fas fa-calendar-day mr-1"></i> Set as Holiday
                </a>
                <a href="{{ route('divhr.employelist', ['mode' => 'm']) }}" class="btn btn-sm btn-outline-primary shadow-sm font-weight-bold">
                    <i class="fas fa-users mr-1"></i> Hired Employees
                </a>
            </div>
        </div>

        @if(session('success'))
            <div class="alert alert-success alert-dismissible fade show shadow-sm py-2 px-3 small border-0" style="background: #f0fdf4; color: #15803d; border-left: 4px solid #16a34a !important;">
                <i class="fas fa-check-circle mr-2"></i> {{ session('success') }}
                <button type="button" class="close text-success" data-dismiss="alert">&times;</button>
            </div>
        @endif

        @if($errors->any())
            <div class="alert alert-danger alert-dismissible fade show shadow-sm py-2 px-3 small border-0" style="background: #fef2f2; color: #b91c1c; border-left: 4px solid #dc2626 !important;">
                <i class="fas fa-exclamation-triangle mr-2"></i> {{ $errors->first() }}
                <button type="button" class="close text-danger" data-dismiss="alert">&times;</button>
            </div>
        @endif

        <!-- Filters -->
        <div class="card-clean p-3 mb-3">
            <form method="GET" action="{{ route('hr.attendance.unlock_list') }}">
                <input type="hidden" name="status" value="{{ $status }}">
                <div class="row align-items-end">
                    <div class="col-md-4 mb-2">
                        <label class="small text-muted font-weight-bold mb-1">Search Employee (Name, ID, Rank)</label>
                        <div class="input-group input-group-sm">
                            <div class="input-group-prepend">
                                <span class="input-group-text bg-white"><i class="fas fa-search text-muted"></i></span>
                            </div>
                            <input type="text" name="term" value="{{ $term }}" class="form-control" placeholder="Type name, emp ID or rank...">
                        </div>
                    </div>
                    <div class="col-md-3 mb-2">
                        <label class="small text-muted font-weight-bold mb-1">Filter Division / Unit</label>
                        <select name="unit_id" class="form-control form-control-sm" onchange="this.form.submit()">
                            <option value="all" {{ $unitId == 'all' ? 'selected' : '' }}>— All Divisions &amp; Units —</option>
                            @foreach($divisions as $div)
                                <option value="{{ $div->unt_id }}" {{ $unitId == $div->unt_id ? 'selected' : '' }}>
                                    {{ $div->unt_name }} @if(!empty($div->unt_namesh)) ({{ $div->unt_namesh }}) @endif
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3 mb-2">
                        <label class="small text-muted font-weight-bold mb-1">Employee Status</label>
                        <div class="btn-group btn-group-sm w-100 shadow-sm" role="group">
                            <a href="{{ route('hr.attendance.unlock_list', ['status' => 'Current', 'term' => $term, 'unit_id' => $unitId]) }}"
                               class="btn {{ $status === 'Current' ? 'btn-primary font-weight-bold' : 'btn-outline-secondary' }}">Current</a>
                            <a href="{{ route('hr.attendance.unlock_list', ['status' => 'Previous', 'term' => $term, 'unit_id' => $unitId]) }}"
                               class="btn {{ $status === 'Previous' ? 'btn-success font-weight-bold' : 'btn-outline-secondary' }}">Previous</a>
                            <a href="{{ route('hr.attendance.unlock_list', ['status' => 'All', 'term' => $term, 'unit_id' => $unitId]) }}"
                               class="btn {{ $status === 'All' ? 'btn-warning font-weight-bold' : 'btn-outline-secondary' }}">All</a>
                        </div>
                    </div>
                    <div class="col-md-2 mb-2 text-right">
                        <button type="submit" class="btn btn-sm btn-primary font-weight-bold shadow-sm mr-1">
                            <i class="fas fa-filter mr-1"></i> Filter
                        </button>
                        <a href="{{ route('hr.attendance.unlock_list') }}" class="btn btn-sm btn-light border shadow-sm">Reset</a>
                    </div>
                </div>
            </form>
        </div>

        <form id="bulk-unlock-form" method="POST" action="{{ route('hr.attendance.bulk_unlock') }}">
            @csrf
            <input type="hidden" name="term" value="{{ $term }}">
            <input type="hidden" name="unit_id" value="{{ $unitId }}">
            <input type="hidden" name="status" value="{{ $status }}">
            <input type="hidden" name="select_all" id="select-all-matching" value="0">

            <!-- Employees -->
            <div class="card-clean shadow-sm overflow-hidden mb-3">
                <div class="d-flex justify-content-between align-items-center flex-wrap px-3 py-2 border-bottom" style="gap: 10px; background: #fcfcfd;">
                    <div class="small text-muted">
                        <strong class="text-dark"><span id="picked-count">0</span></strong> employee(s) selected
                        <span class="text-muted">&nbsp;·&nbsp; {{ $matchingCount }} match the current filter</span>
                    </div>
                    <div class="d-flex align-items-center" style="gap: 8px;">
                        <button type="button" id="btn-pick-page" class="btn btn-xs btn-outline-secondary py-0 px-2" style="font-size: 11px;">
                            <i class="fas fa-check-double mr-1"></i> Select this page
                        </button>
                        <button type="button" id="btn-pick-all" class="btn btn-xs btn-outline-warning py-0 px-2 font-weight-bold" style="font-size: 11px;">
                            <i class="fas fa-globe mr-1"></i> Select all {{ $matchingCount }} matching
                        </button>
                        <button type="button" id="btn-pick-clear" class="btn btn-xs btn-light border py-0 px-2" style="font-size: 11px;">Clear</button>
                    </div>
                </div>

                <div id="all-matching-note" class="px-3 py-2 small border-bottom" style="display: none; background: #fffbeb; color: #92400e;">
                    <i class="fas fa-info-circle mr-1"></i>
                    All <strong>{{ $matchingCount }}</strong> employees matching the current filter will be unlocked, not just the ones on this page.
                </div>

                <div class="table-responsive">
                    <table class="table table-clean table-hover mb-0">
                        <thead>
                            <tr>
                                <th style="width: 42px;" class="text-center">
                                    <input type="checkbox" id="pick-header" class="pick-box" title="Select employees on this page">
                                </th>
                                <th style="width: 12%;">Employee ID</th>
                                <th style="width: 25%;">Employee Name</th>
                                <th style="width: 18%;">Rank / Designation</th>
                                <th style="width: 20%;">Division / Unit</th>
                                <th style="width: 10%;" class="text-center">Status</th>
                                <th style="width: 12%;" class="text-center">Day-by-day</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($employees as $emp)
                                <tr>
                                    <td class="text-center">
                                        <input type="checkbox" name="emp_ids[]" value="{{ $emp->emp_id }}" class="pick-box pick-emp">
                                    </td>
                                    <td class="font-weight-bold font-monospace" style="color: #2563eb;">{{ $emp->emp_id }}</td>
                                    <td>
                                        <div class="font-weight-bold text-dark">{{ $emp->emp_name }}</div>
                                        @if(!empty($emp->emp_joindt))
                                            <div class="small text-muted">Joined: {{ \Carbon\Carbon::parse($emp->emp_joindt)->format('d-M-Y') }}</div>
                                        @endif
                                    </td>
                                    <td><span class="text-secondary">{{ $emp->emp_rank ?? '—' }}</span></td>
                                    <td><span class="badge badge-light border text-dark">{{ $emp->unt_name ?? '—' }}</span></td>
                                    <td class="text-center">
                                        @if(in_array(strtolower((string) $emp->emp_status), ['active', 'current']))
                                            <span class="badge-status bg-success text-white">Active</span>
                                        @else
                                            <span class="badge-status bg-secondary text-white">{{ $emp->emp_status }}</span>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        <a href="{{ route('hr.attendance.unlock_employee', ['empId' => $emp->emp_id]) }}" class="btn btn-sm btn-outline-warning font-weight-bold" style="border-radius: 6px; font-size: 11px;">
                                            <i class="fas fa-calendar-check mr-1"></i> Open Month
                                        </a>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="text-center py-5 text-muted">
                                        <i class="fas fa-user-slash fa-3x mb-3 text-secondary opacity-50"></i>
                                        <p class="font-weight-bold mb-0">No employees found matching criteria.</p>
                                        <small>Try clearing your search term or unit filter.</small>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if($employees->hasPages())
                    <div class="p-3 border-top d-flex justify-content-between align-items-center">
                        <span class="small text-muted">
                            Showing {{ $employees->firstItem() ?? 0 }} to {{ $employees->lastItem() ?? 0 }} of {{ $employees->total() }} employees
                        </span>
                        {{ $employees->links() }}
                    </div>
                @endif
            </div>

            <!-- Bulk unlock bar -->
            <div class="bulk-bar p-3">
                <div class="d-flex align-items-center mb-2" style="gap: 8px;">
                    <span class="rajdhani font-weight-bold text-dark" style="font-size: 15px;">
                        <i class="fas fa-bolt text-warning mr-1"></i> BULK UNLOCK
                    </span>
                    <span class="small text-muted">
                        Saturdays, Sundays, declared holidays and future dates are skipped automatically.
                    </span>
                </div>
                <div class="row align-items-end">
                    <div class="col-md-2 mb-2">
                        <label class="small text-muted font-weight-bold mb-1">From date <span class="text-danger">*</span></label>
                        <input type="date" name="start_date" id="bulk-start" class="form-control form-control-sm"
                               max="{{ now()->toDateString() }}" value="{{ old('start_date') }}" required>
                    </div>
                    <div class="col-md-2 mb-2">
                        <label class="small text-muted font-weight-bold mb-1">To date <span class="text-danger">*</span></label>
                        <input type="date" name="end_date" id="bulk-end" class="form-control form-control-sm"
                               max="{{ now()->toDateString() }}" value="{{ old('end_date') }}" required>
                    </div>
                    <div class="col-md-4 mb-2">
                        <label class="small text-muted font-weight-bold mb-1">Authorizing Case File <span class="text-danger">*</span></label>
                        <select name="case_id" id="bulk-case" class="form-control form-control-sm" required>
                            <option value="">-- Search Approved Case File --</option>
                            @foreach($approvedCaseFiles as $cf)
                                <option value="{{ $cf->gcs_id }}" data-file-no="{{ ltrim($cf->gcs_file_no, '#') }}" {{ old('case_id') == $cf->gcs_id ? 'selected' : '' }}>
                                    {{ ltrim($cf->gcs_file_no, '#') }} — {{ $cf->gcs_title }}
                                </option>
                            @endforeach
                            @foreach($otherCaseFiles as $cf)
                                <option value="{{ $cf->gcs_id }}" data-unapproved="1" data-file-no="{{ ltrim($cf->gcs_file_no, '#') }}" {{ old('case_id') == $cf->gcs_id ? 'selected' : '' }}>
                                    {{ ltrim($cf->gcs_file_no, '#') }} — {{ $cf->gcs_title }} ({{ $cf->gcs_status }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3 mb-2">
                        <label class="small text-muted font-weight-bold mb-1">Reason / Remarks <span class="text-danger">*</span></label>
                        <input type="text" name="remarks" id="bulk-remarks" class="form-control form-control-sm"
                               placeholder="Same remarks for every selected day..." value="{{ old('remarks') }}" maxlength="1000" required>
                    </div>
                    <div class="col-md-1 mb-2">
                        <button type="submit" id="btn-bulk-submit" class="btn btn-sm btn-warning btn-block font-weight-bold shadow-sm text-dark">
                            <i class="fas fa-unlock-alt mr-1"></i> Unlock
                        </button>
                    </div>
                </div>
            </div>
        </form>

        <!-- Currently open days -->
        <div class="card-clean shadow-sm overflow-hidden mt-4">
            <div class="px-3 py-2 border-bottom d-flex justify-content-between align-items-center" style="background: #fcfcfd;">
                <span class="rajdhani font-weight-bold text-dark" style="font-size: 15px;">
                    <i class="fas fa-door-open text-success mr-1"></i> CURRENTLY UNLOCKED DAYS
                </span>
                <span class="small text-muted">{{ $activeUnlocks->count() }} open — each closes at its relock time</span>
            </div>
            <div class="table-responsive" style="max-height: 340px; overflow-y: auto;">
                <table class="table table-clean table-sm mb-0">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Employee</th>
                            <th>Case File</th>
                            <th>Reason</th>
                            <th>Unlocked by</th>
                            <th>Relocks at</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($activeUnlocks as $u)
                            <tr>
                                <td class="font-weight-bold text-dark">{{ \Carbon\Carbon::parse($u->aul_date)->format('d-M-Y') }}</td>
                                <td>
                                    <div class="text-dark">{{ $u->emp_name ?? '—' }}</div>
                                    <div class="small text-muted font-monospace">{{ $u->aul_emp_id }}</div>
                                </td>
                                <td class="small">{{ ltrim((string) $u->aul_case_file_no, '#') ?: '—' }}</td>
                                <td class="small text-secondary text-truncate" style="max-width: 240px;" title="{{ $u->aul_remarks }}">{{ $u->aul_remarks }}</td>
                                <td class="small text-muted">
                                    {{ $u->aul_username }}<br>
                                    <span style="font-size: 10.5px;">{{ $u->aul_unlocked_at ? \Carbon\Carbon::parse($u->aul_unlocked_at)->format('d-M-Y H:i') : '' }}</span>
                                </td>
                                <td class="small">
                                    @if($u->aul_expires_at)
                                        <span class="badge badge-light border text-dark">{{ \Carbon\Carbon::parse($u->aul_expires_at)->format('d-M-Y H:i') }}</span>
                                    @else
                                        <span class="badge badge-secondary">No expiry (legacy)</span>
                                    @endif
                                </td>
                                <td class="text-center">
                                    <form method="POST" action="{{ route('hr.attendance.relock', ['unlockId' => $u->aul_id]) }}" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn btn-xs btn-outline-danger py-0 px-2" style="font-size: 11px;">
                                            <i class="fas fa-lock mr-1"></i> Lock now
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-center text-muted py-4">
                                    <i class="fas fa-lock mr-1"></i> Nothing is unlocked right now.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const pickHeader   = document.getElementById('pick-header');
    const pickAllFlag  = document.getElementById('select-all-matching');
    const allNote      = document.getElementById('all-matching-note');
    const countLabel   = document.getElementById('picked-count');
    const matchingTotal = {{ (int) $matchingCount }};

    function boxes() {
        return Array.from(document.querySelectorAll('.pick-emp'));
    }

    function refresh() {
        const picked = boxes().filter(b => b.checked);
        const allMatching = pickAllFlag.value === '1';

        countLabel.textContent = allMatching ? matchingTotal : picked.length;
        allNote.style.display = allMatching ? 'block' : 'none';

        boxes().forEach(b => {
            b.closest('tr').classList.toggle('row-picked', b.checked || allMatching);
        });

        if (pickHeader) {
            pickHeader.checked = boxes().length > 0 && picked.length === boxes().length;
        }
    }

    function clearAllMatching() {
        pickAllFlag.value = '0';
    }

    boxes().forEach(b => b.addEventListener('change', function () {
        clearAllMatching();
        refresh();
    }));

    if (pickHeader) {
        pickHeader.addEventListener('change', function () {
            clearAllMatching();
            boxes().forEach(b => { b.checked = pickHeader.checked; });
            refresh();
        });
    }

    document.getElementById('btn-pick-page').addEventListener('click', function () {
        clearAllMatching();
        boxes().forEach(b => { b.checked = true; });
        refresh();
    });

    document.getElementById('btn-pick-all').addEventListener('click', function () {
        pickAllFlag.value = '1';
        boxes().forEach(b => { b.checked = true; });
        refresh();
    });

    document.getElementById('btn-pick-clear').addEventListener('click', function () {
        clearAllMatching();
        boxes().forEach(b => { b.checked = false; });
        refresh();
    });

    // Keep the end date at or after the start date.
    const start = document.getElementById('bulk-start');
    const end = document.getElementById('bulk-end');
    start.addEventListener('change', function () {
        end.min = start.value;
        if (end.value && end.value < start.value) {
            end.value = start.value;
        }
    });

    // Searchable case dropdown where Select2 is available.
    if (typeof $ !== 'undefined' && typeof $.fn.select2 !== 'undefined') {
        $('#bulk-case').select2({
            theme: 'bootstrap4',
            placeholder: '-- Search Approved Case File --',
            width: '100%',
            matcher: function (params, data) {
                if (!data.element) return data;
                const term = $.trim(params.term || '');
                const isUnapproved = $(data.element).data('unapproved') == '1';
                if (term === '') {
                    return (isUnapproved && !$(data.element).is(':selected')) ? null : data;
                }
                const clean = term.toLowerCase().replace(/#/g, '').trim();
                const text = (data.text || '').toLowerCase().replace(/#/g, '');
                const fileNo = ($(data.element).data('file-no') || '').toString().toLowerCase().replace(/#/g, '');
                return (text.indexOf(clean) > -1 || fileNo.indexOf(clean) > -1) ? data : null;
            }
        });
    }

    document.getElementById('bulk-unlock-form').addEventListener('submit', function (e) {
        const allMatching = pickAllFlag.value === '1';
        const picked = boxes().filter(b => b.checked).length;

        if (!allMatching && picked === 0) {
            e.preventDefault();
            alert('⚠️ Please tick at least one employee before unlocking.');
            return;
        }
        if (!document.getElementById('bulk-case').value) {
            e.preventDefault();
            alert('⚠️ CASE FILE LAZMI HAI: select an authorizing Case File.');
            return;
        }
        if (!document.getElementById('bulk-remarks').value.trim()) {
            e.preventDefault();
            alert('⚠️ REMARKS LAZMI HAIN: enter the reason for unlocking.');
            return;
        }

        const who = allMatching ? (matchingTotal + ' employee(s) matching the filter') : (picked + ' employee(s)');
        const from = document.getElementById('bulk-start').value;
        const to = document.getElementById('bulk-end').value;
        if (!confirm('Unlock ' + from + ' to ' + to + ' for ' + who + '?\n\nWeekends, holidays and future dates are skipped. Everything relocks at 5:00 PM.')) {
            e.preventDefault();
            return;
        }

        const btn = document.getElementById('btn-bulk-submit');
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
    });

    refresh();
});
</script>
@endsection
