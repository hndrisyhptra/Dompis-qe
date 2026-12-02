<?php

namespace App\Http\Controllers;

use App\Enums\ProgramType;
use App\Enums\ProjectStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\QeLop;
use App\Models\User;
use App\Services\LopVisibilityService;
use App\Services\ProjectProgressService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Pemetaan LOP per jenis Program (bucket). View monitoring read-only:
 * mengelompokkan LOP sebuah Program ke dalam bucket status + sebaran per branch,
 * dengan filter helicopter-view per region / branch.
 * Assignment / aksi operasional tetap di Inbox (LopController).
 */
class ProgramController extends Controller
{
    /**
     * Definisi bucket status. Satu sumber kebenaran untuk controller + view.
     * LOP berstatus `draft` = sudah diinput tapi belum di-assign ke teknisi;
     * ditampilkan sebagai bucket "Belum Ditugaskan".
     *
     * @var array<string, array{label: string, statuses: array<int, string>, variant: string}>
     */
    public const BUCKETS = [
        'unassigned' => ['label' => 'Unassigned', 'statuses' => ['draft'], 'variant' => 'neutral'],
        'assigned' => ['label' => 'Assigned', 'statuses' => ['assigned', 'picked_up'], 'variant' => 'info'],
        'progress' => ['label' => 'Dikerjakan', 'statuses' => ['survey', 'progress'], 'variant' => 'info'],
        'review' => ['label' => 'Review', 'statuses' => ['waiting_approval'], 'variant' => 'warning'],
        'done' => ['label' => 'Selesai', 'statuses' => ['completed'], 'variant' => 'success'],
        'rejected' => ['label' => 'Ditolak', 'statuses' => ['rejected'], 'variant' => 'danger'],
    ];

    public function __construct(
        private readonly ProjectProgressService $progressService,
        private readonly LopVisibilityService $visibility,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        if ($request->user()->hasRole(UserRole::TEKNISI)) {
            return redirect()->route('technician.inbox');
        }

        $this->authorize('viewAny', QeLop::class);

        $user = $request->user();
        $isSuperAdmin = $user->hasRole(UserRole::SUPER_ADMIN);
        [$regionFilter, $branchFilter] = $isSuperAdmin ? $this->resolveLocationFilters($request) : ['', ''];

        $query = $this->scopeForUser(QeLop::query(), $user);
        if ($isSuperAdmin) {
            $this->applyLocationFilter($query, $regionFilter, $branchFilter);
        }

        $countsByProgram = [];
        foreach ($query->toBase()
            ->select(['program_type', 'status_lop'])
            ->selectRaw('COUNT(*) as c')
            ->groupBy('program_type', 'status_lop')
            ->get() as $row) {
            $countsByProgram[$row->program_type][$row->status_lop ?? ''] = (int) $row->c;
        }

        $summaries = collect(ProgramType::cases())->map(function (ProgramType $type) use ($countsByProgram) {
            $counts = $countsByProgram[$type->value] ?? [];

            return [
                'label' => $type->label(),
                'slug' => $type->value,
                'total' => array_sum($counts),
                'buckets' => $this->bucketCounts($counts),
            ];
        })->all();

        return view('program.index', [
            'programSummaries' => $summaries,
            ...$this->locationOptions($regionFilter, $branchFilter),
            ...$this->scopeContext($user, $isSuperAdmin, $regionFilter, $branchFilter),
        ]);
    }

