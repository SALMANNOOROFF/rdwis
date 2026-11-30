<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The date a case list should show depends on which tab you are looking at.
 *
 *   Pending Action — when the case REACHED me (the move that put it in my tray)
 *   Open           — when I SENT it on to the next person
 *   Close          — when the LAST action on it happened
 *
 * Every module keeps that history in its own trail table under its own column
 * names, so this service normalises them and hands back the three moments per
 * case. The list views then just pick the one that belongs to their tab.
 *
 * Usage from a controller:
 *
 *     $stageDates = app(CaseStageDateService::class)
 *         ->for('purchase', $pending->merge($open)->merge($closed)->pluck('pcs_id'));
 *
 * and in the view:
 *
 *     {{ $stageDates->received($case->pcs_id, $case->pcs_date)?->format('d M, Y') }}
 */
class CaseStageDateService
{
    /**
     * Trail table layout per module.
     *
     * actor_match tells us how the trail identifies a person:
     *   'acc_id'   -> the column holds cen.accounts.acc_id
     *   'acc_name' -> the column holds the display name (hr.ctrcaseremarks has
     *                 no account id at all, only the name that was typed in)
     */
    protected const SOURCES = [
        'purchase' => [
            'table'       => 'pur.purdecisions',
            'case'        => 'pdec_pcs_id',
            'actor'       => 'pdec_acc_id',
            'at'          => 'created_at',
            'actor_match' => 'acc_id',
        ],
        'fund_shift' => [
            'table'       => 'fin.fund_shift_decisions',
            'case'        => 'fsd_fsh_id',
            'actor'       => 'fsd_acc_id',
            'at'          => 'fsd_dtg',
            'actor_match' => 'acc_id',
        ],
        'salary_case' => [
            'table'       => 'fin.sal_order_case_decisions',
            'case'        => 'scd_soc_id',
            'actor'       => 'scd_acc_id',
            'at'          => 'scd_dtg',
            'actor_match' => 'acc_id',
        ],
        'contract_case' => [
            'table'       => 'hr.ctrcaseremarks',
            'case'        => 'crr_ctc_id',
            'actor'       => 'crr_username',
            'at'          => 'crr_dtg',
            'actor_match' => 'acc_name',
        ],
        'generic_case' => [
            'table'       => 'gen.case_movements',
            'case'        => 'gcm_case_id',
            'actor'       => 'gcm_actor_id',
            'at'          => 'gcm_dtg',
            'actor_match' => 'acc_id',
            'to_holder'   => 'gcm_to_holder_id',
        ],
    ];

    /**
     * Build the lookup for one module and a set of case ids.
     *
     * @param  string  $module  a key of self::SOURCES
     * @param  iterable  $caseIds
     * @param  mixed  $user  defaults to the logged-in account
     */
    public function for(string $module, $caseIds, $user = null): CaseStageDates
    {
        $cfg = self::SOURCES[$module] ?? null;
        $ids = collect($caseIds)->filter(fn ($i) => $i !== null && $i !== '')->unique()->values();

        if (!$cfg || $ids->isEmpty()) {
            return new CaseStageDates([]);
        }

        $user = $user ?: Auth::user();

        // Who am I, in the terms this trail uses?
        $me = $cfg['actor_match'] === 'acc_name'
            ? strtolower(trim((string) ($user->acc_name ?? '')))
            : (string) (int) ($user->acc_id ?? 0);

        $select = [
            $cfg['case'] . ' as case_id',
            $cfg['actor'] . ' as actor',
            $cfg['at'] . ' as at',
        ];
        if (!empty($cfg['to_holder'])) {
            $select[] = $cfg['to_holder'] . ' as to_holder';
        }

        try {
            $rows = DB::table($cfg['table'])
                ->whereIn($cfg['case'], $ids->all())
                ->whereNotNull($cfg['at'])
                ->orderBy($cfg['at'])
                ->get($select);
        } catch (\Throwable) {
            // A module whose trail table is not deployed yet simply has no
            // stage dates; the views fall back to the case's own date.
            return new CaseStageDates([]);
        }

        $out = [];

        foreach ($rows as $r) {
            $caseId = (string) $r->case_id;
            $at = Carbon::parse($r->at);

            $actor = $cfg['actor_match'] === 'acc_name'
                ? strtolower(trim((string) $r->actor))
                : (string) (int) $r->actor;

            $slot = $out[$caseId] ?? [
                'received_at' => null,
                'sent_at'     => null,
                'closed_at'   => null,
            ];

            // Rows arrive oldest first, so the last write of each wins.

            // Last action of all: what closed the case.
            $slot['closed_at'] = $at;

            // My own last action: when I passed it on.
            if ($me !== '' && $me !== '0' && $actor === $me) {
                $slot['sent_at'] = $at;
            }

            // What delivered the case to where it is now. The latest move is
            // that delivery; where the trail names the receiving holder, only
            // count a move that actually handed it to me.
            if (!empty($cfg['to_holder'])) {
                if ($me !== '' && $me !== '0' && (string) (int) $r->to_holder === $me) {
                    $slot['received_at'] = $at;
                }
            } else {
                $slot['received_at'] = $at;
            }

            $out[$caseId] = $slot;
        }

        // With a to_holder column a case may have no move addressed to me (I am
        // only watching it). Fall back to the last move, which is still the
        // moment it reached its current holder.
        foreach ($out as $caseId => $slot) {
            if ($slot['received_at'] === null) {
                $out[$caseId]['received_at'] = $slot['closed_at'];
            }
        }

        return new CaseStageDates($out);
    }
}
