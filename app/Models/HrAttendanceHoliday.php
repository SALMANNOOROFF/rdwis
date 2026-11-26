<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A declared non-working day for the attendance sheet (Eid, national holiday ...).
 *
 * Saturdays and Sundays are implicit weekends and are never stored here.
 * A NULL ahl_unt_id means the holiday applies to every division.
 */
class HrAttendanceHoliday extends Model
{
    protected $table = 'hr.attendance_holidays';
    protected $primaryKey = 'ahl_id';
    public $timestamps = true;

    protected $fillable = [
        'ahl_date',
        'ahl_unt_id',
        'ahl_title',
        'ahl_remarks',
        'ahl_acc_id',
        'ahl_username',
        'ahl_is_active',
    ];

    protected $casts = [
        'ahl_date'      => 'date',
        'ahl_unt_id'    => 'integer',
        'ahl_acc_id'    => 'integer',
        'ahl_is_active' => 'boolean',
    ];

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'ahl_unt_id', 'unt_id');
    }

    public function scopeActive($query)
    {
        return $query->where('ahl_is_active', true);
    }
}
