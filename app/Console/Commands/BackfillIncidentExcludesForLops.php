<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BackfillIncidentExcludesForLops extends Command
{
    protected $signature = 'dompis:backfill-incident-excludes-for-lops
        {--apply : Hapus record exclude yang incident-nya sudah memiliki LOP}';

    protected $description = 'Menghapus alasan exclude yang sudah tidak berlaku karena incident telah memiliki LOP';

    public function handle(): int
    {
        $hasArchivedIncident = Schema::hasColumn('qe_lops', 'deleted_incident');
        $this->line('Kolom deleted_incident: '.($hasArchivedIncident ? 'tersedia' : 'tidak tersedia'));

        $candidateIds = fn () => $this->candidateQuery($hasArchivedIncident);
        $count = (clone $candidateIds())->count();
        $this->line("Record exclude yang cocok dengan LOP: {$count}");

        if (! $this->option('apply')) {
            $this->info('DRY RUN — tidak ada data yang diubah. Gunakan --apply untuk menghapus record tersebut.');

            return self::SUCCESS;
        }

        $deleted = DB::transaction(function () use ($candidateIds): int {
            $ids = (clone $candidateIds())->lockForUpdate()->pluck('incident_excludes.id');

            return DB::table('incident_excludes')->whereIn('id', $ids)->delete();
        });

        $remaining = (clone $candidateIds())->count();
        $this->info("Backfill selesai: {$deleted} record exclude dihapus.");
        $this->line("Record yang masih cocok: {$remaining}");

        return $remaining === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function candidateQuery(bool $hasArchivedIncident)
    {
        return DB::table('incident_excludes')
            ->whereExists(function ($query) use ($hasArchivedIncident): void {
                $query->selectRaw('1')
                    ->from('qe_lops')
                    ->whereRaw('UPPER(TRIM(qe_lops.incident)) = UPPER(TRIM(incident_excludes.incident))');

                if ($hasArchivedIncident) {
                    $query->orWhereRaw('UPPER(TRIM(qe_lops.deleted_incident)) = UPPER(TRIM(incident_excludes.incident))');
                }
            });
    }
}
