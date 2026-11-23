<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Repair for the Ex System Division -> C3 merge (2026_11_11_000001).
 *
 * That migration re-pointed every head/project reference it knew about, but its
 * ID_REF_COLUMNS list did not include fin.transfers — the table that carries a
 * head's allocation ('FI' / Project Funding) and MTSS share ('FO' / MTSS Share).
 * The four merged projects (PKS, 25MMGUN, MESMA, FAT) therefore kept funding rows
 * pointing at their retired ids in the 450000..499999 block, and every screen that
 * reads them — the project Financial View, the finance reports and the dashboard —
 * reported their allocation, MTSS share and RDW share as zero.
 *
 * The merge migration has been corrected for environments that have not run it
 * yet. This migration repairs the databases where it already ran: it re-points
 * the orphaned rows using the id map the merge left behind, and re-stamps their
 * division columns onto C3. It is a no-op where there is nothing to repair.
 */
return new class extends Migration
{
    private const BK = 'merge_exsys_c3';

    private const SRC_LOWER = 450000;
    private const SRC_UPPER = 499999;
    private const DST_UNIT  = 200000;

    private const SNAPSHOT = self::BK . '.fin__transfers_repair';

    public function up(): void
    {
        $affected = DB::table('fin.transfers')
            ->whereBetween('trf_tohed', [self::SRC_LOWER, self::SRC_UPPER])
            ->orWhereBetween('trf_fromhed', [self::SRC_LOWER, self::SRC_UPPER])
            ->orWhereBetween('trf_fromunt', [self::SRC_LOWER, self::SRC_UPPER])
            ->orWhereBetween('trf_tount', [self::SRC_LOWER, self::SRC_UPPER])
            ->count();

        if ($affected === 0) {
            $this->say('fin.transfers holds no rows pointing at the retired division - nothing to repair.');

            return;
        }

        // There is something to repair, so an old id -> new id map is required.
        $map = $this->idMap();

        if ($map->isEmpty()) {
            throw new RuntimeException(
                "fin.transfers has {$affected} row(s) pointing into the retired "
                . self::SRC_LOWER . '..' . self::SRC_UPPER . ' block, but neither "'
                . self::BK . '".id_map nor prj.projects.prj_id_old can say where those '
                . 'ids went. Repair aborted - those projects would otherwise keep '
                . 'reporting a zero allocation.'
            );
        }

        DB::transaction(function () use ($map, $affected) {
            // Snapshot first so down() can put the rows back exactly as they were.
            DB::statement('CREATE SCHEMA IF NOT EXISTS ' . self::BK);
            DB::statement('DROP TABLE IF EXISTS ' . self::SNAPSHOT);
            DB::statement(
                'CREATE TABLE ' . self::SNAPSHOT . ' AS SELECT * FROM fin.transfers'
                . ' WHERE trf_tohed between ' . self::SRC_LOWER . ' and ' . self::SRC_UPPER
                . ' or trf_fromhed between ' . self::SRC_LOWER . ' and ' . self::SRC_UPPER
                . ' or trf_fromunt between ' . self::SRC_LOWER . ' and ' . self::SRC_UPPER
                . ' or trf_tount between ' . self::SRC_LOWER . ' and ' . self::SRC_UPPER
            );

            $report = ['rows snapshotted' => $affected];

            foreach (['trf_tohed', 'trf_fromhed'] as $column) {
                $moved = 0;
                foreach ($map as $row) {
                    $moved += DB::table('fin.transfers')
                        ->where($column, $row->old_id)
                        ->update([$column => $row->new_id]);
                }
                if ($moved > 0) {
                    $report["fin.transfers.{$column}"] = $moved;
                }
            }

            foreach (['trf_fromunt', 'trf_tount'] as $column) {
                $moved = DB::table('fin.transfers')
                    ->whereBetween($column, [self::SRC_LOWER, self::SRC_UPPER])
                    ->update([$column => self::DST_UNIT]);
                if ($moved > 0) {
                    $report["fin.transfers.{$column}"] = $moved;
                }
            }

            // Nothing may still point into the retired block.
            $leftOver = DB::table('fin.transfers')
                ->whereBetween('trf_tohed', [self::SRC_LOWER, self::SRC_UPPER])
                ->orWhereBetween('trf_fromhed', [self::SRC_LOWER, self::SRC_UPPER])
                ->count();

            if ($leftOver > 0) {
                throw new RuntimeException(
                    "fin.transfers still has {$leftOver} row(s) pointing at the retired division; repair aborted."
                );
            }

            foreach ($report as $what => $n) {
                $this->say("  {$what}: {$n}");
            }

            Log::info('Ex System -> C3 merge: fin.transfers re-pointed', $report);
        });
    }

    public function down(): void
    {
        if (! $this->tableExists(self::SNAPSHOT)) {
            $this->say('No repair snapshot to restore.');

            return;
        }

        DB::transaction(function () {
            DB::statement(
                'UPDATE fin.transfers t SET'
                . ' trf_tohed = b.trf_tohed,'
                . ' trf_fromhed = b.trf_fromhed,'
                . ' trf_fromunt = b.trf_fromunt,'
                . ' trf_tount = b.trf_tount'
                . ' FROM ' . self::SNAPSHOT . ' b WHERE t.trf_id = b.trf_id'
            );

            $this->say('fin.transfers restored from the repair snapshot.');
        });

        DB::statement('DROP TABLE IF EXISTS ' . self::SNAPSHOT);
    }

    /**
     * Old id -> new id for the merged projects.
     *
     * The merge migration leaves a map behind in its snapshot schema. That schema
     * can be dropped (its own down() does exactly that), so fall back to
     * prj.projects.prj_id_old, which the merge also stamped and which nothing in
     * the application writes. Both sources give the same four pairs.
     *
     * @return \Illuminate\Support\Collection<int, object{old_id: int, new_id: int}>
     */
    private function idMap()
    {
        if ($this->tableExists(self::BK . '.id_map')) {
            $map = DB::table(self::BK . '.id_map')
                ->orderBy('old_id')
                ->get(['old_id', 'new_id']);

            if ($map->isNotEmpty()) {
                return $map;
            }
        }

        return DB::table('prj.projects')
            ->whereBetween('prj_id_old', [self::SRC_LOWER, self::SRC_UPPER])
            ->orderBy('prj_id_old')
            ->get(['prj_id_old as old_id', 'prj_id as new_id']);
    }

    private function tableExists(string $qualified): bool
    {
        [$schema, $table] = explode('.', $qualified, 2);

        return DB::table('information_schema.tables')
            ->where('table_schema', $schema)
            ->where('table_name', $table)
            ->exists();
    }

    private function say(string $line): void
    {
        if (function_exists('app') && app()->runningInConsole()) {
            echo '  ' . $line . PHP_EOL;
        }
    }
};