    public function show(Request $request, string $program): View|RedirectResponse
    {
        $type = ProgramType::tryFrom($program);

        if ($type === null) {
            abort(404);
        }

        if ($request->user()->hasRole(UserRole::TEKNISI)) {
            return redirect()->route('technician.inbox');
        }

        $this->authorize('viewAny', QeLop::class);

        $user = $request->user();
        $isSuperAdmin = $user->hasRole(UserRole::SUPER_ADMIN);
        [$regionFilter, $branchFilter] = $isSuperAdmin ? $this->resolveLocationFilters($request) : ['', ''];

        $base = $this->scopeForUser($this->baseQuery($type), $user);

        if ($isSuperAdmin) {
            $this->applyLocationFilter($base, $regionFilter, $branchFilter);
        }

        $projectStatusCounts = $type->usesProjectStatus()
            ? (clone $base)->toBase()->selectRaw('status_project, COUNT(*) as c')->groupBy('status_project')->pluck('c', 'status_project')->map(fn ($count) => (int) $count)->all()
            : [];
        $projectStatusFilter = $type->usesProjectStatus()
            ? (ProjectStatus::tryFrom($request->string('project_status')->trim()->value()) ?? ProjectStatus::USULAN)
            : null;

        if ($projectStatusFilter !== null) {
            $base->where('status_project', $projectStatusFilter);
        }

        $counts = $this->statusCounts(clone $base);
        $bucketCounts = $this->bucketCounts($counts);
        $total = array_sum($counts);

        $bucketFilter = $request->string('bucket')->trim()->value();
        if (! array_key_exists($bucketFilter, self::BUCKETS)) {
            $bucketFilter = '';
        }

        $branchBreakdown = (clone $base)
            ->selectRaw('branch, COUNT(*) as c')
            ->groupBy('branch')
            ->orderByDesc('c')
            ->get();

        $query = $base
            ->with([
                'activeAssignment.technician', 'materialReservation.items.designator.type',
                'evidences', 'branchRef', 'serviceArea', 'survey', 'boq.items.designator.type',
            ]);

        if ($bucketFilter !== '') {
            $query->whereIn('status_lop', self::BUCKETS[$bucketFilter]['statuses']);
        }

        if ($search = $request->string('q')->trim()->value()) {
            $query->where(fn ($builder) => $builder
                ->where('incident', 'like', "%{$search}%")
                ->orWhere('nama_lop', 'like', "%{$search}%")
                ->orWhere('sto', 'like', "%{$search}%")
                ->orWhere('branch', 'like', "%{$search}%"));
        }

        $lops = $query->latest()->paginate(10)->withQueryString();
        $this->visibility->prepareForView($user, $lops->getCollection());
        foreach ($lops->getCollection() as $lop) {
            $lop->setAttribute('progress_summary', $this->progressService->summary($lop));
        }

        $buckets = collect(self::BUCKETS)->map(fn ($def, $key) => [
            'key' => $key,
            'label' => $def['label'],
            'variant' => $def['variant'],
            'count' => $bucketCounts[$key],
            'active' => $bucketFilter === $key,
        ])->values()->all();

        return view('program.show', [
            'programType' => $type,
            'total' => $total,
            'buckets' => $buckets,
            'bucketFilter' => $bucketFilter,
            'branchBreakdown' => $branchBreakdown,
            'lops' => $lops,
            'search' => $search,
            'projectStatuses' => ProjectStatus::cases(),
            'projectStatusFilter' => $projectStatusFilter,
            'projectStatusCounts' => $projectStatusCounts,
            ...$this->locationOptions($regionFilter, $branchFilter),
            ...$this->scopeContext($user, $isSuperAdmin, $regionFilter, $branchFilter),
        ]);
    }

    public function modal(Request $request, string $program, QeLop $qe_lop, string $kind): View
    {
        $type = ProgramType::tryFrom($program);
        abort_unless($type !== null && $qe_lop->program_type === $type, 404);

        $this->authorize('view', $qe_lop);
        if (! $request->user()->hasRole(UserRole::SUPER_ADMIN, UserRole::ADMIN)) {
            abort_unless($this->scopeForUser(QeLop::query(), $request->user())->whereKey($qe_lop->getKey())->exists(), 404);
        }

        $validKinds = ['detail', 'tracking', 'assign', 'request-letter'];
        abort_unless(in_array($kind, $validKinds, true), 404);

        if ($kind === 'assign') {
            $this->authorize('assign', $qe_lop);
            $qe_lop->loadMissing('activeAssignment.technician');
        } elseif ($kind === 'request-letter') {
            abort_unless($type->usesProjectStatus(), 404);
            $this->authorize('uploadEvidence', $qe_lop);
            $qe_lop->loadMissing('evidences.uploader');
        } elseif ($kind === 'tracking') {
            $qe_lop->loadMissing(['histories.user', 'assignments.technician', 'assignments.assigner']);
        } else {
            $qe_lop->loadMissing([
                'creator', 'activeAssignment.technician', 'branchRef', 'serviceArea',
                'boq.items.designator.type', 'materialReservation.items.designator.type', 'survey', 'evidences',
            ]);
            $qe_lop->setAttribute('progress_summary', $this->progressService->summary($qe_lop));
        }

        $returnFilters = array_filter($request->only(['q', 'region', 'branch', 'bucket', 'project_status']), fn ($value) => filled($value));
        $returnUrl = route('program.show', array_merge([$type->value], $returnFilters), false);
        $technicians = $kind === 'assign' && $request->user()->hasRole(...UserRole::adminLevel())
            ? $this->activeTechnicians($request->user())
            : collect();

        return view('program.partials.modal', [
            'kind' => $kind,
            'lop' => $qe_lop,
            'modalId' => 'program-'.$kind.'-'.$qe_lop->getKey(),
            'technicians' => $technicians,
            'returnTo' => 'program:'.$type->value,
            'returnUrl' => $returnUrl,
        ]);
    }

    /**
     * Teknisi aktif untuk modal assign (dipakai di tabel Program bila user berhak).
     */
    private function activeTechnicians(User $user)
    {
        $query = User::query()
            ->with('branch')
            ->whereHas('role', fn ($query) => $query->where('code', UserRole::TEKNISI->value))
            ->where('status', 'active')
            ->orderBy('name');

        if ($user->hasRole(UserRole::ADMIN)) {
            $query->whereIn('branch_id', $this->visibility->accessibleBranchIds($user));
        }

        return $query->get();
    }

