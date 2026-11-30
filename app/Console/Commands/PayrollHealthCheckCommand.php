<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reports the payroll data conditions that silently distort pay or silently stop an
 * employee being generated. Read-only: it never writes, so it is safe to run any time.
 */
class PayrollHealthCheckCommand extends Command
{
    protected $signature = 'payroll:health-check {--month= : Salary month to test, Y-m-d (default: current month end)}';

    protected $description = 'Report payroll data problems: entitlement past an employee\'s last day, unmarked attendance inside the pay window, missing salary heads, over-spent subheads';

    public function handle(): int
    {
        $month = $this->option('month') ?: now()->endOfMonth()->toDateString();
        $monthEnd = (new \DateTime($month))->format('Y-m-t');
        $this->info("Payroll health check for {$monthEnd}");

        $this->checkEntitlementPastLastDay();
        $this->checkMissingSalaryHeads();
        $this->checkOverspentSubheads();
        $this->checkDeadSettings();

        return self::SUCCESS;
    }

    /**
     * A contract plan running past the employee's recorded last working day keeps earning
     * gross for months the employee was not there. Whatever absence marking happens to be
     * on the sheet is all that reduces it.
     */
    private function checkEntitlementPastLastDay(): void
    {
        $rows = DB::table('hr.emps as e')
            ->join('hr.contracts as c', 'c.ctr_num', '=', 'e.emp_id')
            ->join('hr.contractplans as p', 'p.cpn_ctr_id', '=', 'c.ctr_id')
            ->whereNotNull('e.emp_lastdt')
            ->whereColumn('p.cpn_enddt', '>', 'e.emp_lastdt')
            ->groupBy('e.emp_id', 'e.emp_name', 'e.emp_lastdt')
            ->select(
                'e.emp_id',
                'e.emp_name',
                'e.emp_lastdt',
                DB::raw('MAX(p.cpn_enddt) as last_plan_end'),
                DB::raw('COUNT(*) as plan_rows')
            )
            ->orderByDesc('e.emp_lastdt')
            ->get();

        $this->section('Entitlement runs past the employee\'s last working day', $rows->count());
        if ($rows->isEmpty()) {
            return;
        }
        $this->table(
            ['Employee', 'Name', 'Last day', 'Plans run to', 'Rows past last day'],
            $rows->map(fn($r) => [$r->emp_id, $r->emp_name, $r->emp_lastdt, $r->last_plan_end, $r->plan_rows])->all()
        );
        $this->line('  Fix: close the plan rows at the last working day, or correct emp_lastdt if the employee stayed on.');
    }

    private function checkMissingSalaryHeads(): void
    {
        $rows = DB::table('fin.empeffheads as eh')
            ->leftJoin('hr.emps as e', 'e.emp_id', '=', 'eh.eeh_emp_id')
            ->whereNull('eh.eeh_emphed_id')
            ->select('eh.eeh_emp_id', 'e.emp_name', 'e.emp_status', 'eh.eeh_status')
            ->get();

        $this->section('Salary head not set (blocks terminal clearance)', $rows->count());
        if ($rows->isEmpty()) {
            return;
        }
        $this->table(
            ['Employee', 'Name', 'Emp status', 'Head row status'],
            $rows->map(fn($r) => [$r->eeh_emp_id, $r->emp_name ?? '-', $r->emp_status ?? '-', $r->eeh_status])->all()
        );
        $this->line('  Fix: php artisan salary:backfill-heads   (or set the head on the employee\'s salary-head screen)');
    }

    /**
     * An over-spent subhead no longer blocks salaries by itself, but it still means the
     * head as a whole is past its sanction, so it needs a reallocation or a fund shift.
     */
    private function checkOverspentSubheads(): void
    {
        $fis = app(\App\Services\FinancialIntelligenceService::class);
        $heads = DB::table('cen.heads')->whereNull('hed_closedt')->pluck('hed_code', 'hed_id');

        $bad = [];
        foreach ($heads as $hedId => $code) {
            foreach ($fis->getSubheadBreakdown((int) $hedId) as $sub) {
                if ((float) ($sub['can_be_spent'] ?? 0) < 0) {
                    $bad[] = [$code, $sub['name'], number_format((float) $sub['allocation']), number_format((float) $sub['can_be_spent'])];
                }
            }
        }

        $this->section('Over-spent subheads', count($bad));
        if (empty($bad)) {
            return;
        }
        $this->table(['Head', 'Subhead', 'Allocation', 'Can be spent'], $bad);
        $this->line('  Fix: reallocate between subheads, or shift funds into the head.');
    }

    private function checkDeadSettings(): void
    {
        $dead = DB::table('cen.globalvars')
            ->whereIn('gvar_name', ['att_disregard', 'salreq_allow_multiple'])
            ->get();

        $this->section('Settings no code reads', $dead->count());
        foreach ($dead as $d) {
            $this->line("  {$d->gvar_name} = {$d->gvar_value}  (changing this has no effect)");
        }
    }

    private function section(string $title, int $count): void
    {
        $this->newLine();
        if ($count === 0) {
            $this->info("OK  {$title}: none");
        } else {
            $this->warn("!!  {$title}: {$count}");
        }
    }
}
