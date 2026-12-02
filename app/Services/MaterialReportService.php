<?php

namespace App\Services;

use App\Enums\LopSegment;
use App\Enums\ProgramType;
use App\Enums\UserRole;
use App\Models\DesignatorPackagePrice;
use App\Models\Package;
use App\Models\QeMaterialReservationItem;
use App\Models\User;
use App\Support\LocationScope;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Sumber data tunggal untuk Laporan BOQ Actual & Sisa Material.
 *
 * Basisnya sama: item reservasi material yang reservasinya sudah `submitted`
 * (teknisi selesai rekap qty aktual di Step 5). Perbedaan kedua report cuma di
 * kolom yang ditonjolkan -> ditangani `columns()` / `flatten()`.
 *
 * Halaman per-LOP memuat item setelah paginasi; rekap dan grand total memakai
 * agregasi SQL. CASE menjaga perilaku null/zero dan sisa konsisten lintas driver.
 * DTO dan kolom export tetap sama untuk layar, CSV, dan XLSX.
 */
class MaterialReportService
{
    use LocationScope;

    private const STATUSES = ['waiting_approval', 'completed'];

    /**
     * @return array{
     *   q: ?string, program: ?string, segment: ?string, status: array<int,string>,
     *   package: ?int, date_from: ?string, date_to: ?string, view: string,
     *   region: string, branch: string, lop_id: ?int
     * }
     */
    public function normalizeFilters(Request $request): array
    {
        $status = (array) $request->input('status', []);
        $status = array_values(array_intersect(
            array_map('strval', $status),
            self::STATUSES,
        ));

        $package = (int) $request->input('package');
        if ($package <= 0 || ! Package::query()->whereKey($package)->exists()) {
            $package = null;
        }

        $view = $request->string('view')->value();
        $view = in_array($view, ['per_lop', 'rekap'], true) ? $view : 'per_lop';

        $lopId = $request->integer('lop_id');
        if ($lopId <= 0) {
            $lopId = null;
        }

        return [
            'q' => $request->string('q')->trim()->value() ?: null,
            'program' => ProgramType::tryFrom((string) $request->string('program'))?->value,
            'segment' => LopSegment::tryFrom((string) $request->string('segment'))?->value,
            'status' => $status,
            'package' => $package,
            'date_from' => $this->parseDate($request->string('date_from')->value()),
            'date_to' => $this->parseDate($request->string('date_to')->value()),
            'view' => $view,
            'region' => '',
            'branch' => '',
            'lop_id' => $lopId,
        ];
    }

    /**
     * Semua baris item (satu row per reservation item) yang lolos filter + scope,
     * sudah difold ke DTO datar. Tanpa paginasi.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function lines(array $filters, User $user): Collection
    {
        $priced = $filters['package'] !== null;
        $items = $this->baseQuery($filters, $user)->get();
        $priceMap = $this->priceMap($filters['package'], $items->pluck('designator_id')->unique()->all());

        return $items
            ->map(fn ($item) => $this->foldLine($item, $priceMap, $priced))
            ->values();
    }

    /**
     * Payload mode "Rincian per LOP".
     *
     * @return array<string, mixed>
     */
    public function perLop(array $filters, User $user, ?int $perPage = 20): array
    {
        $priced = $filters['package'] !== null;
        if ($perPage !== null) {
            $groups = $this->baseQuery($filters, $user)->withoutEagerLoads()->toBase()
                ->select(['l.id_qe_lops as lop_id', 'l.nama_lop'])
                ->groupBy('l.id_qe_lops', 'l.nama_lop')->orderBy('l.nama_lop')->orderBy('l.id_qe_lops')
                ->paginate($perPage)->withQueryString();
            $items = $this->baseQuery($filters, $user)->whereIn('l.id_qe_lops', $groups->getCollection()->pluck('lop_id'))->get();
            $prices = $this->priceMap($filters['package'], $items->pluck('designator_id')->unique()->all());
            $lines = $items->map(fn ($item) => $this->foldLine($item, $prices, $priced));
            $groups->setCollection($this->groupLines($lines, $priced));

            return [
                'mode' => 'per_lop', 'priced' => $priced,
                'package' => $priced ? Package::find($filters['package']) : null,
                'filters' => $filters, 'groups' => $groups,
                'grand' => $this->aggregateTotals($filters, $user),
            ];
        }
        $lines = $this->lines($filters, $user);
        $grouped = $this->groupLines($lines, $priced);

        $grand = $this->sumRows($lines, $priced) + [
            'lop_count' => $grouped->count(),
            'designator_count' => $lines->pluck('designator_id')->unique()->count(),
        ];

        return [
            'mode' => 'per_lop', 'priced' => $priced,
            'package' => $priced ? Package::find($filters['package']) : null,
            'filters' => $filters, 'groups' => $grouped->all(), 'grand' => $grand,
        ];
    }

