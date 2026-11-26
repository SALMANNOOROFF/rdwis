<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HrAttendanceUnlock extends Model
{
    protected $table = 'hr.attendance_unlocks';
    protected $primaryKey = 'aul_id';
    public $timestamps = true;

    protected $fillable = [
        'aul_att_id',
        'aul_emp_id',
        'aul_date',
        'aul_day',
        'aul_status',
        'aul_case_id',
        'aul_case_file_no',
        'aul_remarks',
        'aul_acc_id',
        'aul_username',
        'aul_is_active',
        'aul_unlocked_at',
        'aul_expires_at',
        'aul_relocked_at',
    ];

    protected $casts = [
        'aul_att_id'      => 'integer',
        'aul_day'         => 'integer',
        'aul_case_id'     => 'integer',
        'aul_acc_id'      => 'integer',
        'aul_is_active'   => 'boolean',
        'aul_date'        => 'date',
        'aul_unlocked_at' => 'datetime',
        'aul_expires_at'  => 'datetime',
        'aul_relocked_at' => 'datetime',
    ];

    /**
     * Unlocks that are still in force right now.
     *
     * An unlock stops counting the moment it passes its 17:00 expiry, even if
     * the nightly relock command has not run yet, so attendance can never stay
     * open past the end of the working day.
     */
    public function scopeEffective($query)
    {
        return $query->where('aul_is_active', true)
            ->where(function ($q) {
                $q->whereNull('aul_expires_at')
                  ->orWhere('aul_expires_at', '>', now());
            });
    }

    /**
     * The moment an unlock granted now should close again: today at 17:00, or
     * tomorrow at 17:00 when 17:00 has already gone by (otherwise an evening
     * unlock would be dead on arrival).
     */
    public static function nextRelockMoment(?\Carbon\Carbon $from = null): \Carbon\Carbon
    {
        $from = $from ? $from->copy() : \Carbon\Carbon::now();
        $boundary = $from->copy()->setTime(17, 0, 0);
        if ($from->greaterThanOrEqualTo($boundary)) {
            $boundary->addDay();
        }

        return $boundary;
    }

    public function isEffective(): bool
    {
        if (!$this->aul_is_active) {
            return false;
        }

        return $this->aul_expires_at === null || $this->aul_expires_at->isFuture();
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(HrAttendance::class, 'aul_att_id', 'att_id');
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(GenericCase::class, 'aul_case_id', 'gcs_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CenAccount::class, 'aul_acc_id', 'acc_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(HrEmp::class, 'aul_emp_id', 'emp_id');
    }
}

