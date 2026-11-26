<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\GenericCase;
use App\Models\HrAttendance;
use App\Models\HrAttendanceUnlock;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * HR Attendance Lock Hub.
 *
 * Two jobs, both HR-only:
 *   1. Unlock locked attendance days (single employee, or many employees over a
 *      date range) against an authorizing General Case File. Every unlock
 *      closes again automatically at 17:00.
 *   2. Declare official holidays (Eid, national holidays) so the sheet treats
 *      them like weekends and salary picks them up as non-working days.
 */
class AttendanceLockController extends Controller
{
    /** Longest date range accepted in one bulk unlock. */
    protected const MAX_RANGE_DAYS = 62;

    public function __construct(
        protected AttendanceService $attendanceService
    ) {}

    /**
     * Only HR may unlock attendance or declare holidays.
     */
    protected function authorizeHr(): void
    {
        $user = Auth::user();
        if (!$user) {
            abort(401, 'Unauthenticated');
        }

        if (!self::userIsHrAttendanceManager($user)) {
            abort(403, 'Access denied. Only HR users are authorized to unlock attendance or declare holidays.');
        }
    }

    /**
     * Shared with the Blade views so the buttons appear for exactly the people
     * who can actually use them.
     *
     * HR and nobody else. Deliberately no superadmin or god-mode bypass: while
     * god mode is controlling another account the session still carries
     * impersonated_by_god, so a bypass there would put the unlock and holiday
     * buttons in front of the Finance (or any other) user being impersonated.
     * The area of the account actually in use is the only thing that counts.
     */
    public static function userIsHrAttendanceManager($user): bool
    {
        if (!$user) {
            return false;
        }

        $area = strtolower(trim((string) ($user->acc_untarea ?? '')));

        return in_array($area, ['hr', 'humanresources'], true);
    }

    // ------------------------------------------------------------------
    // Unlock hub
    // ------------------------------------------------------------------

    /**
     * Employee picker + bulk unlock panel.
     */
    public function unlockList(Request $request): View
    {
        $this->authorizeHr();

        $term = trim((string) $request->get('term', ''));
        $unitId = $request->get('unit_id', 'all');
        $status = $request->get('status', 'Current');

        $employees = $this->employeeQuery($term, $unitId, $status)
            ->orderBy('hr.emps.emp_name', 'asc')
            ->paginate(25)
            ->withQueryString();

        $matchingCount = $this->employeeQuery($term, $unitId, $status)->count();

        $divisions = DB::table('cen.units')->orderBy('unt_name')->get();

        [$approvedCaseFiles, $otherCaseFiles] = $this->caseFileLists();

        // Unlocks still in force, so HR can see what is open right now.
        $activeUnlocks = DB::table('hr.attendance_unlocks as u')
            ->leftJoin('hr.emps as e', 'e.emp_id', '=', 'u.aul_emp_id')
            ->where('u.aul_is_active', true)
            ->where(function ($q) {
                $q->whereNull('u.aul_expires_at')->orWhere('u.aul_expires_at', '>', now());
            })
            ->orderBy('u.aul_date')
            ->limit(200)
            ->get([
                'u.aul_id', 'u.aul_emp_id', 'u.aul_date', 'u.aul_day', 'u.aul_case_file_no',
                'u.aul_remarks', 'u.aul_username', 'u.aul_unlocked_at', 'u.aul_expires_at',
                'e.emp_name',
            ]);

        return view('hr.attendance.unlock.list', compact(
            'employees',
            'matchingCount',
            'divisions',
            'term',
            'unitId',
            'status',
            'approvedCaseFiles',
            'otherCaseFiles',
            'activeUnlocks'
        ));
    }