    private function groupLines(Collection $lines, bool $priced): Collection
    {
        return $lines->groupBy('lop_id')->map(function (Collection $g) use ($priced) {
            $first = $g->first();

            return [
                'lop' => [
                    'id' => $first['lop_id'],
                    'name' => $first['lop_name'],
                    'incident' => $first['lop_incident'],
                    'branch' => $first['lop_branch'],
                    'program' => $first['lop_program'],
                    'segment' => $first['lop_segment'],
                    'status' => $first['lop_status'],
                    'status_raw' => $first['lop_status_raw'],
                ],
                'lines' => $g->values()->all(),
                'subtotal' => $this->sumRows($g, $priced),
            ];
        })->sortBy('lop.name')->values();
    }

    /**
     * Payload mode "Rekap per Designator".
     *
     * @return array<string, mixed>
     */
    public function rekap(array $filters, User $user, ?int $perPage = 50): array
    {
        $priced = $filters['package'] !== null;
        $query = $this->aggregateQuery($filters, $user)
            ->leftJoin('designators as report_designators', 'report_designators.id_designator', '=', 'qe_material_reservation_items.designator_id');
        $price = $priced ? 'report_prices.price' : 'NULL';
        $sisa = $this->sisaSql();
        $query->select(['qe_material_reservation_items.designator_id', 'report_designators.code', 'report_designators.item_name', 'report_designators.unit'])
            ->selectRaw("{$price} as price, SUM(qty) as qty, COALESCE(SUM(qty_actual), 0) as qty_actual, COALESCE(SUM({$sisa}), 0) as sisa")
            ->selectRaw("COALESCE(SUM(qty_actual * {$price}), 0) as total_actual, COALESCE(SUM(({$sisa}) * {$price}), 0) as nilai_sisa")
            ->selectRaw('COUNT(DISTINCT l.id_qe_lops) as lop_count')
            ->groupBy('qe_material_reservation_items.designator_id', 'report_designators.code', 'report_designators.item_name', 'report_designators.unit');
        if ($priced) {
            $query->groupBy('report_prices.price');
        }
        $query->orderBy('report_designators.code')->orderBy('qe_material_reservation_items.designator_id');
        $rows = $perPage === null ? $query->get() : $query->paginate($perPage)->withQueryString();
        $present = fn ($row): array => [
            'designator_id' => (int) $row->designator_id, 'designator_code' => $row->code ?? '—',
            'designator_name' => $row->item_name, 'unit' => $row->unit,
            'qty' => (float) $row->qty, 'qty_actual' => (float) $row->qty_actual, 'sisa' => (float) $row->sisa,
            'price' => $row->price === null ? null : (float) $row->price,
            'total_actual' => $priced ? (float) $row->total_actual : null,
            'nilai_sisa' => $priced ? (float) $row->nilai_sisa : null,
            'price_missing' => $priced && $row->price === null, 'lop_count' => (int) $row->lop_count,
        ];
        if ($rows instanceof LengthAwarePaginator) {
            $rows->setCollection($rows->getCollection()->map($present));
        } else {
            $rows = $rows->map($present)->all();
        }

        return [
            'mode' => 'rekap',
            'priced' => $priced,
            'package' => $priced ? Package::find($filters['package']) : null,
            'filters' => $filters,
            'rows' => $rows,
            'grand' => $this->aggregateTotals($filters, $user),
        ];
    }