    /**
     * Konteks scope untuk view: apakah user boleh memilih region/branch,
     * label lingkup yang sedang dilihat, dan peringatan bila akun belum
     * terhubung ke branch.
     *
     * @return array{canFilterLocation: bool, scopeLabel: string, scopeWarning: bool}
     */
    private function scopeContext(User $user, bool $isSuperAdmin, string $regionFilter, string $branchFilter): array
    {
        if ($isSuperAdmin) {
            return [
                'canFilterLocation' => true,
                'scopeLabel' => $branchFilter ?: ($regionFilter ?: 'Semua region & branch'),
                'scopeWarning' => false,
            ];
        }

        if ($user->hasRole(UserRole::ADMIN)) {
            $hasScope = $this->visibility->accessibleServiceAreaIds($user)->isNotEmpty();

            return [
                'canFilterLocation' => false,
                'scopeLabel' => $this->visibility->label($user),
                'scopeWarning' => ! $hasScope,
            ];
        }

        $branchName = $user->branch?->name;

        return [
            'canFilterLocation' => false,
            'scopeLabel' => $branchName ?? 'Branch belum diatur',
            'scopeWarning' => $branchName === null,
        ];
    }

    /**
     * Baca & sanitasi filter region/branch dari request.
     *
     * @return array{0: string, 1: string} [region, branch]
     */
    private function resolveLocationFilters(Request $request): array
    {
        $region = trim((string) $request->string('region'));
        $branch = trim((string) $request->string('branch'));

        if ($region !== '' && ! Branch::query()->where('region', $region)->exists()) {
            $region = '';
        }

        if ($branch !== '') {
            $branchQuery = Branch::query()->where('name', $branch);
            if ($region !== '') {
                $branchQuery->where('region', $region);
            }
            if (! $branchQuery->exists()) {
                $branch = '';
            }
        }

        return [$region, $branch];
    }

    /**
     * `qe_lops.branch` adalah string nama branch (bukan FK). Filter branch =
     * cocok nama; filter region = branch ada di daftar nama branch region itu.
     */
    private function applyLocationFilter(Builder $query, string $region, string $branch): void
    {
        if ($branch !== '') {
            $query->where('branch', $branch);

            return;
        }

        if ($region !== '') {
            $query->whereIn('branch', Branch::query()->where('region', $region)->select('name'));
        }
    }

    /**
     * @return array{regions: Collection, branches: Collection, regionFilter: string, branchFilter: string}
     */
    private function locationOptions(string $regionFilter, string $branchFilter): array
    {
        return [
            'regions' => Branch::query()->whereNotNull('region')->distinct()->orderBy('region')->pluck('region'),
            'branches' => Branch::query()->orderBy('region')->orderBy('name')->get(['id_branch', 'name', 'region']),
            'regionFilter' => $regionFilter,
            'branchFilter' => $branchFilter,
        ];
    }

    /**
     * @return array<string, int> status_lop => count
     */
    private function statusCounts(Builder $query): array
    {
        return $query
            ->toBase()
            ->selectRaw('status_lop, COUNT(*) as c')
            ->groupBy('status_lop')
            ->pluck('c', 'status_lop')
            ->map(fn ($c) => (int) $c)
            ->all();
    }

    /**
     * @param  array<string, int>  $statusCounts
     * @return array<string, int> bucketKey => count
     */
    private function bucketCounts(array $statusCounts): array
    {
        $out = [];

        foreach (self::BUCKETS as $key => $def) {
            $out[$key] = array_sum(array_map(
                fn (string $status) => $statusCounts[$status] ?? 0,
                $def['statuses']
            ));
        }

        return $out;
    }

    /**
     * Query dasar pemetaan Program: seluruh LOP untuk 1 jenis Program (termasuk draft,
     * yang muncul di bucket "Belum Ditugaskan").
     */
    private function baseQuery(ProgramType $type): Builder
    {
        return QeLop::query()->where('program_type', $type->value);
    }

    /**
     * Scope data per akun. SUPER_ADMIN lintas-branch. Role lain (ADMIN /
     * MANAGER / APPROVER) dikunci ke branch akunnya (qe_lops.branch = nama
     * branch); tanpa branch => tidak ada data (aman, seperti dashboard admin).
     */
    private function scopeForUser(Builder $query, User $user): Builder
    {
        if ($user->hasRole(UserRole::SUPER_ADMIN)) {
            return $query;
        }

        if ($user->hasRole(UserRole::ADMIN)) {
            return $this->visibility->apply($query, $user);
        }

        $branchName = $user->branch?->name;

        if ($branchName === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('branch', $branchName);
    }
}
