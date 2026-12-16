<?php

namespace App\Services;

use App\Models\QeLop;
use App\Models\ServiceArea;
use App\Models\User;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class DataLopService
{
    public function __construct(
        private readonly LopVisibilityService $visibility,
        private readonly LopBoqValueService $boqValues,
    ) {}

    public function filters(array $input): array
    {
        return [
            'search' => trim((string) ($input['q'] ?? '')),
            'status' => trim((string) ($input['status'] ?? '')),
            'program' => trim((string) ($input['program'] ?? '')),
            'branch' => trim((string) ($input['branch'] ?? '')),
            'service_area_name' => trim((string) ($input['service_area_name'] ?? '')),
            'sto_filter' => (array) ($input['sto_filter'] ?? []),
            'date_from' => trim((string) ($input['date_from'] ?? '')),
            'date_to' => trim((string) ($input['date_to'] ?? '')),
        ];
    }

    public function query(User $user, array $filters): Builder
    {
        $query = $this->visibility->apply(QeLop::query(), $user);
        if ($filters['search'] !== '') {
            $search = '%'.$filters['search'].'%';
            $query->where(fn (Builder $q) => $q->where('incident', 'like', $search)
                ->orWhere('nama_lop', 'like', $search)->orWhere('sto', 'like', $search));
        }
        if (! empty($filters['sto_filter'])) {
            $query->whereIn('sto', $filters['sto_filter']);
        }
        if ($filters['service_area_name'] !== '') {
            $serviceAreas = ServiceArea::query()
                ->where('name', $filters['service_area_name'])
                ->get(['id_service_area', 'workzone']);

            $query->where(function (Builder $location) use ($serviceAreas) {
                $location->whereIn('service_area_id', $serviceAreas->pluck('id_service_area'));
                if ($serviceAreas->isNotEmpty()) {
                    $location->orWhere(fn (Builder $legacy) => $legacy
                        ->whereNull('service_area_id')
                        ->whereIn('sto', $serviceAreas->pluck('workzone')));
                }
            });
        }
        foreach (['status' => 'status_lop', 'program' => 'program_type', 'branch' => 'branch'] as $filter => $column) {
            if ($filters[$filter] !== '') {
                $query->where($column, $filters[$filter]);
            }
        }
        if ($filters['date_from'] !== '') {
            $query->where('reported_date', '>=', $filters['date_from']);
        }
        if ($filters['date_to'] !== '') {
            $query->where('reported_date', '<=', $filters['date_to']);
        }

        return $query;
    }

    public function rows(User $user, array $filters): Generator
    {
        return $this->rowsFromQuery($this->query($user, $filters));
    }

    /** @return Generator<int, array<int, mixed>> */
    public function rowsFromQuery(Builder $query): Generator
    {
        $query->with([
            'creator:id_user,name',
            'serviceArea:id_service_area,workzone',
            'branchRef:id_branch,name',
            'boq:id_boq,qe_lop_id,item_count',
            'materialReservation' => fn ($query) => $query->select(['id_reservation', 'qe_lop_id'])->withCount('items'),
        ]);
        foreach ($query->lazyByIdDesc(250)->chunk(250) as $batch) {
            $lops = new EloquentCollection($batch->all());
            $boqSummaries = $this->boqValues->summarizeMany($lops);

            foreach ($lops as $lop) {
                $count = $lop->boq ? (int) $lop->boq->item_count : (int) ($lop->materialReservation?->items_count ?? 0);
                $boq = $lop->boq ? 'BOQ Plan' : ($count > 0 ? 'Reservasi Teknisi' : 'Belum ada');
                $hasBoqValueSource = $lop->boq !== null || $count > 0;
                $boqValue = $hasBoqValueSource ? ($boqSummaries->get($lop->getKey())['grand_total'] ?? null) : null;

                yield [
                    $lop->ihld_id, $lop->incident,
                    $lop->reported_date ? Date::dateTimeToExcel(Carbon::parse($lop->reported_date)) : null,
                    $lop->nama_lop,
                    $lop->serviceArea?->workzone ?: $lop->sto,
                    $lop->branchRef?->name ?: $lop->branch,
                    $lop->area, $lop->program_type->label(), $lop->segmentLabel(),
                    $lop->budget_type?->value, $lop->status_lop->label(), $lop->status_aiss,
                    $boq, $count, $boqValue, $lop->job_description, $lop->creator?->name,
                    $lop->created_at ? Date::dateTimeToExcel($lop->created_at->copy()->timezone('Asia/Jakarta')) : null,
                ];
            }
        }
    }
}
