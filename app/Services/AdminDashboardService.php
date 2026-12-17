<?php

namespace App\Services;

use App\Enums\AdminScopeType;
use App\Enums\LopBudgetType;
use App\Enums\LopStatus;
use App\Enums\ProgramType;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\QeLop;
use App\Models\User;
use App\Support\DashboardMatrixMetrics;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class AdminDashboardService
{
    public function __construct(
        private readonly DashboardMonitoringService $monitoring,
        private readonly LopVisibilityService $visibility,
        private readonly DashboardProgramMatrixService $programMatrix,
        private readonly TicketCoverageService $ticketCoverage,
        private readonly LopBoqValueService $boqValues,
    ) {}

    public function dashboard(User $user, array $filters): array
    {
        $user->loadMissing('branch');

        $isSuperAdmin = $user->hasRole(UserRole::SUPER_ADMIN);
        $filterState = $this->normalizeFilters($isSuperAdmin, $filters);
        $query = $this->scopedLops($user);

        $this->applyFilters($query, $filterState);

        $aggregate = (clone $query)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN status_lop <> ? THEN 1 ELSE 0 END) as active', [LopStatus::COMPLETED->value])
            ->selectRaw('SUM(CASE WHEN status_lop = ? THEN 1 ELSE 0 END) as waiting_review', [LopStatus::WAITING_APPROVAL->value])
            ->selectRaw('SUM(CASE WHEN status_lop = ? THEN 1 ELSE 0 END) as completed', [LopStatus::COMPLETED->value])
            ->selectRaw('SUM(CASE WHEN status_lop = ? THEN 1 ELSE 0 END) as rejected', [LopStatus::REJECTED->value])
            ->selectRaw("SUM(CASE WHEN ihld_id IS NULL OR ihld_id = '' THEN 1 ELSE 0 END) as missing_ihld")
            ->first();
        $total = (int) ($aggregate?->total ?? 0);
        $missingIhld = (int) ($aggregate?->missing_ihld ?? 0);

        $stats = [
            'total' => $total,
            'active' => (int) ($aggregate?->active ?? 0),
            'waiting_review' => (int) ($aggregate?->waiting_review ?? 0),
            'completed' => (int) ($aggregate?->completed ?? 0),
            'completion_percentage' => $total > 0
                ? (int) round(((int) ($aggregate?->completed ?? 0) / $total) * 100)
                : 0,
            'rejected' => (int) ($aggregate?->rejected ?? 0),
            'missing_ihld' => $missingIhld,
            'ihld_completion_percentage' => $total > 0
                ? (int) round((($total - $missingIhld) / $total) * 100)
                : 0,
        ];

        $scope = $user->admin_scope_type ?? ($user->branch_id ? AdminScopeType::BRANCH : null);
        $isBranchAdmin = $user->hasRole(UserRole::ADMIN) && $scope === AdminScopeType::BRANCH;
        // Hitungan incident dimuat asinkron lewat dashboard.incident-coverage
        // supaya login/dashboard tidak menunggu scan tabel ticket eksternal.
        $matrixRegions = $isBranchAdmin
            ? []
            : $this->matrixRegions(clone $query, $user, $filterState);
        $programMatrix = $isSuperAdmin ? null : $this->programMatrix->build(clone $query, $user, $filterState);
        $serviceAreaStatusGroups = collect($programMatrix['groups'] ?? [])->map(function (array $group): array {
            $rows = collect($group['rows'])->map(function (array $row): array {
                $row['without_exclude'] = null;

                return $row;
            });
            $stoCount = $rows->filter(fn (array $row) => ! empty($row['filters']['service_area_id']))->count();
            $unmappedLopCount = $rows->filter(fn (array $row) => empty($row['filters']['service_area_id']))
                ->sum(fn (array $row) => $row['summary']['total']);

            return [
                ...$group,
                'rows' => $rows->all(),
                'count' => $stoCount,
                'unmapped_lops' => $unmappedLopCount,
                'without_exclude' => null,
            ];
        })->all();

        $dashboardTab = in_array($filters['tab'] ?? '', ['status', 'aiss', 'summary'], true) ? $filters['tab'] : 'status';
        $dashboardDate = $filters['date'] ?? now('Asia/Jakarta')->toDateString();
        $summaryData = $dashboardTab === 'summary'
            ? $this->monitoringSummary($user, [...$filterState, 'date' => $dashboardDate])
            : [];

        $pipelineStatuses = collect($this->pipelineColumnStatuses())->map(fn (LopStatus $status) => [
            'value' => $status->value,
            'label' => $status->label(),
        ])->values();
        $blmCloseStatuses = $pipelineStatuses
            ->reject(fn (array $status) => $status['value'] === LopStatus::COMPLETED->value)
            ->values();
        $closeStatus = $pipelineStatuses->firstWhere('value', LopStatus::COMPLETED->value);

        return [
            'isSuperAdmin' => $isSuperAdmin,
            'scopeLabel' => $isSuperAdmin ? 'Seluruh wilayah operasional' : $this->visibility->label($user),
            'scopeWarning' => ! $isSuperAdmin && $this->visibility->accessibleBranchIds($user)->isEmpty(),
            'stats' => $stats,
            'matrixRegions' => $matrixRegions,
            'incidentCountsAvailable' => true,
            'incidentCoverageEndpoint' => route('dashboard.incident-coverage', [], false),
            'isBranchAdmin' => $isBranchAdmin,
            'branchAdminId' => $isBranchAdmin ? $user->branch_id : null,
            'serviceAreaStatusGroups' => $serviceAreaStatusGroups,
            'programMatrix' => $programMatrix,
            'dashboardDate' => $dashboardDate,
            'dashboardTab' => $dashboardTab,
            ...$summaryData,
            'pipelineStatuses' => $pipelineStatuses,
            'blmCloseStatuses' => $blmCloseStatuses,
            'closeStatus' => $closeStatus,
            'filters' => $filterState,
            'regions' => Branch::query()->whereNotNull('region')->distinct()->orderBy('region')->pluck('region'),
            'branches' => Branch::query()->orderBy('region')->orderBy('name')->get(),
        ];
    }

    /**
     * Ringkasan status AISS dan RAB per jenis anggaran, per bulan reported_date
     * September–Desember pada tahun berjalan. Proyeksi BOQ dihitung bertahap agar tab ini tidak
     * membebani halaman Operational Overview sebelum diminta.
     *
     * @return array{year: int, budgetType: string, months: array<int, array{key: string, label: string}>, rows: array<int, array<string, mixed>>, totals: array<string, array{lops: int, rab: float}>, nokBranches: array<int, array<string, mixed>>, nokTotals: array<string, int>, nokRabTotal: float}
     */
    public function aissSummary(User $user, array $filters = []): array
    {
        $year = (int) now('Asia/Jakarta')->format('Y');
        $monthDefinitions = [
            sprintf('%04d-09', $year) => 'SEPT',
            sprintf('%04d-10', $year) => 'OKT',
            sprintf('%04d-11', $year) => 'NOV',
            sprintf('%04d-12', $year) => 'DES',
        ];
        $months = collect($monthDefinitions)->map(fn (string $label, string $key) => compact('key', 'label'))->values()->all();
        $rows = [];
        $totals = [];
        $nokBranches = [];
        $nokTotals = array_fill_keys(array_keys($monthDefinitions), 0);
        $nokRabTotal = 0.0;

        foreach ($monthDefinitions as $month => $label) {
            $totals[$month] = ['lops' => 0, 'rab' => 0.0];
        }

        $statusOrder = [
            'REVIEW MAINTENANCE RETURN', 'REVIEW RAM RETURN', 'PREPARING', 'INSTALL', 'FINISH',
            'REKONSILIASI', 'REVIEW HDQC RETURN', 'SUBMIT', 'APPROVED MAINTENANCE', 'DRM TIF',
            'IN PROGRESS', 'CLOSE', 'NOK',
        ];
        foreach ($statusOrder as $status) {
            $rows[$status] = ['label' => $status, 'months' => [], 'total_lops' => 0, 'total_rab' => 0.0];
            foreach ($monthDefinitions as $month => $label) {
                $rows[$status]['months'][$month] = ['lops' => 0, 'rab' => 0.0];
            }
        }

        $filterState = $this->normalizeFilters($user->hasRole(UserRole::SUPER_ADMIN), $filters);
        $budgetType = LopBudgetType::tryFrom((string) ($filters['budget_type'] ?? '')) ?? LopBudgetType::OPEX;
        $query = $this->scopedLops($user);
        $this->applyFilters($query, $filterState);
        $query->where('qe_lops.budget_type', $budgetType->value)
            ->whereBetween('qe_lops.reported_date', [sprintf('%04d-09-01', $year), sprintf('%04d-12-31', $year)])
            ->with(['branchRef']);

        $query->chunkById(100, function (EloquentCollection $lops) use (&$rows, &$totals, &$nokBranches, &$nokTotals, &$nokRabTotal, $monthDefinitions): void {
            $boqSummaries = $this->boqValues->summarizeMany($lops);

            foreach ($lops as $lop) {
                $month = substr((string) $lop->reported_date, 0, 7);
                if (! array_key_exists($month, $monthDefinitions)) {
                    continue;
                }

                $status = mb_strtoupper(trim((string) $lop->status_aiss));
                $status = $status === '' ? 'NOK' : $status;
                if (! array_key_exists($status, $rows)) {
                    $rows[$status] = ['label' => $status, 'months' => [], 'total_lops' => 0, 'total_rab' => 0.0];
                    foreach ($monthDefinitions as $key => $label) {
                        $rows[$status]['months'][$key] = ['lops' => 0, 'rab' => 0.0];
                    }
                }

                $rab = (float) ($boqSummaries->get($lop->getKey())['grand_total'] ?? 0);
                $rows[$status]['months'][$month]['lops']++;
                $rows[$status]['months'][$month]['rab'] += $rab;
                $rows[$status]['total_lops']++;
                $rows[$status]['total_rab'] += $rab;
                $totals[$month]['lops']++;
                $totals[$month]['rab'] += $rab;

                if ($status === 'NOK') {
                    $branch = trim((string) ($lop->branchRef?->name ?: $lop->branch)) ?: 'BRANCH BELUM TERDATA';
                    $branchKey = $lop->branch_id !== null
                        ? 'branch:'.$lop->branch_id
                        : 'legacy:'.mb_strtoupper($branch);
                    $nokBranches[$branchKey] ??= ['key' => $branchKey, 'label' => $branch, 'months' => array_fill_keys(array_keys($monthDefinitions), 0), 'total' => 0, 'rab' => 0.0];
                    $nokBranches[$branchKey]['months'][$month]++;
                    $nokBranches[$branchKey]['total']++;
                    $nokBranches[$branchKey]['rab'] += $rab;
                    $nokTotals[$month]++;
                    $nokRabTotal += $rab;
                }
            }
        }, 'qe_lops.id_qe_lops', 'id_qe_lops');

        $orderedRows = collect($rows)->sortBy(function (array $row, string $key) use ($statusOrder): array {
            $position = array_search($key, $statusOrder, true);

            if ($key === 'NOK') {
                return [2, 0, $row['label']];
            }

            return [$position === false ? 1 : 0, $position === false ? 0 : $position, $row['label']];
        })->values()->all();

        return [
            'year' => $year,
            'budgetType' => $budgetType->value,
            'months' => $months,
            'rows' => $orderedRows,
            'totals' => $totals,
            'nokBranches' => collect($nokBranches)->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
            'nokTotals' => $nokTotals,
            'nokRabTotal' => $nokRabTotal,
        ];
    }

    /** Query dasar bersama untuk daftar dan ekspor drill-down Status AISS. */
    public function aissLopQuery(User $user, array $filters): Builder
    {
        $filterState = $this->normalizeFilters($user->hasRole(UserRole::SUPER_ADMIN), $filters);
        $query = $this->scopedLops($user);
        $this->applyFilters($query, $filterState);

        $year = (int) now('Asia/Jakarta')->format('Y');
        $query->where('qe_lops.budget_type', $filters['budget_type'] ?? LopBudgetType::OPEX->value)
            ->whereBetween('qe_lops.reported_date', [sprintf('%04d-09-01', $year), sprintf('%04d-12-31', $year)]);

        $month = (string) ($filters['drilldown_month'] ?? '');
        if ($month !== '') {
            $query->whereBetween('qe_lops.reported_date', [
                $month.'-01',
                Carbon::createFromFormat('!Y-m', $month)->endOfMonth()->toDateString(),
            ]);
        }

        $status = (string) ($filters['aiss_status'] ?? '__ALL__');
        if ($status === 'NOK') {
            $query->where(fn (Builder $q) => $q
                ->whereNull('qe_lops.status_aiss')
                ->orWhereRaw("TRIM(COALESCE(qe_lops.status_aiss, '')) = ''")
                ->orWhereRaw("UPPER(TRIM(COALESCE(qe_lops.status_aiss, ''))) = 'NOK'"));
        } elseif ($status !== '__ALL__') {
            $query->whereRaw("UPPER(TRIM(COALESCE(qe_lops.status_aiss, ''))) = ?", [$status]);
        }

        $branchKey = (string) ($filters['branch_key'] ?? '');
        if (str_starts_with($branchKey, 'branch:') && ctype_digit(substr($branchKey, 7))) {
            $query->where('qe_lops.branch_id', (int) substr($branchKey, 7));
        } elseif (str_starts_with($branchKey, 'legacy:')) {
            $legacyBranch = mb_strtoupper(trim(substr($branchKey, 7)));
            $query->whereNull('qe_lops.branch_id')->where(function (Builder $branch) use ($legacyBranch): void {
                if ($legacyBranch === 'BRANCH BELUM TERDATA') {
                    $branch->whereNull('qe_lops.branch')->orWhere('qe_lops.branch', '');
                } else {
                    $branch->whereRaw("UPPER(TRIM(COALESCE(qe_lops.branch, ''))) = ?", [$legacyBranch]);
                }
            });
        }

        return $query;
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function aissLops(User $user, array $filters): LengthAwarePaginator
    {
        $lops = $this->aissLopQuery($user, $filters)
            ->with(['branchRef', 'serviceArea', 'boq:id_boq,qe_lop_id,item_count', 'materialReservation' => fn ($query) => $query->withCount('items')])
            ->orderBy('qe_lops.reported_date')
            ->orderBy('qe_lops.incident')
            ->paginate(15);
        $boqSummaries = $this->boqValues->summarizeMany($lops->getCollection());
        $items = $lops->getCollection()->map(function (QeLop $lop) use ($boqSummaries): array {
            $boqCount = $lop->boq?->item_count ?? $lop->materialReservation?->items_count ?? 0;
            $boqValueSource = $lop->boq !== null || $boqCount > 0;
            $status = mb_strtoupper(trim((string) $lop->status_aiss)) ?: 'NOK';

            return [
                'id' => $lop->getKey(),
                'ihld_id' => $lop->ihld_id,
                'incident' => $lop->incident,
                'reported_date' => $lop->reported_date ? Carbon::parse($lop->reported_date)->format('d/m/Y') : null,
                'nama_lop' => $lop->nama_lop,
                'branch' => $lop->locationBranchName(),
                'workzone' => $lop->locationServiceAreaName(),
                'status_aiss' => $status,
                'status_lop' => $lop->status_lop->label(),
                'budget_type' => $lop->budget_type?->value,
                'rab' => $boqValueSource ? (float) ($boqSummaries->get($lop->getKey())['grand_total'] ?? 0) : null,
                'detail_url' => route('lop.detail', $lop, false),
            ];
        });

        return $lops->setCollection($items);
    }

    /**
     * Hitungan incident yang belum memiliki LOP untuk widget dashboard.
     * Dipanggil asinkron dan di-cache agar scan tabel ticket eksternal tidak
     * memperlambat login/dashboard.
     *
     * @return array{available: bool, branch: array<int, int>, service_area: array<int, int>, checked_at: string}
     */
    public function incidentCoverage(User $user, array $filters = []): array
    {
        $dateFilters = array_intersect_key(
            $this->normalizeFilters($user->hasRole(UserRole::SUPER_ADMIN), $filters),
            array_flip(['period', 'month', 'date_from', 'date_to']),
        );
        $cacheKey = $this->incidentCoverageCacheKey($user, $dateFilters);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $counts = $this->ticketCoverage->withoutExcludeCountsByLocation($user, $dateFilters);
        $payload = [
            'available' => $counts !== null,
            'branch' => $counts['branch'] ?? [],
            'service_area' => $counts['service_area'] ?? [],
            'checked_at' => now()->toIso8601String(),
        ];

        // Kegagalan sumber tiket hanya di-cache sebentar agar bisa dicoba lagi.
        Cache::put($cacheKey, $payload, $counts === null ? now()->addMinute() : now()->addMinutes(5));

        return $payload;
    }

    private function incidentCoverageCacheKey(User $user, array $filters): string
    {
        $user->loadMissing('serviceAreas');
        $scope = implode('|', [
            $user->getKey(),
            $user->role_id ?? $user->role?->getKey(),
            $user->status,
            $user->admin_scope_type?->value ?? '',
            $user->area_id ?? '',
            $user->region_id ?? '',
            $user->branch_id ?? '',
            $user->service_area_id ?? '',
            $user->serviceAreas->pluck('id_service_area')->sort()->implode(','),
            $filters['period'] ?? 'all',
            $filters['month'] ?? '',
            $filters['date_from'] ?? '',
            $filters['date_to'] ?? '',
        ]);

        return 'dashboard:incident-coverage:v3:'.sha1($scope);
    }

    public function monitoringSummary(User $user, array $filters): array
    {
        $filterState = $this->normalizeFilters($user->hasRole(UserRole::SUPER_ADMIN), $filters);
        $query = $this->scopedLops($user);
        $this->applyFilters($query, $filterState);

        return [
            'monitoring' => $this->monitoring->summary(clone $query, $user, $filterState, $filters['date'] ?? null),
            'matrixScopeFilters' => array_filter($filterState, fn ($value) => $value !== '' && $value !== null),
        ];
    }

    /**
     * Daftar ringkas untuk drill-down angka pada matrix Dashboard.
     * Scope pengguna selalu diterapkan kembali di server; parameter dari UI
     * hanya mempersempit hasil dan tidak dapat memperluas akses Admin.
     */
    public function matrixLops(User $user, array $filters): array
    {
        $query = $this->scopedLops($user);
        $normalized = [
            ...$this->normalizeFilters($user->hasRole(UserRole::SUPER_ADMIN), $filters),
            'region' => trim((string) ($filters['region'] ?? '')),
            'branch' => trim((string) ($filters['branch'] ?? '')),
            'program' => ProgramType::tryFrom((string) ($filters['program'] ?? ''))?->value ?? '',
            'status' => LopStatus::tryFrom((string) ($filters['status'] ?? ''))?->value ?? '',
            'metric' => in_array(($filters['metric'] ?? ''), ['assigned', 'unassigned', 'in_review', 'complete', 'not_complete'], true)
                ? (string) $filters['metric']
                : '',
        ];

        $this->applyFilters($query, $normalized);
        $this->programMatrix->applyLocationFilters($query, $user, $filters);

        match ($normalized['metric']) {
            'assigned' => $query->where('status_lop', LopStatus::ASSIGNED),
            'unassigned' => $query->where('status_lop', LopStatus::DRAFT),
            'in_review' => $query->where('status_lop', LopStatus::WAITING_APPROVAL),
            'complete' => $query->where('status_lop', LopStatus::COMPLETED),
            'not_complete' => $query->where('status_lop', '!=', LopStatus::COMPLETED),
            default => null,
        };

        $total = (clone $query)->count();
        $rows = $query
            ->with(['activeAssignment.technician', 'branchRef', 'serviceArea'])
            ->latest('updated_at')
            ->limit(100)
            ->get()
            ->map(function (QeLop $lop): array {
                $status = $lop->status_lop instanceof LopStatus
                    ? $lop->status_lop
                    : LopStatus::from((string) $lop->status_lop);
                $program = $lop->program_type instanceof ProgramType
                    ? $lop->program_type
                    : ProgramType::from((string) $lop->program_type);

                return [
                    'incident' => $lop->incident,
                    'name' => $lop->nama_lop,
                    'branch' => $lop->locationBranchName(),
                    'service_area' => $lop->locationServiceAreaName(),
                    'program' => $program->label(),
                    'status' => $status->label(),
                    'status_key' => $status->value,
                    'technician' => $lop->activeAssignment?->technician?->name ?? 'Belum ditugaskan',
                    'updated_at' => $lop->updated_at?->format('d M Y · H:i'),
                    'detail_url' => route('lop.detail', $lop, false),
                ];
            })
            ->values();

        return ['total' => $total, 'data' => $rows];
    }

    /** Scope diterapkan sebelum filter drill-down monitoring dari browser. */
    public function monitoringLops(User $user, array $filters): array
    {
        $query = $this->scopedLops($user);
        $this->applyFilters($query, [
            ...$this->normalizeFilters($user->hasRole(UserRole::SUPER_ADMIN), $filters),
            'region' => (string) ($filters['region'] ?? ''),
            'branch' => (string) ($filters['branch'] ?? ''),
            'program' => ProgramType::tryFrom((string) ($filters['program'] ?? ''))?->value ?? '',
            'status' => LopStatus::tryFrom((string) ($filters['status'] ?? ''))?->value ?? '',
        ]);

        return $this->monitoring->branchLops($query, $filters);
    }

    public function monitoringActivities(User $user, int $lopId, array $filters): array
    {
        $query = $this->scopedLops($user)->whereKey($lopId);
        abort_unless((clone $query)->exists(), 404);

        return $this->monitoring->lopActivities($query, $filters);
    }

    private function scopedLops(User $user): Builder
    {
        $query = QeLop::query();

        if ($user->hasRole(UserRole::ADMIN)) {
            $this->visibility->apply($query, $user);
        }

        return $query;
    }

    private function matrixRegions(Builder $query, User $user, array $filters): array
    {
        $aggregates = (clone $query)
            ->leftJoin('branches as matrix_branches', 'matrix_branches.id_branch', '=', 'qe_lops.branch_id')
            ->select(['qe_lops.program_type', 'qe_lops.status_lop'])
            ->selectRaw("COALESCE(matrix_branches.name, NULLIF(qe_lops.branch, ''), 'BRANCH BELUM TERDATA') as matrix_branch")
            ->selectRaw('COUNT(qe_lops.id_qe_lops) as total_count')
            ->groupBy('matrix_branch', 'qe_lops.program_type', 'qe_lops.status_lop')
            ->get();

        $counts = [];
        foreach ($aggregates as $aggregate) {
            $branch = $aggregate->matrix_branch;
            $program = $aggregate->program_type instanceof ProgramType
                ? $aggregate->program_type->value
                : (string) $aggregate->program_type;
            $status = $aggregate->status_lop instanceof LopStatus
                ? $aggregate->status_lop->value
                : (string) $aggregate->status_lop;

            $counts[$branch][$program][$status] = [
                'total' => (int) $aggregate->total_count,
            ];
        }

        $branchQuery = Branch::query()->orderBy('region')->orderBy('name');
        if ($user->hasRole(UserRole::ADMIN)) {
            $branchQuery->whereIn('id_branch', $this->visibility->accessibleBranchIds($user));
        } else {
            if ($filters['region'] !== '') {
                $branchQuery->where('region', $filters['region']);
            }
            if ($filters['branch'] !== '') {
                $branchQuery->where('name', $filters['branch']);
            }
        }

        $branchRecords = $branchQuery->get()
            ->map(fn (Branch $branch) => [
                'id' => (int) $branch->id_branch,
                'name' => $branch->name,
                'region' => $branch->region ?: 'REGION BELUM TERDATA',
            ]);

        if ($user->hasRole(UserRole::SUPER_ADMIN) && $filters['region'] === '' && $filters['branch'] === '') {
            $knownBranches = $branchRecords->pluck('name');
            foreach (array_keys($counts) as $branchName) {
                if (! $knownBranches->contains($branchName)) {
                    $branchRecords->push(['id' => null, 'name' => $branchName, 'region' => 'REGION BELUM TERDATA']);
                }
            }
        }

        $programCases = $filters['program'] !== ''
            ? collect([ProgramType::from($filters['program'])])
            : collect(ProgramType::cases());

        return $branchRecords
            ->groupBy('region')
            ->map(function ($branches, string $region) use ($counts, $programCases): array {
                $branchRows = $branches->map(function (array $branch) use ($counts, $programCases): array {
                    $programRows = $programCases->map(function (ProgramType $program) use ($branch, $counts): array {
                        $pipeline = collect(LopStatus::cases())->mapWithKeys(function (LopStatus $status) use ($branch, $program, $counts): array {
                            return [$status->value => (int) ($counts[$branch['name']][$program->value][$status->value]['total'] ?? 0)];
                        })->all();

                        return [
                            'value' => $program->value,
                            'label' => $program->label(),
                            ...DashboardMatrixMetrics::fromPipeline($pipeline),
                        ];
                    })->values()->all();

                    return [
                        'id' => $branch['id'],
                        'name' => $branch['name'],
                        'without_exclude' => null,
                        'summary' => $this->summarizeMatrixRows($programRows),
                        'program' => $programRows,
                    ];
                })->values()->all();

                return [
                    'name' => $region,
                    'summary' => $this->summarizeMatrixRows(array_column($branchRows, 'summary')),
                    'branches' => $branchRows,
                ];
            })
            ->values()
            ->all();
    }

    private function summarizeMatrixRows(array $rows): array
    {
        return DashboardMatrixMetrics::merge($rows);
    }

    private function normalizeFilters(bool $isSuperAdmin, array $filters): array
    {
        $period = in_array(($filters['period'] ?? 'all'), ['all', 'range', 'month'], true)
            ? (string) ($filters['period'] ?? 'all')
            : 'all';
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($period === 'month' && preg_match('/^\d{4}-\d{2}$/', (string) ($filters['month'] ?? ''))) {
            $monthStart = Carbon::createFromFormat('!Y-m', $filters['month']);
            $dateFrom = $monthStart->toDateString();
            $dateTo = $monthStart->endOfMonth()->toDateString();
        } elseif ($period !== 'range') {
            $dateFrom = '';
            $dateTo = '';
        }
        $dateFilters = [
            'period' => $period,
            'month' => (string) ($filters['month'] ?? now('Asia/Jakarta')->format('Y-m')),
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ];

        if (! $isSuperAdmin) {
            return [...$dateFilters, 'region' => '', 'branch' => '', 'program' => ProgramType::tryFrom((string) ($filters['program'] ?? ''))?->value ?? '', 'status' => ''];
        }

        $region = trim((string) ($filters['region'] ?? ''));
        if ($region !== '' && ! Branch::query()->where('region', $region)->exists()) {
            $region = '';
        }

        $branch = trim((string) ($filters['branch'] ?? ''));
        if ($branch !== '') {
            $branchQuery = Branch::query()->where('name', $branch);
            if ($region !== '') {
                $branchQuery->where('region', $region);
            }

            if (! $branchQuery->exists()) {
                $branch = '';
            }
        }

        return [
            ...$dateFilters,
            'region' => $region,
            'branch' => $branch,
            'program' => ProgramType::tryFrom((string) ($filters['program'] ?? ''))?->value ?? '',
            'status' => LopStatus::tryFrom((string) ($filters['status'] ?? ''))?->value ?? '',
        ];
    }

    private function applyFilters(Builder $query, array $filters): void
    {
        if (($filters['date_from'] ?? '') !== '') {
            $query->whereDate('qe_lops.reported_date', '>=', $filters['date_from']);
        }
        if (($filters['date_to'] ?? '') !== '') {
            $query->whereDate('qe_lops.reported_date', '<=', $filters['date_to']);
        }

        if ($filters['region'] !== '') {
            $query->where(fn (Builder $q) => $q
                ->whereIn('qe_lops.branch_id', Branch::query()->where('region', $filters['region'])->select('id_branch'))
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('qe_lops.branch_id')
                    ->whereIn('qe_lops.branch', Branch::query()->where('region', $filters['region'])->select('name'))));
        }

        if ($filters['branch'] !== '') {
            if ($filters['branch'] === 'BRANCH BELUM TERDATA') {
                $query->whereNull('qe_lops.branch_id')->where(fn (Builder $q) => $q->whereNull('qe_lops.branch')->orWhere('qe_lops.branch', ''));
            } else {
                $query->where(fn (Builder $q) => $q
                    ->whereIn('qe_lops.branch_id', Branch::query()->where('name', $filters['branch'])->select('id_branch'))
                    ->orWhere(fn (Builder $legacy) => $legacy->whereNull('qe_lops.branch_id')->where('qe_lops.branch', $filters['branch'])));
            }
        }

        if ($filters['program'] !== '') {
            $query->where('qe_lops.program_type', $filters['program']);
        }

        if ($filters['status'] !== '') {
            $query->where('qe_lops.status_lop', $filters['status']);
        }
    }

    /**
     * Urutan kolom Monitoring Status LOP: Rejected tampil sebelum Completed.
     *
     * @return array<int, LopStatus>
     */
    private function pipelineColumnStatuses(): array
    {
        $statuses = collect(LopStatus::cases())
            ->reject(fn (LopStatus $status) => $status === LopStatus::REJECTED)
            ->values();
        $completedIndex = $statuses->search(fn (LopStatus $status) => $status === LopStatus::COMPLETED);

        if ($completedIndex !== false) {
            $statuses->splice($completedIndex, 0, [LopStatus::REJECTED]);
        }

        return $statuses->all();
    }
}
