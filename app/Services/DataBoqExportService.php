<?php

namespace App\Services;

use App\Models\QeLop;
use App\Models\User;
use Generator;
use Illuminate\Database\Eloquent\Builder;

class DataBoqExportService
{
    public function __construct(
        private readonly LopVisibilityService $visibility,
        private readonly LopBoqProjectionService $projection,
        private readonly IncidentReportedDateService $reportedDates,
    ) {}

    /**
     * Baris export mengikuti filter tanggal laporan yang sama dengan daftar BOQ,
     * dibaca dari kolom lokal qe_lops.reported_date. Rentang kosong berarti
     * tanpa filter, dan tetap diterapkan walau disaring pencarian.
     */
    public function rows(User $user, string $dateFrom = '', string $dateTo = ''): Generator
    {
        $query = QeLop::query()
            ->where(fn (Builder $query) => $query->whereHas('boq')->orWhereHas('materialReservation.items'))
            ->with([
                'package',
                'boq.package',
                'boq.items.designator.type',
                'materialReservation.items.designator.type',
                'branchRef.regionRef',
                'serviceArea.region',
                'serviceArea.branch.regionRef',
            ]);
        $this->visibility->apply($query, $user);
        $this->reportedDates->applyRange($query, $dateFrom, $dateTo);

        $lastId = 0;
        do {
            $lops = (clone $query)->where('id_qe_lops', '>', $lastId)->orderBy('id_qe_lops')->limit(100)->get();
            // Materialize only this chunk while its prepared prices are active.
            // Returning a generator from the callback would execute after the
            // prepared-price context has already been released.
            $rows = $this->projection->withPreparedPrices($lops, function () use ($lops): array {
                $rows = [];
                foreach ($lops as $lop) {
                    foreach ($this->projection->masterDataLines($lop) as $line) {
                        // Urutan kolom harus tetap selaras dengan DataBoqExport::headings().
                        $rows[] = [
                            $lop->ihld_id,
                            $lop->incident,
                            $lop->reported_date,
                            $lop->nama_lop,
                            $line['designator_code'],
                            $line['designator_name'],
                            $line['type'],
                            $line['qty'],
                            $line['qty_actual'],
                            $line['price'],
                            $line['total_actual'],
                        ];
                    }
                }

                return $rows;
            });
            yield from $rows;
            $lastId = $lops->last()?->getKey() ?? $lastId;
        } while ($lops->count() === 100);
    }
}