    /**
     * Kolom (key => label) terurut untuk kombinasi report + mode + priced.
     *
     * @return array<string, string>
     */
    public function columns(string $report, string $mode, bool $priced): array
    {
        if ($mode === 'rekap') {
            $cols = [
                'designator_code' => 'Designator',
                'designator_name' => 'Uraian',
                'unit' => 'Satuan',
                'qty' => 'Total Qty Plan',
                'qty_actual' => 'Total Qty Actual',
                'sisa' => 'Total Sisa',
            ];
            if ($priced) {
                $cols['price'] = 'Harga KHS';
                $cols[$report === 'boq' ? 'total_actual' : 'nilai_sisa'] = $report === 'boq' ? 'Total Actual' : 'Total Nilai Sisa';
            }
            $cols['lop_count'] = 'Jml LOP';

            return $cols;
        }

        // per_lop
        $cols = [
            'lop' => 'LOP',
            'incident' => 'Incident',
            'branch' => 'Branch',
            'designator_code' => 'Designator',
            'designator_name' => 'Uraian',
            'unit' => 'Satuan',
            'qty' => 'Qty Plan',
            'qty_actual' => 'Qty Actual',
        ];
        if ($report === 'sisa') {
            $cols['sisa'] = 'Sisa';
        }
        if ($priced) {
            $cols['price'] = 'Harga KHS';
            $cols[$report === 'boq' ? 'total_actual' : 'nilai_sisa'] = $report === 'boq' ? 'Total Actual' : 'Nilai Sisa';
            $cols['keterangan'] = 'Keterangan';
        }

        return $cols;
    }

    /**
     * Daftar baris datar (item + subtotal + grand total) untuk CSV & Export xlsx.
     * Angka tetap float mentah supaya rumus SUM di Excel jalan.
     *
     * @return array<int, array<string, mixed>>
     */
    public function flatten(array $payload, string $report, string $mode): array
    {
        return iterator_to_array($this->flattenRows($payload, $report, $mode), false);
    }

    /** @return Generator<int, array<string, mixed>> */
    public function flattenRows(array $payload, string $report, string $mode): Generator
    {
        $priced = $payload['priced'];

        if ($mode === 'rekap') {
            $rows = $this->asCollection($payload['rows']);
            foreach ($rows as $r) {
                yield $this->rekapRow($r, $report, $priced);
            }
            yield $this->rekapTotalRow($payload['grand'], $report, $priced);

            return;
        }

        $groups = $this->asCollection($payload['groups']);
        foreach ($groups as $group) {
            foreach ($group['lines'] as $line) {
                yield $this->perLopRow($group, $line, $report, $priced);
            }
            yield $this->perLopSubtotalRow($group, $report, $priced);
        }
        if ($groups->isNotEmpty()) {
            yield $this->perLopGrandRow($payload['grand'], $report, $priced);
        }
    }

    // ---------------------------------------------------------------------
    // internals
    // ---------------------------------------------------------------------

