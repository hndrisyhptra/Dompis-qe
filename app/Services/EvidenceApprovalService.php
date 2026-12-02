<?php

namespace App\Services;

use App\Enums\EvidenceCategory;
use App\Enums\EvidenceStatus;
use App\Enums\LopStatus;
use App\Enums\ProgramType;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\QeEvidence;
use App\Models\QeLop;
use App\Models\User;
use App\Support\BaBongkarRules;
use App\Support\MaterialArrivalRules;
use App\Support\ReservedDesignatorRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EvidenceApprovalService
{
    public function __construct(
        private readonly LopService $lopService,
        private readonly LopVisibilityService $visibility,
    ) {}

    /**
     * Menyelesaikan review sebuah LOP: transisi waiting_approval -> completed.
     * Hanya boleh bila LOP masih menunggu approval DAN seluruh evidence sudah
     * disetujui. Jika ada evidence yang ditolak, LOP tidak diselesaikan —
     * evidence itu harus diperbaiki teknisi lalu direview ulang.
     */
    public function completeReview(QeLop $lop, User $actor): void
    {
        DB::transaction(function () use ($lop, $actor): void {
            $lop = QeLop::whereKey($lop->getKey())->lockForUpdate()->firstOrFail();
            if ($lop->status_lop !== LopStatus::WAITING_APPROVAL) {
                throw ValidationException::withMessages([
                    'review' => 'LOP tidak sedang menunggu approval sehingga review tidak dapat diselesaikan.',
                ]);
            }

            BaBongkarRules::assertCompletable($lop);
            $lop->loadMissing('evidences');
            $summary = $this->summary($lop);

            if ($summary['total'] === 0 || $summary['approved'] !== $summary['total']) {
                throw ValidationException::withMessages([
                    'review' => 'Review belum bisa diselesaikan. Semua evidence harus berstatus disetujui — jika ada yang ditolak, tunggu teknisi memperbaikinya lalu review ulang.',
                ]);
            }

            if (MaterialArrivalRules::perDesignator($lop)
                && ! MaterialArrivalRules::complete($lop, $lop->evidences, EvidenceStatus::APPROVED)) {
                throw ValidationException::withMessages(['review' => 'Material Tiba QE Relok Utilitas belum lengkap. Setiap item material BOQ Plan wajib memiliki evidence yang approved. Foto global lama tidak menggantikan evidence per item.']);
            }

            $serviceItems = ReservedDesignatorRules::workflowItems($lop)
                ->filter(fn ($item) => mb_strtoupper((string) $item->designator?->type?->code) === 'JASA');
            foreach ($serviceItems as $item) {
                $proof = $lop->evidences->where('designator_id', $item->designator_id)->where('status', EvidenceStatus::APPROVED);
                if (! $item->exists || ! ReservedDesignatorRules::actualComplete($item)
                    || $proof->where('category', EvidenceCategory::PROGRESS)->isEmpty()
                    || $proof->where('category', EvidenceCategory::AFTER)->isEmpty()) {
                    throw ValidationException::withMessages(['review' => 'Setiap jasa wajib memiliki qty aktual dan evidence Progress serta After yang approved. Minta teknisi melengkapi terlebih dahulu.']);
                }
            }

            $this->lopService->transitionStatus(
                $lop,
                LopStatus::COMPLETED,
                $actor,
                'Review evidence selesai — seluruh evidence disetujui.',
            );
        });
    }

    public function indexData(User $user, array $filters): array
    {
        $status = $filters['status'] ?? EvidenceStatus::PENDING->value;
        if ($status !== 'all' && ! EvidenceStatus::tryFrom($status)) {
            $status = EvidenceStatus::PENDING->value;
        }

        $step = $filters['step'] ?? '';
        $evidenceFilter = function ($query) use ($status, $step): void {
            $this->onlyReviewable($query);

            if ($status !== 'all') {
                $query->where('status', $status);
            }

            if ($step) {
                $query->where('step', $step);
            }
        };

        $scoped = $this->scopedLops($user);
        $stats = $this->stats(clone $scoped);
        $query = clone $scoped;
        $this->withSummaryCounts($query);

        $query->with(['activeAssignment.technician', 'activeAssignment.assigner'])
            ->withCount([
                // Evidence yang sudah pernah ditolak lalu diunggah ulang teknisi
                // (jalur replace menaruh metadata.replaced_at) & kini menunggu review.
                'evidences as reuploaded_pending_count' => fn ($query) => $this->onlyReviewable($query)
                    ->where('status', EvidenceStatus::PENDING)
                    ->whereNotNull('metadata->replaced_at'),
            ])
            ->whereHas('evidences', $evidenceFilter);

        $this->applyFilters($query, $user, $filters);

        $lops = $query->latest()->paginate(15)->withQueryString();
        foreach ($lops as $lop) {
            $lop->setAttribute('approval_summary', $this->summary($lop));
        }

        return [
            'lops' => $lops,
            'stats' => $stats,
            'statusFilter' => $status,
            'step' => $step,
            'search' => $filters['q'] ?? '',
            'regionFilter' => $filters['region'] ?? '',
            'branchFilter' => $filters['branch'] ?? '',
            'programFilter' => $filters['program'] ?? '',
            'lopStatusFilter' => $filters['lop_status'] ?? '',
            'isSuperAdmin' => $user->hasRole(UserRole::SUPER_ADMIN),
            'regions' => Branch::query()->whereNotNull('region')->distinct()->orderBy('region')->pluck('region'),
            'branches' => Branch::query()->orderBy('region')->orderBy('name')->get(),
        ];
    }

    public function reviewData(QeLop $lop): array
    {
        $lop->load([
            'activeAssignment.technician',
            'materialReservation.items.designator',
            'survey',
            'evidences.designator',
            'evidences.uploader',
            'evidences.reviewer',
        ]);

        $pending = $lop->evidences->where('status', EvidenceStatus::PENDING);

        return [
            'lop' => $lop,
            'approvalSummary' => $this->summary($lop),
            'materialArrivalPerItem' => MaterialArrivalRules::perDesignator($lop),
            'materialArrivalItems' => MaterialArrivalRules::items($lop),
            'materialArrivalApproved' => MaterialArrivalRules::complete($lop, $lop->evidences, EvidenceStatus::APPROVED),
            // Step pertama yang punya evidence pending, untuk membuka review
            // langsung di bagian yang perlu diperiksa.
            'suggestedStep' => $this->firstPendingStep($pending),
            // Evidence yang diunggah ulang teknisi setelah ditolak, kini pending.
            'reuploadedPending' => $pending
                ->filter(fn ($e) => filled(data_get($e->metadata, 'replaced_at')))
                ->count(),
        ];
    }

    /**
     * Petakan evidence pending -> step review terkait, ambil step terkecil.
     * 1 (Reservasi & Lokasi) kalau tidak ada evidence pending.
     *
     * @param  Collection<int, QeEvidence>  $pendingEvidences
     */
    private function firstPendingStep(Collection $pendingEvidences): int
    {
        $stepOf = [
            EvidenceCategory::MATERIAL_ARRIVAL->value => 2,
            EvidenceCategory::PRE->value => 3,
            EvidenceCategory::INSERA->value => 3,
            EvidenceCategory::BEFORE->value => 3,
            EvidenceCategory::PROGRESS->value => 4,
            EvidenceCategory::AFTER->value => 5,
            EvidenceCategory::SLOT_PORT->value => 5,
            EvidenceCategory::BA_BONGKAR->value => 6,
            EvidenceCategory::BA_BONGKAR_PHOTO->value => 6,
        ];

        return $pendingEvidences
            ->map(fn (QeEvidence $e) => $stepOf[$e->category?->value] ?? 3)
            ->min() ?? 1;
    }

    public function summary(QeLop $lop): array
    {
        $hasCounts = isset($lop->evidences_count, $lop->pending_evidences_count, $lop->approved_evidences_count, $lop->rejected_evidences_count);
        $evidences = $hasCounts ? collect() : $lop->evidences->reject(
            fn ($evidence) => $evidence->category === EvidenceCategory::REQUEST_LETTER
        );
        $total = isset($lop->evidences_count) ? (int) $lop->evidences_count : $evidences->count();
        $pending = isset($lop->pending_evidences_count)
            ? (int) $lop->pending_evidences_count
            : $evidences->where('status', EvidenceStatus::PENDING)->count();
        $approved = isset($lop->approved_evidences_count)
            ? (int) $lop->approved_evidences_count
            : $evidences->where('status', EvidenceStatus::APPROVED)->count();
        $rejected = isset($lop->rejected_evidences_count)
            ? (int) $lop->rejected_evidences_count
            : $evidences->where('status', EvidenceStatus::REJECTED)->count();

        return [
            'total' => $total,
            'pending' => $pending,
            'approved' => $approved,
            'rejected' => $rejected,
            'approval_percentage' => $total > 0 ? (int) round(($approved / $total) * 100) : 0,
            'review_percentage' => $total > 0 ? (int) round((($approved + $rejected) / $total) * 100) : 0,
        ];
    }

    private function scopedLops(User $user): Builder
    {
        $query = QeLop::query();

        if ($user->hasRole(UserRole::ADMIN)) {
            $this->visibility->apply($query, $user);
        }

        return $query;
    }

    private function stats(Builder $lopQuery): array
    {
        $lopIds = (clone $lopQuery)->select('qe_lops.id_qe_lops');
        $evidenceQuery = $this->onlyReviewable(QeEvidence::query()->whereIn('qe_lop_id', $lopIds));

        $groups = $evidenceQuery->reorder()->toBase()
            ->select('qe_lop_id')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_count', [EvidenceStatus::PENDING->value])
            ->selectRaw('SUM(CASE WHEN status != ? THEN 1 ELSE 0 END) as unapproved_count', [EvidenceStatus::APPROVED->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as rejected_count', [EvidenceStatus::REJECTED->value])
            ->groupBy('qe_lop_id');
        $stats = DB::query()->fromSub($groups, 'approval_groups')
            ->selectRaw('COALESCE(SUM(CASE WHEN pending_count > 0 THEN 1 ELSE 0 END), 0) as lop_pending')
            ->selectRaw('COALESCE(SUM(pending_count), 0) as evidence_pending')
            ->selectRaw('COALESCE(SUM(CASE WHEN unapproved_count = 0 THEN 1 ELSE 0 END), 0) as lop_approved')
            ->selectRaw('COALESCE(SUM(rejected_count), 0) as evidence_rejected')
            ->first();

        return array_map('intval', (array) $stats);
    }

    private function applyFilters(Builder $query, User $user, array $filters): void
    {
        if ($search = trim((string) ($filters['q'] ?? ''))) {
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('incident', 'like', "%{$search}%")
                    ->orWhere('nama_lop', 'like', "%{$search}%")
                    ->orWhere('sto', 'like', "%{$search}%")
                    ->orWhere('branch', 'like', "%{$search}%")
                    ->orWhereHas('activeAssignment.technician', fn (Builder $technician) => $technician->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('evidences.designator', fn (Builder $designator) => $designator->where('code', 'like', "%{$search}%"));
            });
        }

        if ($program = ProgramType::tryFrom((string) ($filters['program'] ?? ''))) {
            $query->where('program_type', $program);
        }

        if ($lopStatus = LopStatus::tryFrom((string) ($filters['lop_status'] ?? ''))) {
            $query->where('status_lop', $lopStatus);
        }

        if (! $user->hasRole(UserRole::SUPER_ADMIN)) {
            return;
        }

        if ($branch = trim((string) ($filters['branch'] ?? ''))) {
            $query->where('branch', $branch);
        } elseif ($region = trim((string) ($filters['region'] ?? ''))) {
            $query->whereIn('branch', Branch::query()->where('region', $region)->select('name'));
        }
    }

    public function withSummaryCounts(Builder $query): Builder
    {
        return $query->withCount([
            'evidences' => fn ($q) => $this->onlyReviewable($q),
            'evidences as pending_evidences_count' => fn ($q) => $this->onlyReviewable($q)->where('status', EvidenceStatus::PENDING),
            'evidences as approved_evidences_count' => fn ($q) => $this->onlyReviewable($q)->where('status', EvidenceStatus::APPROVED),
            'evidences as rejected_evidences_count' => fn ($q) => $this->onlyReviewable($q)->where('status', EvidenceStatus::REJECTED),
        ]);
    }

    public function onlyReviewable($query)
    {
        return $query->where(function ($builder): void {
            $builder->whereNull('category')
                ->orWhere('category', '!=', EvidenceCategory::REQUEST_LETTER->value);
        });
    }
}
