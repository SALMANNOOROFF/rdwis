<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fills the gaps that make salary generation stall on "Salary Head Not Set", and
 * reports rows where the stored effective head disagrees with the head actually
 * selected on the employee's monthly contract plans.
 *
 * fin.empeffheads rows are created with a NULL head on purpose (HR sets it later),
 * but nothing ever backfilled them from the plan head that was in fact chosen, so
 * terminal clearance for those employees had no head to charge.
 *
 * Idempotent - safe to run repeatedly. Use --dry-run to inspect first.
 */
class SalaryHeadBackfillCommand extends Command
{
    protected $signature = 'salary:backfill-heads
                            {--dry-run : Report what would change without writing}';

    protected $description = 'Backfill NULL salary heads in fin.empeffheads from each employee\'s latest contract-plan head, and report mismatches';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        // Latest plan head per employee, ignoring plan rows that carry no head.
        $latestPlanHead = DB::table('hr.contractplans as cpn')
            ->join('hr.contracts as ctr', 'ctr.ctr_id', '=', 'cpn.cpn_ctr_id')
            ->whereNotNull('cpn.cpn_hed_id')
            ->select('ctr.ctr_num as emp_id', 'cpn.cpn_hed_id', 'cpn.cpn_enddt')
            ->orderBy('ctr.ctr_num')
            ->orderByDesc('cpn.cpn_enddt')
            ->get()
            ->groupBy('emp_id')
            ->map(fn($rows) => (int) $rows->first()->cpn_hed_id);

        $rows = DB::table('fin.empeffheads')->get();

        $filled = 0;
        $skipped = 0;
        $mismatch = [];

        foreach ($rows as $row) {
            $empId = (string) $row->eeh_emp_id;
            $planHead = $latestPlanHead[$empId] ?? null;

            if (empty($row->eeh_emphed_id)) {
                if (!$planHead) {
                    $skipped++;
                    continue;
                }
                $this->line("  fill   {$empId}  -> {$planHead}");
                if (!$dry) {
                    DB::table('fin.empeffheads')
                        ->where('eeh_emp_id', $empId)
                        ->update(['eeh_emphed_id' => $planHead, 'eeh_dtg' => now()]);
                }
                $filled++;
                continue;
            }

            if ($planHead && (int) $row->eeh_emphed_id !== $planHead) {
                $mismatch[] = [$empId, (int) $row->eeh_emphed_id, $planHead];
            }
        }

        $this->newLine();
        $this->info(($dry ? '[dry-run] ' : '') . "Filled: {$filled}   No plan head available: {$skipped}   Mismatched: " . count($mismatch));

        if (!empty($mismatch)) {
            $this->newLine();
            $this->warn('Stored effective head differs from the latest contract-plan head.');
            $this->warn('Not changed automatically - the plan head now wins for project employees anyway,');
            $this->warn('but a central/CSRF employee here is being charged to the stored head. Review these:');
            $codes = DB::table('cen.heads')->pluck('hed_code', 'hed_id');
            $this->table(
                ['Employee', 'Stored head', 'Latest plan head'],
                array_map(fn($m) => [
                    $m[0],
                    $m[1] . ' (' . ($codes[$m[1]] ?? '?') . ')',
                    $m[2] . ' (' . ($codes[$m[2]] ?? '?') . ')',
                ], $mismatch)
            );
        }

        return self::SUCCESS;
    }
}