    /**
     * Monthly attendance of one employee, for day-by-day unlocking.
     */
    public function unlockEmployee(Request $request, string $empId): View
    {
        $this->authorizeHr();

        $employee = DB::table('hr.emps')
            ->leftJoin('cen.units', 'hr.emps.emp_unt_id', '=', 'cen.units.unt_id')
            ->where('hr.emps.emp_id', $empId)
            ->first();

        if (!$employee) {
            abort(404, 'Employee not found.');
        }

        $monthStr = $request->get('month', Carbon::now()->format('Y-m'));
        try {
            $monthDate = Carbon::parse($monthStr . '-01');
        } catch (Exception) {
            $monthDate = Carbon::now()->startOfMonth();
            $monthStr = $monthDate->format('Y-m');
        }

        $prevMonth = $monthDate->copy()->subMonth()->format('Y-m');
        $nextMonth = $monthDate->copy()->addMonth()->format('Y-m');

        $att = HrAttendance::where('att_emp_id', $empId)
            ->whereDate('att_startdt', $monthDate->format('Y-m-d'))
            ->first();

        if (!$att) {
            $this->attendanceService->makeAttendanceSheet($monthStr);
            $att = HrAttendance::where('att_emp_id', $empId)
                ->whereDate('att_startdt', $monthDate->format('Y-m-d'))
                ->first();
        }

        [$approvedCaseFiles, $otherCaseFiles] = $this->caseFileLists();

        // Employee daily remarks for this sheet.
        $remarksMap = [];
        if ($att) {
            foreach (DB::table('hr.attendanceremarks')->where('atr_att_id', $att->att_id)->get() as $rem) {
                $remarksMap[$rem->atr_attday] = trim(str_replace(
                    ['[FINANCE_UNLOCKED]', '[FINANCE_RELOCKED]', '[FINANCE_LOCKED]'],
                    '',
                    (string) $rem->atr_remarks
                ));
            }
        }

        // Latest unlock record per day.
        $unlocksMap = [];
        if ($att) {
            foreach (HrAttendanceUnlock::where('aul_att_id', $att->att_id)->orderBy('aul_id', 'desc')->get() as $uRow) {
                if (!isset($unlocksMap[$uRow->aul_day])) {
                    $unlocksMap[$uRow->aul_day] = $uRow;
                }
            }
        }

        $unitId = (int) ($employee->emp_unt_id ?? 0);
        $nonWorking = $this->attendanceService->getNonWorkingDays($monthStr, $unitId);
        $holidayRows = $this->attendanceService->getHolidayRows(
            $monthDate->copy()->startOfMonth()->toDateString(),
            $monthDate->copy()->endOfMonth()->toDateString()
        );

        $today = Carbon::today();
        $daysInMonth = (int) $monthDate->daysInMonth;
        $days = [];
        $skippedNonWorking = 0;

        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dayCarbon = $monthDate->copy()->setDay($d);

            // Weekends and declared holidays are never locked and never
            // unlockable: nobody marks attendance on them.
            if (!empty($nonWorking[$d])) {
                $skippedNonWorking++;
                continue;
            }

            $col = 'att_' . $d;
            $unlockRecord = $unlocksMap[$d] ?? null;
            $isUnlocked = $unlockRecord ? $unlockRecord->isEffective() : false;

            $days[] = [
                'day'              => $d,
                'date'             => $dayCarbon->format('Y-m-d'),
                'date_formatted'   => $dayCarbon->format('d-M-Y'),
                'day_name'         => $dayCarbon->format('D'),
                'is_future'        => $dayCarbon->greaterThan($today),
                'is_today'         => $dayCarbon->isSameDay($today),
                'code'             => $att ? ($att->$col ?? '') : '',
                'raw_remark'       => $remarksMap[$d] ?? '',
                'clean_reason'     => $unlockRecord ? $unlockRecord->aul_remarks : '',
                'case_file_no'     => $unlockRecord ? $unlockRecord->aul_case_file_no : null,
                'case_id'          => $unlockRecord ? $unlockRecord->aul_case_id : null,
                'unlocked_by'      => ($unlockRecord && $unlockRecord->aul_unlocked_at)
                    ? ($unlockRecord->aul_username . ' on ' . Carbon::parse($unlockRecord->aul_unlocked_at)->format('d-M-Y H:i'))
                    : null,
                'relocked_by'      => ($unlockRecord && $unlockRecord->aul_relocked_at)
                    ? ($unlockRecord->aul_username . ' on ' . Carbon::parse($unlockRecord->aul_relocked_at)->format('d-M-Y H:i'))
                    : null,
                'expires_at'       => ($isUnlocked && $unlockRecord->aul_expires_at)
                    ? Carbon::parse($unlockRecord->aul_expires_at)->format('d-M-Y H:i')
                    : null,
                'is_unlocked'      => $isUnlocked,
                'is_locked'        => $att ? $this->attendanceService->isCellLocked($att, $d) : true,
            ];
        }

        // Holidays inside this month, listed so HR knows why days are missing.
        $monthHolidays = [];
        foreach ($holidayRows as $date => $rows) {
            foreach ($rows as $h) {
                if ($h->ahl_unt_id === null || (int) $h->ahl_unt_id === $unitId) {
                    $monthHolidays[$date] = $h->ahl_title;
                    break;
                }
            }
        }

