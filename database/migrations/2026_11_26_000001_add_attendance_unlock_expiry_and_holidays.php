<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance unlock auto-relock + official holiday calendar.
 *
 * 1. hr.attendance_unlocks.aul_expires_at
 *    Every unlock now carries an expiry moment (the 17:00 relock boundary).
 *    Reads treat an unlock past its expiry as locked again, so the day closes
 *    by itself even if the scheduler never runs.
 *
 * 2. hr.attendance_holidays
 *    Declared non-working days (Eid, national holidays ...). Saturdays and
 *    Sundays stay implicit weekends and are NOT stored here.
 *    ahl_unt_id NULL means the holiday applies to every division.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('hr.attendance_unlocks') && !Schema::hasColumn('hr.attendance_unlocks', 'aul_expires_at')) {
            Schema::table('hr.attendance_unlocks', function (Blueprint $table) {
                $table->timestampTz('aul_expires_at')->nullable()->after('aul_unlocked_at');
            });

            // Historic unlocks were permanent. Close the ones already granted so
            // the new 17:00 rule starts from a clean slate instead of leaving
            // months of attendance silently open.
            DB::table('hr.attendance_unlocks')
                ->where('aul_is_active', true)
                ->whereNull('aul_expires_at')
                ->update([
                    'aul_expires_at' => DB::raw("date_trunc('day', aul_unlocked_at) + interval '17 hours'"),
                ]);
        }

        if (!Schema::hasTable('hr.attendance_holidays')) {
            Schema::create('hr.attendance_holidays', function (Blueprint $table) {
                $table->bigIncrements('ahl_id');
                $table->date('ahl_date')->index();
                $table->integer('ahl_unt_id')->nullable()->index(); // NULL = all divisions
                $table->string('ahl_title', 200);
                $table->text('ahl_remarks')->nullable();
                $table->bigInteger('ahl_acc_id')->nullable();
                $table->string('ahl_username', 150)->nullable();
                $table->boolean('ahl_is_active')->default(true)->index();
                $table->timestampsTz();
            });

            // One live holiday per date per scope (NULL scope folded to 0).
            DB::statement("
                CREATE UNIQUE INDEX attendance_holidays_date_scope_uq
                ON hr.attendance_holidays (ahl_date, COALESCE(ahl_unt_id, 0))
                WHERE ahl_is_active
            ");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('hr.attendance_holidays')) {
            Schema::drop('hr.attendance_holidays');
        }

        if (Schema::hasTable('hr.attendance_unlocks') && Schema::hasColumn('hr.attendance_unlocks', 'aul_expires_at')) {
            Schema::table('hr.attendance_unlocks', function (Blueprint $table) {
                $table->dropColumn('aul_expires_at');
            });
        }
    }
};
