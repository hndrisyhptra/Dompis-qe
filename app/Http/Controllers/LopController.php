<?php

namespace App\Http\Controllers;

use App\Enums\EvidenceStatus;
use App\Enums\LopBudgetType;
use App\Enums\LopSegment;
use App\Enums\LopStatus;
use App\Enums\ProgramType;
use App\Enums\UserRole;
use App\Http\Requests\StoreLopRequest;
use App\Http\Requests\TransitionLopStatusRequest;
use App\Http\Requests\UpdateLopRequest;
use App\Models\Area;
use App\Models\Branch;
use App\Models\QeLop;
use App\Models\ServiceArea;
use App\Models\User;
use App\Services\DatekParserService;
use App\Services\EvidenceApprovalService;
use App\Services\EvidenceArchiveService;
use App\Services\EvidenceService;
use App\Services\IhldIdConflictService;
use App\Services\IncidentTicketValidationService;
use App\Services\LopNamingService;
use App\Services\LopService;
use App\Services\LopVisibilityService;
use App\Services\ManualIncidentService;
use App\Services\ProjectProgressService;
use App\Services\TicketLookupService;
use App\Support\LopReturnDestination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class LopController extends Controller
{
    public function __construct(
        private readonly LopService $lopService,
        private readonly LopNamingService $namingService,
        private readonly ProjectProgressService $progressService,
        private readonly EvidenceApprovalService $approvalService,
        private readonly TicketLookupService $ticketLookup,
        private readonly ManualIncidentService $manualIncident,
        private readonly DatekParserService $datekParser,
        private readonly EvidenceArchiveService $evidenceArchive,
        private readonly EvidenceService $evidenceService,
        private readonly LopVisibilityService $visibility,
    ) {}

    /**
     * Inbox - Active LOP (semua status selain completed).
     */
    public function index(Request $request): View|RedirectResponse
    {
        if ($request->user()->hasRole(UserRole::TEKNISI)) {
            return redirect()->route('technician.inbox');
        }

        if ($request->user()->hasRole(UserRole::SUPER_ADMIN)) {
            return redirect()->route('data-lops.index');
        }

        $this->authorize('viewAny', QeLop::class);

        $query = QeLop::query()
            ->with([
                'activeAssignment.technician', 'materialReservation.items.designator.type',
                'survey', 'evidences', 'boq.items.designator.type',
            ])
            ->where('status_lop', '!=', LopStatus::COMPLETED->value);

        $query = $this->scopeForUser($query, $request);

        if ($request->user()->hasRole(UserRole::ADMIN)) {
            $query->where('created_by', $request->user()->id_user);
        }

        $statsQuery = clone $query;

        if ($search = $request->string('q')->trim()->value()) {
            $query->where(fn ($builder) => $builder
                ->where('incident', 'like', "%{$search}%")
                ->orWhere('nama_lop', 'like', "%{$search}%")
                ->orWhere('sto', 'like', "%{$search}%")
                ->orWhere('branch', 'like', "%{$search}%"));
        }

        if ($status = $request->string('status')->trim()->value()) {
            $query->where('status_lop', $status);
        }

        if ($program = $request->string('program')->trim()->value()) {
            $query->where('program_type', $program);
        }

        if ($branch = $request->string('branch')->trim()->value()) {
            $query->where('branch', $branch);
        }

        $missingIhld = $request->boolean('missing_ihld');
        if ($missingIhld) {
            $query->where(fn ($builder) => $builder
                ->whereNull('ihld_id')
                ->orWhere('ihld_id', ''));
        }

        $unassigned = $request->boolean('unassigned');
        if ($unassigned) {
            $query->where('status_lop', LopStatus::DRAFT->value)
                ->whereDoesntHave('activeAssignment');
        }

        $assigned = $request->boolean('assigned');
        if ($assigned) {
            $query->whereHas('activeAssignment');
        }

        $lops = $query->latest()->paginate(20)->withQueryString();
        $this->visibility->prepareForView($request->user(), $lops->getCollection());
        foreach ($lops->getCollection() as $lop) {
            $lop->setAttribute('progress_summary', $this->progressService->summary($lop));
            $lop->setAttribute('approval_summary', $this->approvalService->summary($lop));
        }

        return view('lop.index', [
            'lops' => $lops,
            'search' => $search,
            'statusFilter' => $status,
            'programFilter' => $program,
            'branchFilter' => $branch ?? '',
            'missingIhld' => $missingIhld,
            'unassigned' => $unassigned,
            'assignedFilter' => $assigned,
            'stats' => [
                'active' => (clone $statsQuery)->count(),
                'waiting' => (clone $statsQuery)->where('status_lop', LopStatus::WAITING_APPROVAL->value)->count(),
                'rejected' => (clone $statsQuery)->where('status_lop', LopStatus::REJECTED->value)->count(),
                'review' => (clone $statsQuery)->whereHas('evidences', fn ($query) => $query->where('status', EvidenceStatus::PENDING))->count(),
            ],
        ]);
    }

    /**
     * Inbox - History (LOP yang sudah completed).
     */
    public function history(Request $request): View|RedirectResponse
    {
        if ($request->user()->hasRole(UserRole::TEKNISI)) {
            return redirect()->route('technician.inbox', ['tab' => 'complete']);
        }

        if ($request->user()->hasRole(UserRole::SUPER_ADMIN)) {
            return redirect()->route('data-lops.index', ['status' => LopStatus::COMPLETED->value]);
        }

        $this->authorize('viewAny', QeLop::class);

        $query = QeLop::query()->where('status_lop', LopStatus::COMPLETED->value);

        $query = $this->scopeForUser($query, $request);

        $lops = $query->latest()->paginate(20)->withQueryString();
        $this->visibility->prepareForView($request->user(), $lops->getCollection());

        return view('lop.history', [
            'lops' => $lops,
        ]);
    }

    /** Heavy dialog data is fetched only when its action is opened. */
    public function modal(Request $request, QeLop $qe_lop, string $kind): View
    {
        $this->authorize('view', $qe_lop);
        $prefix = match ($kind) {
            'detail' => 'lop-detail-', 'tracking' => 'lop-tracking-',
            'assign' => 'assign-technician-', 'request-letter' => 'request-letter-',
            default => abort(404),
        };
        if ($kind === 'assign') {
            $this->authorize('assign', $qe_lop);
            $qe_lop->loadMissing('activeAssignment.technician');
        } elseif ($kind === 'tracking') {
            $qe_lop->loadMissing(['histories.user', 'assignments.technician', 'assignments.assigner']);
        } elseif ($kind === 'request-letter') {
            abort_unless($qe_lop->program_type->usesProjectStatus(), 404);
            $this->authorize('uploadEvidence', $qe_lop);
            $qe_lop->loadMissing('evidences.uploader');
        } else {
            $qe_lop->loadMissing(['creator', 'activeAssignment.technician', 'branchRef', 'serviceArea', 'boq.items.designator.type', 'materialReservation.items.designator.type', 'survey', 'evidences']);
            $qe_lop->setAttribute('progress_summary', $this->progressService->summary($qe_lop));
        }

        return view('program.partials.modal', [
            'kind' => $kind, 'lop' => $qe_lop, 'modalId' => $prefix.$qe_lop->getKey(),
            'technicians' => $kind === 'assign' ? $this->activeTechnicians() : collect(),
            'returnTo' => 'index',
            'returnUrl' => LopReturnDestination::resolve($request, route('lop.index', [], false)),
        ]);
    }

    /**
     * Unduh seluruh evidence gambar LOP sebagai satu file ZIP
     * ({namaLop}.zip -> folder {namaLop}/). Hanya untuk LOP completed.
     */
    public function downloadEvidenceArchive(QeLop $qe_lop): Response
    {
        $this->authorize('view', $qe_lop);

        abort_unless($qe_lop->status_lop === LopStatus::COMPLETED, 404);

        try {
            [$path, $filename] = $this->evidenceArchive->build($qe_lop);
        } catch (\RuntimeException $e) {
            abort(404, $e->getMessage() === 'empty'
                ? 'LOP ini tidak memiliki evidence gambar.'
                : 'Gagal membuat arsip evidence.');
        }

        return response()
            ->download($path, $filename, ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true);
    }

    public function create(): View
    {
        $this->authorize('create', QeLop::class);

        return view('lop.create', [
            ...$this->locationFormOptions(request()->user()),
            ...$this->formOptions(),
        ]);
    }

    /**
     * Lookup data tiket dari DB operasional eksternal untuk auto-fill form
     * Input LOP Baru (STO, Branch, Segmen). Dipanggil via fetch dari Alpine.
     * Sekaligus mengecek apakah nomor incident sudah dipakai LOP aktif lain di
     * `dompis_qe`; incident pada LOP arsip telah dipindahkan ke kolom arsip.
     */
    public function ticketLookup(Request $request, IncidentTicketValidationService $validation): JsonResponse
    {
        $this->authorize('create', QeLop::class);

        $data = $request->validate([
            'incident' => ['required', 'string', 'max:100'],
            'program_type' => ['sometimes', 'nullable', Rule::enum(ProgramType::class)],
        ]);

        $incident = mb_strtoupper(trim($data['incident']));
        $result = $this->ticketLookup->lookup($incident);
        if (filled($data['program_type'] ?? null)) {
            $result['incident_validation'] = $validation->inspect($incident, ProgramType::from($data['program_type']), $result);
        }

        $existing = QeLop::query()->where('incident', $incident)->first();

        if ($existing !== null) {
            $result['existing_lop'] = [
                'nama_lop' => $existing->nama_lop,
                'status' => $existing->status_lop?->label(),
                'trashed' => $existing->trashed(),
            ];
        }

        return response()->json($result);
    }

    /**
     * Buat nomor tiket manual (INP...) saat incident tidak ada di DB tiket.
     * Branch diambil dari pilihan form (Area→Branch→STO) jika ada, fallback ke branch user.
     */
    public function manualIncident(Request $request): JsonResponse
    {
        $this->authorize('create', QeLop::class);

        $data = $request->validate([
            'program_type' => ['required', Rule::enum(ProgramType::class)],
            'branch' => ['nullable', 'string', 'max:100'],
            'sto' => ['nullable', 'string', 'max:20'],
        ]);

        $branch = null;
        // Prioritas: sto (workzone) → branch name dari form
        if (filled($data['sto'] ?? null)) {
            $sa = ServiceArea::where('workzone', mb_strtoupper(trim($data['sto'])))->first();
            if ($sa) {
                $branch = $sa->branch;
            }
        }
        if (! $branch && filled($data['branch'] ?? null)) {
            $branch = Branch::where('name', trim($data['branch']))->first();
        }
        // Fallback ke branch user
        if (! $branch) {
            $branch = $request->user()->branch;
        }

        if ($branch === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Pilih Branch terlebih dahulu (Area → Branch → STO) sebelum generate INP, atau hubungi admin untuk mengisi branch akun Anda.',
            ], 422);
        }

        $serviceAreaId = filled($data['sto'] ?? null)
            ? ServiceArea::where('workzone', mb_strtoupper(trim($data['sto'])))->value('id_service_area')
            : null;
        if ($request->user()->hasRole(UserRole::ADMIN)) {
            $locationAllowed = $serviceAreaId !== null
                ? $this->visibility->canUseLocation($request->user(), $branch->id_branch, $serviceAreaId)
                : $this->visibility->accessibleBranchIds($request->user())->contains($branch->id_branch);

            if (! $locationAllowed) {
                return response()->json(['ok' => false, 'message' => 'Lokasi berada di luar scope admin Anda.'], 422);
            }
        }

        $incident = $this->manualIncident->generate($branch, ProgramType::from($data['program_type']));

        return response()->json([
            'ok' => true,
            'incident' => $incident,
            'branch' => $branch->name,
        ]);
    }

    /**
     * Ekstraksi "datek terdampak" (ODC/ODP/GPON/kabel/dll) dari teks ringkasan
     * tiket. Dipakai tombol "Parse ulang" di form saat admin mengubah ringkasan.
     */
    public function parseDatek(Request $request): JsonResponse
    {
        $this->authorize('create', QeLop::class);

        $data = $request->validate([
            'summary' => ['nullable', 'string', 'max:5000'],
        ]);

        return response()->json($this->datekParser->parse($data['summary'] ?? null));
    }

    public function checkIhld(Request $request, IhldIdConflictService $ihldIds): JsonResponse
    {
        $this->authorize('create', QeLop::class);
        $data = $request->validate([
            'ihld_id' => ['required', 'string', 'max:100'],
            'ignore_lop_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $ignoreLopId = isset($data['ignore_lop_id']) ? (int) $data['ignore_lop_id'] : null;
        if ($ignoreLopId !== null) {
            $lop = QeLop::query()->findOrFail($ignoreLopId);
            $this->authorize('update', $lop);
        }

        return response()->json($ihldIds->inspect($request->user(), $data['ihld_id'], $ignoreLopId))
            ->withHeaders(['Cache-Control' => 'private, no-store, no-cache, max-age=0, must-revalidate', 'Vary' => 'Cookie']);
    }

    public function store(StoreLopRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $inseraFiles = $data['insera_files'] ?? [];
        unset($data['insera_files']);

        $lop = $this->lopService->create($data, $request->user());

        if ($inseraFiles === []) {
            return redirect()
                ->route('lop.create')
                ->with('status', 'LOP berhasil dibuat.');
        }

        try {
            $uploaded = $this->evidenceService->uploadInsera($lop, $inseraFiles, $request->user());
        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route('data-lops.index', ['q' => $lop->incident])
                ->with('status', 'LOP berhasil dibuat, tetapi Capture Ticket Insera gagal diupload. Silakan unggah ulang dari Data LOP.');
        }

        return redirect()
            ->route('data-lops.index', ['q' => $lop->incident])
            ->with('status', count($uploaded).' Capture Ticket Insera berhasil disimpan. File akan tampil di Step 3 teknisi dan menunggu review.');
    }

    public function show(QeLop $qe_lop): View|RedirectResponse
    {
        if (request()->user()->hasRole(UserRole::TEKNISI)) {
            return redirect()->route('technician.projects.show', $qe_lop);
        }

        $this->authorize('view', $qe_lop);

        $fallback = route(request()->user()->hasRole(UserRole::SUPER_ADMIN) ? 'data-lops.index' : 'lop.index');

        return redirect()->to(LopReturnDestination::resolve(request(), $fallback));
    }

    public function detail(Request $request, QeLop $qe_lop): View|RedirectResponse
    {
        $this->authorize('view', $qe_lop);

        if ($request->user()->hasRole(UserRole::TEKNISI)) {
            return redirect()->route('technician.projects.show', $qe_lop);
        }

        $qe_lop->loadMissing([
            'creator', 'activeAssignment.technician', 'branchRef', 'serviceArea',
            'boq.items.designator', 'materialReservation.items.designator', 'survey', 'evidences',
        ]);
        $qe_lop->setAttribute('progress_summary', $this->progressService->summary($qe_lop));

        return view('lop.detail', [
            'lop' => $qe_lop,
            'returnUrl' => LopReturnDestination::resolve($request, route($request->user()->hasRole(...UserRole::adminLevel()) ? 'data-lops.index' : 'lop.index')),
        ]);
    }

    public function edit(QeLop $qe_lop): View
    {
        $this->authorize('update', $qe_lop);

        return view('lop.edit', [
            'lop' => $qe_lop,
            'returnUrl' => LopReturnDestination::resolve(request(), route(request()->user()->hasRole(UserRole::SUPER_ADMIN) ? 'data-lops.index' : 'lop.index')),
            ...$this->locationFormOptions(request()->user()),
            ...$this->formOptions(),
        ]);
    }

    public function update(UpdateLopRequest $request, QeLop $qe_lop): RedirectResponse
    {
        $this->lopService->update($qe_lop, $request->validated(), $request->user());
        $qe_lop->refresh();

        $target = $qe_lop->status_lop === LopStatus::COMPLETED ? 'lop.history' : 'lop.index';

        return redirect()
            ->to(LopReturnDestination::resolve($request, route($request->user()->hasRole(UserRole::SUPER_ADMIN) ? 'data-lops.index' : $target)))
            ->with('status', 'LOP berhasil diperbarui.');
    }

    /**
     * Transisi status LOP (survey, progress, waiting_approval, completed,
     * rejected, dst) - divalidasi lewat LopService::transitionStatus()
     * terhadap whitelist LopStatus::transitions().
     */
    public function transitionStatus(TransitionLopStatusRequest $request, QeLop $qe_lop): RedirectResponse
    {
        $target = LopStatus::from($request->validated('status'));

        $this->lopService->transitionStatus(
            $qe_lop,
            $target,
            $request->user(),
            $request->validated('note')
        );

        return redirect()
            ->to(LopReturnDestination::resolve($request, route($request->user()->hasRole(UserRole::SUPER_ADMIN) ? 'data-lops.index' : 'lop.index')))
            ->with('status', "Status LOP diubah ke {$target->label()}.");
    }

    /**
     * Scoping data per-role untuk seluruh daftar LOP.
     */
    private function scopeForUser($query, Request $request)
    {
        $user = $request->user();

        if ($user->hasRole(UserRole::TEKNISI)) {
            $query->whereHas('assignments', function ($q) use ($user) {
                $q->where('technician_id', $user->id_user);
            });
        }

        if ($user->hasRole(UserRole::ADMIN)) {
            $this->visibility->apply($query, $user);
        }

        return $query;
    }

    private function formOptions(): array
    {
        return [
            'segments' => LopSegment::cases(),
            'budgetTypes' => LopBudgetType::cases(),
            'programTypes' => ProgramType::cases(),
            'incidentTicketTypes' => collect(ProgramType::cases())->mapWithKeys(fn (ProgramType $type) => [$type->value => $type->incidentTicketType()]),
            'nameTemplate' => $this->namingService->activeTemplate(),
            'programCodes' => collect(ProgramType::cases())->mapWithKeys(
                fn (ProgramType $type) => [$type->value => $type->code()]
            ),
        ];
    }

    private function activeTechnicians()
    {
        $query = User::query()
            ->with('branch')
            ->whereHas('role', fn ($query) => $query->where('code', UserRole::TEKNISI->value))
            ->where('status', 'active')
            ->orderBy('name');

        if (request()->user()->hasRole(UserRole::ADMIN)) {
            $query->whereIn('branch_id', $this->visibility->accessibleBranchIds(request()->user()));
        }

        return $query->get();
    }

    private function locationFormOptions(User $user): array
    {
        $branchQuery = Branch::query()->with('regionRef.area')->where('is_active', true)->orderBy('name');
        $serviceAreaQuery = ServiceArea::query()->with(['branch', 'region'])->where('is_active', true)->orderBy('workzone');

        if ($user->hasRole(UserRole::ADMIN)) {
            $branchQuery->whereIn('id_branch', $this->visibility->accessibleBranchIds($user));
            $serviceAreaQuery->whereIn('id_service_area', $this->visibility->accessibleServiceAreaIds($user));
        }

        $branches = $branchQuery->get();
        $areaQuery = Area::query()->where('is_active', true)->orderBy('code');
        if ($user->hasRole(UserRole::ADMIN)) {
            $areaQuery->whereIn('id_area', $branches->pluck('regionRef.area_id')->filter()->unique());
        }

        return [
            'areas' => $areaQuery->get(),
            'branches' => $branches,
            'serviceAreas' => $serviceAreaQuery->get(),
        ];
    }
}
