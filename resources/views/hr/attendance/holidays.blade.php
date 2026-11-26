@extends('welcome')

@section('content')
<style>
    @import url('https://fonts.googleapis.com/css2?family=Rajdhani:wght@600;700;800&family=Inter:wght@400;500;600;700&display=swap');

    .hr-holiday-hub {
        font-family: 'Inter', sans-serif;
        background: var(--rd-bg, #f8fafc) !important;
        min-height: 90vh;
        color: var(--rd-text1, #0f172a);
        padding-top: 18px;
        padding-bottom: 60px;
    }

    .rajdhani { font-family: 'Rajdhani', sans-serif; letter-spacing: 0.5px; }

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
    .row-withdrawn { opacity: 0.55; }
</style>

<div class="content-wrapper hr-holiday-hub">
    <div class="container-fluid px-4">

        <!-- Header -->
        <div class="d-flex justify-content-between align-items-center flex-wrap mb-3" style="gap: 15px;">
            <div>
                <div class="d-flex align-items-center" style="gap: 10px;">
                    <a href="{{ route('divhr.employelist', ['mode' => 'm']) }}" class="btn btn-sm btn-outline-secondary rounded-circle shadow-sm" style="width: 32px; height: 32px; display: inline-flex; align-items: center; justify-content: center;" title="Back to Hired Employees">
                        <i class="fas fa-arrow-left"></i>
                    </a>
                    <h2 class="m-0 rajdhani font-weight-bold" style="color: #0284c7; font-size: 1.7rem;">
                        <i class="fas fa-calendar-day mr-2"></i> ATTENDANCE HOLIDAY CALENDAR
                    </h2>
                </div>
                <div class="text-muted small mt-1">
                    <span class="badge badge-info font-weight-bold mr-2"><i class="fas fa-shield-alt mr-1"></i> HR EXCLUSIVE</span>
                    Mark Eid and other official holidays. The attendance sheet marks them <strong>Z</strong> exactly like a
                    weekend, and salary counts them as non-working days.
                </div>
            </div>
            <div class="d-flex align-items-center" style="gap: 8px;">
                <a href="{{ route('hr.attendance.unlock_list') }}" class="btn btn-sm btn-outline-warning shadow-sm font-weight-bold">
                    <i class="fas fa-unlock-alt mr-1"></i> Unlock Attendance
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

        <!-- Declare a holiday -->
        <div class="card-clean p-3 mb-4" style="border-left: 4px solid #0ea5e9 !important;">
            <div class="rajdhani font-weight-bold text-dark mb-2" style="font-size: 15px;">
                <i class="fas fa-plus-circle text-info mr-1"></i> DECLARE A HOLIDAY
            </div>
            <form method="POST" action="{{ route('hr.attendance.holidays.store') }}" id="holiday-form">
                @csrf
                <div class="row align-items-end">
                    <div class="col-md-2 mb-2">
                        <label class="small text-muted font-weight-bold mb-1">From date <span class="text-danger">*</span></label>
                        <input type="date" name="start_date" id="hol-start" class="form-control form-control-sm" value="{{ old('start_date') }}" required>
                    </div>
                    <div class="col-md-2 mb-2">
                        <label class="small text-muted font-weight-bold mb-1">To date <span class="text-danger">*</span></label>
                        <input type="date" name="end_date" id="hol-end" class="form-control form-control-sm" value="{{ old('end_date') }}" required>
                        <small class="text-muted" style="font-size: 10.5px;">Same day? Put the same date in both.</small>
                    </div>
                    <div class="col-md-3 mb-2">
                        <label class="small text-muted font-weight-bold mb-1">Holiday name <span class="text-danger">*</span></label>
                        <input type="text" name="title" class="form-control form-control-sm" placeholder="e.g. Eid ul Fitr" value="{{ old('title') }}" maxlength="200" required>
                    </div>
                    <div class="col-md-2 mb-2">
                        <label class="small text-muted font-weight-bold mb-1">Applies to</label>
                        <select name="unit_id" class="form-control form-control-sm">
                            <option value="all">— All Divisions —</option>
                            @foreach($divisions as $div)
                                <option value="{{ $div->unt_id }}" {{ old('unit_id') == $div->unt_id ? 'selected' : '' }}>
                                    {{ $div->unt_name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2 mb-2">
                        <label class="small text-muted font-weight-bold mb-1">Remarks</label>
                        <input type="text" name="remarks" class="form-control form-control-sm" placeholder="Optional note" value="{{ old('remarks') }}" maxlength="1000">
                    </div>
                    <div class="col-md-1 mb-2">
                        <button type="submit" class="btn btn-sm btn-info btn-block font-weight-bold shadow-sm">
                            <i class="fas fa-calendar-check mr-1"></i> Set
                        </button>
                    </div>
                </div>
                <div class="small text-muted mt-1">
                    <i class="fas fa-info-circle mr-1"></i>
                    Saturdays and Sundays inside the range are skipped: they are already permanent weekends.
                    Days in a payroll period that is already closed are left untouched.
                </div>
            </form>
        </div>

        <!-- Declared holidays -->
        <div class="card-clean shadow-sm overflow-hidden">
            <div class="px-3 py-2 border-bottom d-flex justify-content-between align-items-center flex-wrap" style="gap: 10px; background: #fcfcfd;">
                <span class="rajdhani font-weight-bold text-dark" style="font-size: 15px;">
                    <i class="fas fa-list mr-1"></i> DECLARED HOLIDAYS — {{ $year }}
                </span>
                <form method="GET" action="{{ route('hr.attendance.holidays') }}" class="m-0 d-flex align-items-center" style="gap: 8px;">
                    <label class="small text-muted font-weight-bold m-0">Year</label>
                    <select name="year" class="form-control form-control-sm" style="width: 110px;" onchange="this.form.submit()">
                        @foreach($years as $y)
                            <option value="{{ $y }}" {{ (int) $year === (int) $y ? 'selected' : '' }}>{{ $y }}</option>
                        @endforeach
                    </select>
                </form>
            </div>
            <div class="table-responsive">
                <table class="table table-clean table-hover mb-0">
                    <thead>
                        <tr>
                            <th style="width: 14%;">Date</th>
                            <th style="width: 10%;">Day</th>
                            <th style="width: 24%;">Holiday</th>
                            <th style="width: 18%;">Applies to</th>
                            <th style="width: 18%;">Declared by</th>
                            <th style="width: 10%;" class="text-center">Status</th>
                            <th style="width: 6%;" class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($holidays as $h)
                            @php $dt = \Carbon\Carbon::parse($h->ahl_date); @endphp
                            <tr class="{{ $h->ahl_is_active ? '' : 'row-withdrawn' }}">
                                <td class="font-weight-bold text-dark">{{ $dt->format('d-M-Y') }}</td>
                                <td><span class="badge badge-secondary">{{ $dt->format('D') }}</span></td>
                                <td>
                                    <div class="font-weight-bold text-dark">{{ $h->ahl_title }}</div>
                                    @if(!empty($h->ahl_remarks))
                                        <div class="small text-muted">{{ $h->ahl_remarks }}</div>
                                    @endif
                                </td>
                                <td>
                                    @if($h->ahl_unt_id === null)
                                        <span class="badge badge-primary">All Divisions</span>
                                    @else
                                        <span class="badge badge-light border text-dark">{{ $h->unt_name ?? ('Unit ' . $h->ahl_unt_id) }}</span>
                                    @endif
                                </td>
                                <td class="small text-muted">
                                    {{ $h->ahl_username ?? '—' }}<br>
                                    <span style="font-size: 10.5px;">{{ $h->created_at ? \Carbon\Carbon::parse($h->created_at)->format('d-M-Y H:i') : '' }}</span>
                                </td>
                                <td class="text-center">
                                    @if($h->ahl_is_active)
                                        <span class="badge badge-success">Active</span>
                                    @else
                                        <span class="badge badge-secondary">Withdrawn</span>
                                    @endif
                                </td>
                                <td class="text-center">
                                    @if($h->ahl_is_active)
                                        <form method="POST" action="{{ route('hr.attendance.holidays.withdraw', ['holidayId' => $h->ahl_id]) }}" class="d-inline"
                                              onsubmit="return confirm('Withdraw the holiday on {{ $dt->format('d-M-Y') }}?\n\nThe Z mark is cleared from the attendance sheets, leaving those cells empty for HR to mark.');">
                                            @csrf
                                            <button type="submit" class="btn btn-xs btn-outline-danger py-0 px-2" style="font-size: 11px;">
                                                <i class="fas fa-times mr-1"></i> Withdraw
                                            </button>
                                        </form>
                                    @else
                                        <span class="text-muted small">—</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-center py-5 text-muted">
                                    <i class="fas fa-calendar fa-3x mb-3 text-secondary opacity-50"></i>
                                    <p class="font-weight-bold mb-0">No holiday declared for {{ $year }}.</p>
                                    <small>Saturdays and Sundays are always non-working and are not listed here.</small>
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
    const start = document.getElementById('hol-start');
    const end = document.getElementById('hol-end');

    // A single-day holiday is the common case: filling "from" fills "to".
    start.addEventListener('change', function () {
        end.min = start.value;
        if (!end.value || end.value < start.value) {
            end.value = start.value;
        }
    });
});
</script>
@endsection