    private function baseQuery(array $filters, User $user): Builder
    {
        $query = QeMaterialReservationItem::query()
            ->select('qe_material_reservation_items.*')
            ->join('qe_material_reservations as r', 'r.id_reservation', '=', 'qe_material_reservation_items.reservation_id')
            ->join('qe_lops as l', 'l.id_qe_lops', '=', 'r.qe_lop_id')
            ->whereNull('r.deleted_at')
            ->whereNull('l.deleted_at')
            ->where('r.status', 'submitted')
            ->when($filters['lop_id'] ?? null, fn ($q, $v) => $q->where('l.id_qe_lops', $v))
            ->when($filters['program'], fn ($q, $v) => $q->where('l.program_type', $v))
            ->when($filters['segment'], function ($q, $v) {
                // segment kini JSON array; pakai JSON_CONTAINS untuk MySQL, fallback LIKE untuk SQLite/tests
                $driver = $q->getModel()->getConnection()->getDriverName();
                if ($driver === 'mysql') {
                    $q->whereRaw('JSON_CONTAINS(l.segment, JSON_QUOTE(?))', [$v]);
                } else {
                    $q->where(fn ($segments) => $segments->where('l.segment', 'like', '%"'.$v.'"%')
                        ->orWhere('l.segment', 'like', '%'.$v.'%'));
                }
            })
            ->when($filters['status'], fn ($q, $v) => $q->whereIn('l.status_lop', $v))
            ->when($filters['q'], fn ($q, $v) => $q->where(fn ($w) => $w
                ->where('l.nama_lop', 'like', "%{$v}%")
                ->orWhere('l.incident', 'like', "%{$v}%")
                ->orWhere('l.sto', 'like', "%{$v}%")))
            ->when($filters['date_from'], fn ($q, $v) => $q->where('r.submitted_at', '>=', $v.' 00:00:00'))
            ->when($filters['date_to'], fn ($q, $v) => $q->where('r.submitted_at', '<', CarbonImmutable::parse($v)->addDay()->format('Y-m-d 00:00:00')))
            ->with(['designator' => fn ($q) => $q->withTrashed(), 'reservation.lop']);

        $this->scopeForUser($query, $user, 'l.branch', [UserRole::SUPER_ADMIN, UserRole::MANAGER]);
        $this->applyLocationFilter($query, $filters['region'], $filters['branch'], 'l.branch');

        return $query;
    }

    /** @return array<int, float> designator_id => price */
    private function priceMap(?int $packageId, ?array $designatorIds = null): array
    {
        if ($packageId === null) {
            return [];
        }

        return DesignatorPackagePrice::query()
            ->where('package_id', $packageId)
            ->when($designatorIds !== null, fn ($query) => $query->whereIn('designator_id', $designatorIds))
            ->pluck('price', 'designator_id')
            ->map(fn ($p) => (float) $p)
            ->all();
    }

    private function aggregateQuery(array $filters, User $user): \Illuminate\Database\Query\Builder
    {
        $query = $this->baseQuery($filters, $user)->withoutEagerLoads()->toBase()->reorder();
        if ($filters['package'] !== null) {
            $query->leftJoin('designator_package_prices as report_prices', fn ($join) => $join
                ->on('report_prices.designator_id', '=', 'qe_material_reservation_items.designator_id')
                ->where('report_prices.package_id', $filters['package'])->whereNull('report_prices.deleted_at'));
        }

        return $query;
    }

    private function sisaSql(): string
    {
        return 'CASE WHEN qty_actual IS NULL THEN NULL WHEN qty > qty_actual THEN qty - qty_actual ELSE 0 END';
    }