        return view('hr.attendance.unlock.employee', compact(
            'employee',
            'att',
            'monthStr',
            'monthDate',
            'prevMonth',
            'nextMonth',
            'approvedCaseFiles',
            'otherCaseFiles',
            'days',
            'skippedNonWorking',
            'monthHolidays'
        ));
    }

    /**
     * Unlock or relock a single day.
     */
    public function saveUnlockDay(Request $request, string $empId): JsonResponse|RedirectResponse
    {
        $this->authorizeHr();

        $request->validate([
            'month'   => 'required|date_format:Y-m',
            'day'     => 'required|integer|min:1|max:31',
            'status'  => 'required|in:unlocked,locked',
            'remarks' => 'nullable|string|max:1000',
            'case_id' => 'nullable|integer',
        ]);

        $monthStr = $request->input('month');
        $day = (int) $request->input('day');
        $status = $request->input('status');
        $remarksInput = trim((string) $request->input('remarks', ''));
        $caseId = $request->input('case_id');

        $monthDate = Carbon::parse($monthStr . '-01');
        $dayCarbon = $monthDate->copy()->setDay($day);

        $fail = function (string $msg, string $field) use ($request) {
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $msg], 422)
                : back()->withErrors([$field => $msg]);
        };

        $case = null;

        if ($status === 'unlocked') {
            if (empty($caseId)) {
                return $fail('Selecting an authorizing General Case File (E-Office) is mandatory to unlock attendance.', 'case_id');
            }
            if ($remarksInput === '') {
                return $fail('Mandatory Reason/Remarks is required to unlock an attendance day.', 'remarks');
            }

            $case = GenericCase::find($caseId);
            if (!$case) {
                return $fail('Selected Case File does not exist.', 'case_id');
            }

            if ($dayCarbon->isWeekend()) {
                return $fail("Day {$day} is a weekend. Weekends are never locked, so there is nothing to unlock.", 'day');
            }

            if ($dayCarbon->greaterThan(Carbon::today())) {
                return $fail("Day {$day} is in the future. Future attendance cannot be marked, so it cannot be unlocked.", 'day');
            }
        } elseif (!empty($caseId)) {
            $case = GenericCase::find($caseId);
        }

        $att = HrAttendance::where('att_emp_id', $empId)
            ->whereDate('att_startdt', $monthDate->format('Y-m-d'))
            ->first();

        if (!$att) {
            $this->attendanceService->makeAttendanceSheet($monthStr);
            $att = HrAttendance::where('att_emp_id', $empId)
                ->whereDate('att_startdt', $monthDate->format('Y-m-d'))
                ->firstOrFail();
        }

        if ($status === 'unlocked' && $this->attendanceService->isDeclaredHoliday($dayCarbon->toDateString(), (int) ($att->att_unt_id ?? 0))) {
            return $fail("Day {$day} is a declared holiday, so there is nothing to unlock.", 'day');
        }

        $user = Auth::user();
        $username = $user->acc_name ?? $user->acc_username ?? 'HR';
        $accId = (int) ($user->acc_id ?? 0);
        $now = Carbon::now();

        if ($status === 'unlocked') {
            $expiresAt = HrAttendanceUnlock::nextRelockMoment($now);

            HrAttendanceUnlock::where('aul_att_id', $att->att_id)
                ->where('aul_day', $day)
                ->update(['aul_is_active' => false]);

            HrAttendanceUnlock::create([
                'aul_att_id'       => $att->att_id,
                'aul_emp_id'       => $empId,
                'aul_date'         => $dayCarbon->format('Y-m-d'),
                'aul_day'          => $day,
                'aul_status'       => 'unlocked',
                'aul_case_id'      => $case->gcs_id,
                'aul_case_file_no' => $case->gcs_file_no,
                'aul_remarks'      => $remarksInput,
                'aul_acc_id'       => $accId,
                'aul_username'     => $username,
                'aul_is_active'    => true,
                'aul_unlocked_at'  => $now,
                'aul_expires_at'   => $expiresAt,
            ]);

            $message = "Day {$day} is UNLOCKED under Case File {$case->gcs_file_no}. It relocks automatically on "
                . $expiresAt->format('d-M-Y') . ' at 5:00 PM.';
            $unlockedByStr = "{$username} on " . $now->format('d-M-Y H:i');
            $caseFileNoStr = $case->gcs_file_no;
            $caseIdVal = $case->gcs_id;
            $expiresStr = $expiresAt->format('d-M-Y H:i');
        } else {
            HrAttendanceUnlock::where('aul_att_id', $att->att_id)
                ->where('aul_day', $day)
                ->where('aul_is_active', true)
                ->update([
                    'aul_is_active'   => false,
                    'aul_status'      => 'locked',
                    'aul_relocked_at' => $now,
                ]);

            $existing = DB::table('hr.attendanceremarks')
                ->where('atr_att_id', $att->att_id)
                ->where('atr_attday', $day)
                ->value('atr_remarks');
            if ($existing && str_contains($existing, '[FINANCE_UNLOCKED]')) {
                DB::table('hr.attendanceremarks')
                    ->where('atr_att_id', $att->att_id)
                    ->where('atr_attday', $day)
                    ->update(['atr_remarks' => trim(str_replace('[FINANCE_UNLOCKED]', '[FINANCE_RELOCKED]', $existing))]);
            }

            $message = "Day {$day} has been LOCKED successfully.";
            $unlockedByStr = null;
            $caseFileNoStr = null;
            $caseIdVal = null;
            $expiresStr = null;
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success'      => true,
                'message'      => $message,
                'day'          => $day,
                'status'       => $status,
                'is_unlocked'  => ($status === 'unlocked'),
                'is_locked'    => $this->attendanceService->isCellLocked($att->fresh(), $day),
                'case_file_no' => $caseFileNoStr,
                'case_id'      => $caseIdVal,
                'unlocked_by'  => $unlockedByStr,
                'expires_at'   => $expiresStr,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Unlock a date range for many employees at once, under one case file and
     * one set of remarks. Weekends, declared holidays and future dates are
     * skipped automatically.
     */
    public function bulkUnlock(Request $request): RedirectResponse
    {
        $this->authorizeHr();

        $validated = $request->validate([
            'start_date' => 'required|date',
            'end_date'   => 'required|date',
            'case_id'    => 'required|integer',
            'remarks'    => 'required|string|max:1000',
            'emp_ids'    => 'nullable|array',
            'emp_ids.*'  => 'string',
            'select_all' => 'nullable|boolean',
        ]);

        $start = Carbon::parse($validated['start_date'])->startOfDay();
        $end = Carbon::parse($validated['end_date'])->startOfDay();
        $today = Carbon::today();

        if ($end->lessThan($start)) {
            return back()->withInput()->withErrors(['end_date' => 'The end date cannot be before the start date.']);
        }

        if ($start->diffInDays($end) + 1 > self::MAX_RANGE_DAYS) {
            return back()->withInput()->withErrors([
                'end_date' => 'The date range cannot be longer than ' . self::MAX_RANGE_DAYS . ' days.',
            ]);
        }

        if ($start->greaterThan($today)) {
            return back()->withInput()->withErrors([
                'start_date' => 'Future attendance cannot be marked, so a future range cannot be unlocked.',
            ]);
        }

        $case = GenericCase::find($validated['case_id']);
        if (!$case) {
            return back()->withInput()->withErrors(['case_id' => 'Selected Case File does not exist.']);
        }

        // Which employees?
        if (!empty($validated['select_all'])) {
            $empIds = $this->employeeQuery(
                trim((string) $request->get('term', '')),
                $request->get('unit_id', 'all'),
                $request->get('status', 'Current')
            )->pluck('hr.emps.emp_id')->all();
        } else {
            $empIds = array_values(array_unique($validated['emp_ids'] ?? []));
        }

        if (empty($empIds)) {
            return back()->withInput()->withErrors(['emp_ids' => 'Select at least one employee to unlock.']);
        }

        $employees = DB::table('hr.emps')
            ->whereIn('emp_id', $empIds)
            ->get(['emp_id', 'emp_name', 'emp_unt_id'])
            ->keyBy('emp_id');

        $user = Auth::user();
        $username = $user->acc_name ?? $user->acc_username ?? 'HR';
        $accId = (int) ($user->acc_id ?? 0);
        $now = Carbon::now();
        $expiresAt = HrAttendanceUnlock::nextRelockMoment($now);
        $remarks = trim($validated['remarks']);

        // Working dates in range: no weekends, nothing in the future.
        $dates = [];
        for ($cur = $start->copy(); $cur->lessThanOrEqualTo($end); $cur->addDay()) {
            if ($cur->isWeekend() || $cur->greaterThan($today)) {
                continue;
            }
            $dates[] = $cur->copy();
        }

        if (empty($dates)) {
            return back()->withInput()->withErrors([
                'start_date' => 'That range contains no working days (weekends and future dates are skipped).',
            ]);
        }

        // Make sure every month in range has a sheet.
        $months = [];
        foreach ($dates as $d) {
            $months[$d->format('Y-m')] = true;
        }

        $unlocked = 0;
        $skippedHoliday = 0;
        $skippedNoSheet = 0;

        DB::transaction(function () use (
            $dates, $employees, $months, $case, $remarks, $username, $accId, $now, $expiresAt,
            &$unlocked, &$skippedHoliday, &$skippedNoSheet
        ) {
            // Sheets, keyed "empId|Y-m".
            $sheets = [];
            foreach (array_keys($months) as $monthStr) {
                $monthStart = Carbon::parse($monthStr . '-01')->toDateString();
                $rows = HrAttendance::whereIn('att_emp_id', $employees->keys()->all())
                    ->whereDate('att_startdt', $monthStart)
                    ->get();

                if ($rows->count() < $employees->count()) {
                    $this->attendanceService->makeAttendanceSheet($monthStr);
                    $rows = HrAttendance::whereIn('att_emp_id', $employees->keys()->all())
                        ->whereDate('att_startdt', $monthStart)
                        ->get();
                }

                foreach ($rows as $row) {
                    $sheets[$row->att_emp_id . '|' . $monthStr] = $row;
                }
            }

            foreach ($employees as $empId => $emp) {
                foreach ($dates as $date) {
                    $monthStr = $date->format('Y-m');
                    $day = (int) $date->format('j');

                    if ($this->attendanceService->isDeclaredHoliday($date->toDateString(), (int) $emp->emp_unt_id)) {
                        $skippedHoliday++;
                        continue;
                    }

                    $att = $sheets[$empId . '|' . $monthStr] ?? null;
                    if (!$att) {
                        $skippedNoSheet++;
                        continue;
                    }

                    HrAttendanceUnlock::where('aul_att_id', $att->att_id)
                        ->where('aul_day', $day)
                        ->update(['aul_is_active' => false]);

                    HrAttendanceUnlock::create([
                        'aul_att_id'       => $att->att_id,
                        'aul_emp_id'       => (string) $empId,
                        'aul_date'         => $date->toDateString(),
                        'aul_day'          => $day,
                        'aul_status'       => 'unlocked',
                        'aul_case_id'      => $case->gcs_id,
                        'aul_case_file_no' => $case->gcs_file_no,
                        'aul_remarks'      => $remarks,
                        'aul_acc_id'       => $accId,
                        'aul_username'     => $username,
                        'aul_is_active'    => true,
                        'aul_unlocked_at'  => $now,
                        'aul_expires_at'   => $expiresAt,
                    ]);

                    $unlocked++;
                }
            }
        });

        $parts = [
            $unlocked . ' attendance day(s) unlocked for ' . $employees->count() . ' employee(s) under Case File '
                . $case->gcs_file_no . '.',
            'They relock automatically on ' . $expiresAt->format('d-M-Y') . ' at 5:00 PM.',
        ];
        if ($skippedHoliday > 0) {
            $parts[] = $skippedHoliday . ' declared holiday(s) skipped.';
        }
        if ($skippedNoSheet > 0) {
            $parts[] = $skippedNoSheet . ' day(s) skipped (no attendance sheet).';
        }

        return redirect()
            ->route('hr.attendance.unlock_list', $request->only(['term', 'unit_id', 'status']))
            ->with('success', implode(' ', $parts));
    }

    /**
     * Relock an active unlock straight from the hub listing.
     */
    public function relockUnlock(Request $request, int $unlockId): RedirectResponse
    {
        $this->authorizeHr();

        HrAttendanceUnlock::where('aul_id', $unlockId)
            ->where('aul_is_active', true)
            ->update([
                'aul_is_active'   => false,
                'aul_status'      => 'locked',
                'aul_relocked_at' => now(),
            ]);

        return back()->with('success', 'The attendance day has been locked again.');
    }

    // ------------------------------------------------------------------
    // Holidays
    // ------------------------------------------------------------------

    /**
     * Holiday calendar manager.
     */
    public function holidays(Request $request): View
    {
        $this->authorizeHr();

        $year = (int) $request->get('year', Carbon::now()->year);

        $holidays = DB::table('hr.attendance_holidays as h')
            ->leftJoin('cen.units as u', 'u.unt_id', '=', 'h.ahl_unt_id')
            ->whereYear('h.ahl_date', $year)
            ->orderBy('h.ahl_date', 'desc')
            ->get([
                'h.ahl_id', 'h.ahl_date', 'h.ahl_unt_id', 'h.ahl_title', 'h.ahl_remarks',
                'h.ahl_username', 'h.ahl_is_active', 'h.created_at', 'u.unt_name',
            ]);

        $divisions = DB::table('cen.units')->orderBy('unt_name')->get();

        $years = range(Carbon::now()->year + 1, Carbon::now()->year - 5);

        return view('hr.attendance.holidays', compact('holidays', 'divisions', 'year', 'years'));
    }

    /**
     * Declare a date (or range) as an official holiday.
     */
    public function storeHoliday(Request $request): RedirectResponse
    {
        $this->authorizeHr();

        $validated = $request->validate([
            'start_date' => 'required|date',
            'end_date'   => 'required|date',
            'title'      => 'required|string|max:200',
            'remarks'    => 'nullable|string|max:1000',
            'unit_id'    => 'nullable',
        ]);

        $rawUnit = $validated['unit_id'] ?? 'all';
        $unitId = ($rawUnit === 'all' || $rawUnit === null || $rawUnit === '') ? null : (int) $rawUnit;

        $user = Auth::user();

        $result = $this->attendanceService->declareHoliday(
            $validated['start_date'],
            $validated['end_date'],
            $unitId,
            trim($validated['title']),
            $validated['remarks'] ?? null,
            (int) ($user->acc_id ?? 0),
            $user->acc_name ?? $user->acc_username ?? 'HR'
        );

        $parts = [];
        $new = count($result['dates']) - $result['existing'];
        $parts[] = $new . ' day(s) marked as holiday "' . trim($validated['title']) . '".';
        $parts[] = $result['cells'] . ' attendance sheet row(s) updated.';
        if ($result['weekends'] > 0) {
            $parts[] = $result['weekends'] . ' weekend day(s) skipped (already non-working).';
        }
        if ($result['existing'] > 0) {
            $parts[] = $result['existing'] . ' day(s) were already declared.';
        }

        return redirect()
            ->route('hr.attendance.holidays', ['year' => Carbon::parse($validated['start_date'])->year])
            ->with('success', implode(' ', $parts));
    }

    /**
     * Withdraw a declared holiday.
     */
    public function destroyHoliday(Request $request, int $holidayId): RedirectResponse
    {
        $this->authorizeHr();

        $result = $this->attendanceService->withdrawHoliday($holidayId);

        return back()->with('success', sprintf(
            'Holiday on %s withdrawn. %d attendance sheet row(s) cleared.',
            Carbon::parse($result['date'])->format('d-M-Y'),
            $result['cells']
        ));
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Base employee query shared by the listing and "select all matching".
     */
    protected function employeeQuery(string $term, $unitId, string $status)
    {
        $query = DB::table('hr.emps')
            ->leftJoin('cen.units', 'hr.emps.emp_unt_id', '=', 'cen.units.unt_id')
            ->select(
                'hr.emps.emp_id',
                'hr.emps.emp_name',
                'hr.emps.emp_rank',
                'hr.emps.emp_status',
                'hr.emps.emp_joindt',
                'cen.units.unt_name',
                'cen.units.unt_namesh'
            );

        if ($status === 'Current') {
            $query->whereRaw('LOWER(hr.emps.emp_status) IN (?, ?)', ['active', 'current']);
        } elseif ($status === 'Previous') {
            $query->whereRaw('LOWER(hr.emps.emp_status) NOT IN (?, ?)', ['active', 'current']);
        }

        if ($unitId !== 'all' && !empty($unitId)) {
            $query->where('hr.emps.emp_unt_id', (int) $unitId);
        }

        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('hr.emps.emp_name', 'ilike', "%{$term}%")
                  ->orWhere('hr.emps.emp_id', 'ilike', "%{$term}%")
                  ->orWhere('hr.emps.emp_rank', 'ilike', "%{$term}%");
            });
        }

        return $query;
    }

    /**
     * Approved case files first, everything else after.
     */
    protected function caseFileLists(): array
    {
        $caseFiles = GenericCase::orderBy('gcs_id', 'desc')
            ->get(['gcs_id', 'gcs_file_no', 'gcs_title', 'gcs_status', 'gcs_category']);

        return [
            $caseFiles->filter(fn ($c) => strtolower(trim((string) $c->gcs_status)) === 'approved'),
            $caseFiles->filter(fn ($c) => strtolower(trim((string) $c->gcs_status)) !== 'approved'),
        ];
    }
}
