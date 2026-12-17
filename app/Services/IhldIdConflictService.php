<?php

namespace App\Services;

use App\Models\QeLop;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class IhldIdConflictService
{
    /**
     * @return array{available: bool, conflicts: array<int, array{name: string, incident: string, branch: string, sto: string, area: string}>, hidden_count: int, message: string}
     */
    public function inspect(User $user, string $ihldId, ?int $ignoreLopId = null): array
    {
        $normalized = $this->normalize($ihldId);
        if ($normalized === '') {
            return ['available' => true, 'conflicts' => [], 'hidden_count' => 0, 'message' => ''];
        }

        $matches = QeLop::query()
            ->whereNotNull('ihld_id')
            ->whereRaw('UPPER(TRIM(ihld_id)) = ?', [mb_strtoupper(trim($ihldId))])
            ->when($ignoreLopId !== null, fn ($query) => $query->where('id_qe_lops', '<>', $ignoreLopId))
            ->with(['branchRef:id_branch,name', 'serviceArea:id_service_area,workzone'])
            ->get(['id_qe_lops', 'ihld_id', 'incident', 'nama_lop', 'branch', 'branch_id', 'sto', 'service_area_id', 'area'])
            ->filter(fn (QeLop $lop) => $this->normalize((string) $lop->ihld_id) === $normalized)
            ->values();

        if ($matches->isEmpty()) {
            return ['available' => true, 'conflicts' => [], 'hidden_count' => 0, 'message' => ''];
        }

        $visible = $matches->filter(fn (QeLop $lop) => Gate::forUser($user)->allows('view', $lop));
        $conflicts = $visible->map(fn (QeLop $lop): array => [
            'name' => $lop->nama_lop ?: 'Nama LOP belum tersedia',
            'incident' => $lop->incident ?: '—',
            'branch' => $lop->locationBranchName() ?: 'Branch belum terdata',
            'sto' => $lop->locationServiceAreaName() ?: 'STO belum terdata',
            'area' => $lop->area ?: 'Area belum terdata',
        ])->all();
        $hiddenCount = $matches->count() - count($conflicts);
        $details = collect($conflicts)->map(fn (array $conflict) => sprintf(
            '%s (Incident %s, Branch %s, STO %s, Area %s)',
            $conflict['name'], $conflict['incident'], $conflict['branch'], $conflict['sto'], $conflict['area'],
        ));

        $message = 'ID IHLD '.$ihldId.' sudah digunakan';
        if ($details->isNotEmpty()) {
            $message .= ': '.$details->implode('; ');
        }
        if ($hiddenCount > 0) {
            $message .= $details->isNotEmpty() ? '; ' : ' pada LOP lain di luar cakupan Anda. Hubungi Super Admin untuk detailnya';
            if ($details->isNotEmpty()) {
                $message .= $hiddenCount.' LOP lain berada di luar cakupan akses Anda';
            }
        }
        $message .= '.';

        return [
            'available' => false,
            'conflicts' => $conflicts,
            'hidden_count' => $hiddenCount,
            'message' => $message,
        ];
    }

    private function normalize(string $value): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }
}