    private function aggregateTotals(array $filters, User $user): array
    {
        $priced = $filters['package'] !== null;
        $price = $priced ? 'report_prices.price' : 'NULL';
        $sisa = $this->sisaSql();
        $missing = $priced ? 'COUNT(DISTINCT CASE WHEN report_prices.price IS NULL THEN qe_material_reservation_items.designator_id END)' : '0';
        $row = $this->aggregateQuery($filters, $user)->select([])
            ->selectRaw("SUM(qty) as qty, SUM(qty_actual) as qty_actual, SUM({$sisa}) as sisa")
            ->selectRaw("SUM(qty_actual * {$price}) as total_actual, SUM(({$sisa}) * {$price}) as nilai_sisa")
            ->selectRaw("{$missing} as price_missing_count, COUNT(*) as line_count")
            ->selectRaw("SUM(CASE WHEN qty_actual IS NULL THEN 1 ELSE 0 END) as not_recapped_count, SUM(CASE WHEN ({$sisa}) > 0 THEN 1 ELSE 0 END) as sisa_items_count")
            ->selectRaw('COUNT(DISTINCT l.id_qe_lops) as lop_count, COUNT(DISTINCT qe_material_reservation_items.designator_id) as designator_count')->first();

        return [
            'qty' => (float) $row->qty, 'qty_actual' => (float) $row->qty_actual, 'sisa' => (float) $row->sisa,
            'total_actual' => $priced ? (float) $row->total_actual : null, 'nilai_sisa' => $priced ? (float) $row->nilai_sisa : null,
            'price_missing_count' => (int) $row->price_missing_count, 'line_count' => (int) $row->line_count,
            'not_recapped_count' => (int) $row->not_recapped_count, 'sisa_items_count' => (int) $row->sisa_items_count,
            'lop_count' => (int) $row->lop_count, 'designator_count' => (int) $row->designator_count,
        ];
    }

    /**
     * @param  array<int, float>  $priceMap
     * @return array<string, mixed>
     */
    private function foldLine(QeMaterialReservationItem $item, array $priceMap, bool $priced): array
    {
        $lop = $item->reservation->lop;
        $qty = (float) $item->qty;
        $qtyActual = $item->qty_actual === null ? null : (float) $item->qty_actual;
        $sisa = $item->sisa();
        $price = $priceMap[$item->designator_id] ?? null;

        return [
            'lop_id' => $lop->id_qe_lops,
            'lop_name' => $lop->nama_lop,
            'lop_incident' => $lop->incident,
            'lop_branch' => $lop->branch,
            'lop_program' => $lop->program_type?->label(),
            'lop_segment' => $lop->segmentLabel(),
            'lop_status' => $lop->status_lop?->label(),
            'lop_status_raw' => $lop->status_lop?->value,
            'designator_id' => $item->designator_id,
            'designator_code' => $item->designator?->code ?? '—',
            'designator_name' => $item->designator?->item_name,
            'unit' => $item->designator?->unit,
            'qty' => $qty,
            'qty_actual' => $qtyActual,
            'sisa' => $sisa,
            'price' => $price,
            'total_actual' => ($qtyActual !== null && $price !== null) ? $qtyActual * $price : null,
            'nilai_sisa' => ($sisa !== null && $price !== null) ? $sisa * $price : null,
            'price_missing' => $priced && $price === null,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function sumRows(Collection $rows, bool $priced): array
    {
        return [
            'qty' => (float) $rows->sum('qty'),
            'qty_actual' => (float) $rows->sum(fn ($r) => $r['qty_actual'] ?? 0),
            'sisa' => (float) $rows->sum(fn ($r) => $r['sisa'] ?? 0),
            'total_actual' => $priced ? (float) $rows->sum(fn ($r) => $r['total_actual'] ?? 0) : null,
            'nilai_sisa' => $priced ? (float) $rows->sum(fn ($r) => $r['nilai_sisa'] ?? 0) : null,
            'price_missing_count' => $rows->where('price_missing', true)->pluck('designator_id')->unique()->count(),
            'line_count' => $rows->count(),
            'not_recapped_count' => $rows->whereNull('qty_actual')->count(),
            'sisa_items_count' => $rows->filter(fn ($r) => ($r['sisa'] ?? 0) > 0)->count(),
        ];
    }

    /** @return Collection<int, mixed> */
    private function asCollection($groupsOrRows): Collection
    {
        if ($groupsOrRows instanceof LengthAwarePaginator) {
            return collect($groupsOrRows->items());
        }

        return collect($groupsOrRows);
    }

    private function parseDate(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    // ---- flat row builders (shared by CSV + xlsx) ----

    /** @return array<string, mixed> */
    private function rekapRow(array $r, string $report, bool $priced): array
    {
        $row = [
            'designator_code' => $r['designator_code'],
            'designator_name' => $r['designator_name'],
            'unit' => $r['unit'],
            'qty' => $r['qty'],
            'qty_actual' => $r['qty_actual'],
            'sisa' => $r['sisa'],
            'lop_count' => $r['lop_count'],
        ];

        if ($priced) {
            $row['price'] = $r['price_missing'] ? '' : $r['price'];
            $key = $report === 'boq' ? 'total_actual' : 'nilai_sisa';
            $row[$key] = $r['price_missing'] ? '' : $r[$key];
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function rekapTotalRow(array $grand, string $report, bool $priced): array
    {
        $row = [
            'designator_code' => 'TOTAL',
            'designator_name' => '',
            'unit' => '',
            'qty' => $grand['qty'],
            'qty_actual' => $grand['qty_actual'],
            'sisa' => $grand['sisa'],
            'lop_count' => $grand['lop_count'],
        ];

        if ($priced) {
            $row['price'] = '';
            $row[$report === 'boq' ? 'total_actual' : 'nilai_sisa'] = $report === 'boq' ? $grand['total_actual'] : $grand['nilai_sisa'];
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function perLopRow(array $group, array $line, string $report, bool $priced): array
    {
        $row = [
            'lop' => $group['lop']['name'],
            'incident' => $group['lop']['incident'],
            'branch' => $group['lop']['branch'],
            'designator_code' => $line['designator_code'],
            'designator_name' => $line['designator_name'],
            'unit' => $line['unit'],
            'qty' => $line['qty'],
            'qty_actual' => $line['qty_actual'],
        ];

        if ($report === 'sisa') {
            $row['sisa'] = $line['sisa'];
        }

        if ($priced) {
            $row['price'] = $line['price_missing'] ? '' : $line['price'];
            $key = $report === 'boq' ? 'total_actual' : 'nilai_sisa';
            $row[$key] = $line['price_missing'] ? '' : $line[$key];
            $row['keterangan'] = $line['price_missing'] ? 'harga belum diset' : '';
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function perLopSubtotalRow(array $group, string $report, bool $priced): array
    {
        $sub = $group['subtotal'];

        $row = [
            'lop' => 'Subtotal — '.$group['lop']['name'],
            'incident' => '',
            'branch' => '',
            'designator_code' => '',
            'designator_name' => '',
            'unit' => '',
            'qty' => $sub['qty'],
            'qty_actual' => $sub['qty_actual'],
        ];

        if ($report === 'sisa') {
            $row['sisa'] = $sub['sisa'];
        }

        if ($priced) {
            $row['price'] = '';
            $row[$report === 'boq' ? 'total_actual' : 'nilai_sisa'] = $report === 'boq' ? $sub['total_actual'] : $sub['nilai_sisa'];
            $row['keterangan'] = $sub['price_missing_count'] > 0 ? $sub['price_missing_count'].' designator belum ada harga' : '';
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function perLopGrandRow(array $grand, string $report, bool $priced): array
    {
        $row = [
            'lop' => 'TOTAL KESELURUHAN',
            'incident' => '',
            'branch' => '',
            'designator_code' => '',
            'designator_name' => '',
            'unit' => '',
            'qty' => $grand['qty'],
            'qty_actual' => $grand['qty_actual'],
        ];

        if ($report === 'sisa') {
            $row['sisa'] = $grand['sisa'];
        }

        if ($priced) {
            $row['price'] = '';
            $row[$report === 'boq' ? 'total_actual' : 'nilai_sisa'] = $report === 'boq' ? $grand['total_actual'] : $grand['nilai_sisa'];
            $row['keterangan'] = '';
        }

        return $row;
    }
}
